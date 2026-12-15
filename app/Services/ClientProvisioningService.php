<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Client;
use App\Models\Contact;
use Illuminate\Support\Str;
use App\Enums\ContactRoleEnum;
use App\Models\RunRegistration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Provisionne et associe les clients depuis les inscriptions de course,
 * en détectant les doublons existants et en préservant les contacts multi-rôles.
 */
class ClientProvisioningService
{
    /**
     * Extrait les attributs Client normalisés depuis une inscription.
     *
     * @return array<string, mixed>
     */
    public function extractClientData(RunRegistration $registration): array
    {
        $contactFullName = trim(($registration->contact_first_name ?? '').' '.($registration->contact_last_name ?? ''));

        $name = $registration->invoicing_company_name
            ?: ($registration->company_name
            ?: ($registration->school_name
            ?: ($contactFullName !== '' ? $contactFullName : 'Client inscription #'.$registration->id)));

        $address = $registration->invoicing_address ?: $registration->school_class_holder_address;
        $postalCode = $registration->invoicing_postal_code
            ?: ($registration->school_postal_code ?: $registration->school_class_holder_postal_code);
        $locality = $registration->invoicing_locality
            ?: ($registration->school_locality ?: $registration->school_class_holder_locality);
        $email = $registration->invoicing_email ?: $registration->contact_email;

        return [
            'name'                        => trim((string) $name),
            'address'                     => $address ?: null,
            'address_extension'           => $registration->invoicing_address_extension ?: null,
            'postal_code'                 => $postalCode ?: null,
            'locality'                    => $locality ?: null,
            'country_code'                => $registration->school_country ?: 'CH',
            'email'                       => $email ? trim((string) $email) : null,
            'phone'                       => $registration->contact_phone ?: ($registration->school_class_holder_phone ?: null),
            'invoicing_email'             => $registration->invoicing_email ? trim((string) $registration->invoicing_email) : null,
            'invoicing_address'           => $registration->invoicing_address ?: null,
            'invoicing_address_extension' => $registration->invoicing_address_extension ?: null,
            'invoicing_postal_code'       => $registration->invoicing_postal_code ?: null,
            'invoicing_locality'          => $registration->invoicing_locality ?: null,
            'invoicing_note'              => $registration->invoicing_note ?: null,
        ];
    }

    /**
     * Normalise un nom d'organisation pour la comparaison anti-doublon.
     */
    public function normalizeName(?string $name): string
    {
        if (blank($name)) {
            return '';
        }

        $ascii = Str::lower(Str::ascii(trim($name)));
        $cleaned = preg_replace('/[^a-z0-9\s]/', ' ', $ascii) ?? $ascii;

        // Retirer les mentions juridiques/génériques seulement si cela ne vide pas la chaîne
        $stripped = preg_replace('/\b(sa|sarl|ag|gmbh|association|ecole primaire|ecole|commune de|ville de)\b/u', ' ', $cleaned) ?? $cleaned;
        $stripped = trim(preg_replace('/\s+/', ' ', $stripped) ?? '');

        if ($stripped !== '') {
            return $stripped;
        }

        return trim(preg_replace('/\s+/', ' ', $cleaned) ?? '');
    }

    /**
     * Recherche les clients existants susceptibles de correspondre à l'inscription.
     *
     * @param  Collection<int, Client>|null  $allClients  Cache optionnel pour éviter les requêtes répétées en masse
     * @return Collection<int, array{client: Client, score: int, confidence: string, reason: string}>
     */
    public function findCandidates(RunRegistration $registration, ?Collection $allClients = null): Collection
    {
        $data = $this->extractClientData($registration);
        $targetName = $this->normalizeName($data['name'] ?? null);
        $targetPostal = trim((string) ($data['postal_code'] ?? ''));

        $emails = collect([
            $registration->invoicing_email,
            $registration->contact_email,
            $data['email'] ?? null,
        ])
            ->filter()
            ->map(fn ($e) => Str::lower(trim((string) $e)))
            ->unique()
            ->values();

        $clients = $allClients ?? Client::query()
            ->select(['id', 'name', 'email', 'invoicing_email', 'postal_code', 'locality', 'address'])
            ->get();

        $schoolClientId = $registration->school?->client_id;
        $matches = collect();

        foreach ($clients as $client) {
            $score = 0;
            $reasons = [];

            if ($schoolClientId && $client->id === $schoolClientId) {
                $score = 100;
                $reasons[] = 'École liée à ce client';
            }

            $clientEmails = collect([$client->email, $client->invoicing_email])
                ->filter()
                ->map(fn ($e) => Str::lower(trim((string) $e)));

            if ($emails->isNotEmpty() && $clientEmails->intersect($emails)->isNotEmpty()) {
                $sameOrMissingName = $targetName === '' || $this->normalizeName($client->name) === '' || $targetName === $this->normalizeName($client->name);
                if ($sameOrMissingName) {
                    $score = max($score, 95);
                    $reasons[] = 'Même e-mail';
                } else {
                    $score = max($score, 75);
                    $reasons[] = 'Même e-mail mais nom différent (autre service ?)';
                }
            }

            $clientNormName = $this->normalizeName($client->name);
            $clientPostal = trim((string) ($client->postal_code ?? ''));

            if ($targetName !== '' && $clientNormName !== '') {
                if ($targetName === $clientNormName && $targetPostal !== '' && $clientPostal === $targetPostal) {
                    $score = max($score, 90);
                    $reasons[] = 'Même nom et NPA';
                } elseif ($targetName === $clientNormName) {
                    $score = max($score, 78);
                    $reasons[] = 'Même nom normalisé';
                } elseif ($targetPostal !== '' && $clientPostal === $targetPostal) {
                    similar_text($targetName, $clientNormName, $percent);
                    if ($percent >= 78.0) {
                        $score = max($score, 72);
                        $reasons[] = 'Nom proche et même NPA';
                    }
                }
            }

            if ($score > 0) {
                $matches->push([
                    'client'     => $client,
                    'score'      => $score,
                    'confidence' => $score >= 90 ? 'exact' : 'probable',
                    'reason'     => implode(' · ', $reasons),
                ]);
            }
        }

        return $matches->sortByDesc('score')->values();
    }

    /**
     * Regroupe plusieurs inscriptions sans client qui pointent vers le même client potentiel.
     *
     * @param  Collection<int, RunRegistration>  $registrations
     * @return array<string, array{
     *     key: string,
     *     registrations: Collection<int, RunRegistration>,
     *     representative: RunRegistration,
     *     data: array<string, mixed>,
     *     candidates: Collection<int, array{client: Client, score: int, confidence: string, reason: string}>,
     *     status: string
     * }>
     */
    public function groupRegistrations(Collection $registrations): array
    {
        if ($registrations instanceof \Illuminate\Database\Eloquent\Collection) {
            $registrations->loadMissing('school');
        }

        $allClients = Client::query()
            ->select(['id', 'name', 'email', 'invoicing_email', 'postal_code', 'locality', 'address'])
            ->get();

        $groups = [];

        foreach ($registrations as $registration) {
            if ($registration->client_id !== null) {
                continue;
            }

            $data = $this->extractClientData($registration);
            $emailKey = Str::lower(trim((string) ($data['invoicing_email'] ?: $data['email'] ?: '')));
            $nameKey = $this->normalizeName($data['name'] ?? '');
            $postalKey = trim((string) ($data['postal_code'] ?? ''));

            $key = match (true) {
                $registration->school_id !== null => 'school:'.$registration->school_id,
                $nameKey !== ''                   => 'name:'.$nameKey.'|'.($emailKey ?: $postalKey),
                $emailKey !== ''                  => 'email:'.$emailKey,
                default                           => 'reg:'.$registration->id,
            };

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'key'            => $key,
                    'registrations'  => collect(),
                    'representative' => $registration,
                    'data'           => $data,
                ];
            }

            $groups[$key]['registrations']->push($registration);
        }

        foreach ($groups as $key => &$group) {
            $candidates = $this->findCandidates($group['representative'], $allClients);
            $top = $candidates->first();

            $group['candidates'] = $candidates;
            $group['status'] = match (true) {
                $top !== null && $top['confidence'] === 'exact' => 'exact',
                $top !== null                                   => 'probable',
                default                                         => 'new',
            };
        }
        unset($group);

        return $groups;
    }

    /**
     * Crée un client depuis une inscription (ou un groupe d'inscriptions) et associe le contact.
     *
     * @param  Collection<int, RunRegistration>|array<int, RunRegistration>|null  $registrations
     * @param  array<string, mixed>  $overrides
     */
    public function createClientFromRegistration(
        RunRegistration $primaryRegistration,
        array $overrides = [],
        Collection|array|null $registrations = null,
    ): Client {
        return DB::transaction(function () use ($primaryRegistration, $overrides, $registrations): Client {
            $attributes = array_merge(
                $this->extractClientData($primaryRegistration),
                array_filter($overrides, fn ($v) => $v !== null && $v !== '')
            );

            $client = Client::create($attributes);

            $all = collect($registrations ?? [$primaryRegistration]);
            if ($all->isEmpty()) {
                $all = collect([$primaryRegistration]);
            }

            $this->associateRegistrationsToClient($all, $client, syncContact: true);

            if ($primaryRegistration->school && $primaryRegistration->school->client_id === null) {
                $primaryRegistration->school->update(['client_id' => $client->id]);
            }

            return $client;
        });
    }

    /**
     * Associe une ou plusieurs inscriptions à un client existant sans écraser ses données ni ses contacts existants.
     *
     * @param  Collection<int, RunRegistration>|array<int, RunRegistration>  $registrations
     */
    public function associateRegistrationsToClient(
        Collection|array $registrations,
        Client $client,
        bool $syncContact = true,
        bool $replaceInvoicingEmail = false,
    ): void {
        $items = collect($registrations);

        DB::transaction(function () use ($items, $client, $syncContact, $replaceInvoicingEmail): void {
            $ids = $items->pluck('id')->filter()->values();
            if ($ids->isNotEmpty()) {
                RunRegistration::whereIn('id', $ids)->update(['client_id' => $client->id]);
            }

            foreach ($items as $registration) {
                $registration->client_id = $client->id;
                if ($syncContact) {
                    $this->attachContactFromRegistration($client, $registration, $replaceInvoicingEmail);
                }
            }
        });
    }

    /**
     * Crée ou retrouve le contact de l'inscription et l'attache au client sans détacher les autres contacts.
     */
    public function attachContactFromRegistration(
        Client $client,
        RunRegistration $registration,
        bool $replaceInvoicingEmail = false,
    ): void {
        $contactEmail = $registration->contact_email ? Str::lower(trim((string) $registration->contact_email)) : null;
        $invoicingEmail = $registration->invoicing_email ? Str::lower(trim((string) $registration->invoicing_email)) : null;
        $candidateInvoicingEmail = $invoicingEmail ?: $contactEmail;

        // Ne renseigner l'e-mail de facturation du client que s'il est vide ou si l'utilisateur a demandé son remplacement
        if ($candidateInvoicingEmail && ($replaceInvoicingEmail || blank($client->invoicing_email))) {
            $client->update(['invoicing_email' => $candidateInvoicingEmail]);
        }

        if (! $contactEmail && (! $registration->contact_first_name && ! $registration->contact_last_name)) {
            return;
        }

        $contact = $contactEmail
            ? Contact::whereRaw('LOWER(email) = ?', [$contactEmail])->first()
            : null;

        if (! $contact) {
            $contact = Contact::create([
                'first_name' => $registration->contact_first_name ?: null,
                'last_name'  => $registration->contact_last_name ?: null,
                'email'      => $contactEmail,
                'phone'      => $registration->contact_phone ?: null,
            ]);
        }

        $role = ($invoicingEmail && $invoicingEmail === $contactEmail)
            ? ContactRoleEnum::Invoicing->value
            : ContactRoleEnum::Administration->value;

        $client->contacts()->syncWithoutDetaching([
            $contact->id => [
                'type' => $role,
                'note' => 'Inscription course #'.$registration->id,
            ],
        ]);
    }
}
