<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Client;
use Illuminate\Support\Str;
use App\Models\RunRegistration;
use Illuminate\Support\Collection;

/**
 * Parse un tableau Excel/TSV de facturation (copié-collé) et le rapproche
 * des inscriptions de courses et des clients existants.
 */
class RegistrationTableReconciler
{
    public function __construct(
        protected ClientProvisioningService $provisioning,
    ) {}

    /**
     * Parse un texte TSV (copié depuis Excel) en lignes normalisées,
     * en fusionnant les lignes de continuation multi-tarifs ou de commentaires.
     *
     * @return array<int, array{
     *     name: string,
     *     address: ?string,
     *     address_extension: ?string,
     *     postal_code: ?string,
     *     locality: ?string,
     *     email: ?string,
     *     comment: ?string,
     *     count: ?int,
     *     total: ?float
     * }>
     */
    public function parseTsv(string $raw): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        $rows = [];

        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }

            $cols = array_map('trim', explode("\t", $line));
            $cols = array_pad($cols, 10, '');

            // Ignorer la ligne d'en-tête
            if ($index === 0 && (
                Str::contains(Str::lower($cols[0]), 'entreprise')
                || Str::contains(Str::lower($cols[5]), 'mail')
                || Str::contains(Str::lower($cols[7]), 'nombre')
            )) {
                continue;
            }

            $name = $cols[0];
            $comment = $cols[6] !== '' ? $cols[6] : null;
            $count = is_numeric($cols[7]) ? (int) $cols[7] : null;
            $unitPrice = $this->parseNumber($cols[8]);
            $total = $this->parseNumber($cols[9]);

            // Ligne de continuation (tarif supplémentaire ou commentaire sur l'entité précédente)
            if ($name === '' && ! empty($rows)) {
                $lastIdx = array_key_last($rows);
                $prev = &$rows[$lastIdx];

                if ($comment !== null) {
                    $prev['comment'] = $prev['comment']
                        ? $prev['comment'].' | '.$comment
                        : $comment;
                }

                // Éviter de doubler le compteur si la ligne répète un commentaire avec le même total et sans prix unitaire
                $isDuplicateCommentRow = $comment !== null
                    && $unitPrice === null
                    && $count !== null
                    && $count === $prev['count']
                    && $total !== null
                    && $prev['total'] !== null
                    && abs($total - $prev['total']) < 0.01;

                if (! $isDuplicateCommentRow && $count !== null) {
                    $prev['count'] = ($prev['count'] ?? 0) + $count;
                }

                if ($prev['total'] === null && $total !== null) {
                    $prev['total'] = $total;
                }

                unset($prev);

                continue;
            }

            if ($name === '') {
                continue;
            }

            $rows[] = [
                'name'              => $name,
                'address'           => $cols[1] !== '' ? $cols[1] : null,
                'address_extension' => $cols[2] !== '' ? $cols[2] : null,
                'postal_code'       => $cols[3] !== '' ? $cols[3] : null,
                'locality'          => $cols[4] !== '' ? $cols[4] : null,
                'email'             => $cols[5] !== '' ? Str::lower($cols[5]) : null,
                'comment'           => $comment,
                'count'             => $count,
                'total'             => $total,
            ];
        }

        return $rows;
    }

    /**
     * Rapproche chaque ligne parsée avec les inscriptions et clients en base.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    public function reconcile(array $rows): array
    {
        $registrations = RunRegistration::with(['client', 'invoice', 'runRegistrationElements.run'])->get();
        $clients = Client::query()
            ->select([
                'id', 'name', 'email', 'invoicing_email',
                'address', 'address_extension', 'postal_code', 'locality',
                'invoicing_address', 'invoicing_address_extension', 'invoicing_postal_code', 'invoicing_locality',
                'invoicing_note',
            ])
            ->get();

        $results = [];

        foreach ($rows as $idx => $row) {
            $normTarget = $this->provisioning->normalizeName($row['name']);
            $registration = $this->matchRegistration($row, $normTarget, $registrations);
            $client = $registration?->client ?? $this->matchClient($row, $normTarget, $clients);

            $diffs = [];

            if (! $registration) {
                $diffs[] = 'Aucune inscription trouvée en base';
            }

            if (! $client) {
                $diffs[] = 'Client manquant';
            } else {
                $clientEmail = $client->invoicingContactEmail ? Str::lower(trim((string) $client->invoicingContactEmail)) : null;
                if ($row['email'] && $row['email'] !== $clientEmail) {
                    $diffs[] = 'E-mail différent (base : '.($clientEmail ?: 'aucun').' → tableau : '.$row['email'].')';
                }

                $clientExt = $client->invoicing_address_extension ?: $client->address_extension;
                if ($row['address_extension'] && trim((string) $clientExt) !== $row['address_extension']) {
                    $diffs[] = 'Complément adresse à ajouter/maj';
                }
            }

            if ($registration) {
                $baseCount = $registration->runRegistrationElements->count();
                $baseTotal = $registration->calculateEstimatedTotal();

                if ($row['count'] !== null && $row['count'] !== $baseCount) {
                    $diffs[] = "Nb participants différent (base : {$baseCount} → tableau : {$row['count']})";
                }

                if ($row['total'] !== null && abs($row['total'] - $baseTotal) > 0.05) {
                    $diffs[] = 'Montant différent (base : '.number_format($baseTotal, 2, '.', "'").' → tableau : '.number_format($row['total'], 2, '.', "'").' CHF)';
                }
            }

            if ($row['comment']) {
                $diffs[] = 'Note : '.$row['comment'];
            }

            $hasAmountOrRegIssue = ! $registration
                || collect($diffs)->contains(fn ($d) => str_starts_with($d, 'Nb participants') || str_starts_with($d, 'Montant différent'));

            $status = match (true) {
                $diffs === []        => 'ok',
                $hasAmountOrRegIssue => 'warning',
                default              => 'syncable',
            };

            $results[] = [
                'index'        => $idx,
                'row'          => $row,
                'registration' => $registration,
                'client'       => $client,
                'diffs'        => $diffs,
                'status'       => $status,
            ];
        }

        return $results;
    }

    /**
     * Crée ou met à jour le client (coordonnées de facturation + e-mail + note) et l'associe à l'inscription.
     *
     * @param  array<string, mixed>  $row
     */
    public function applyRowSync(array $row, ?RunRegistration $registration, ?Client $client): Client
    {
        $attributes = array_filter([
            'invoicing_email'             => $row['email'],
            'invoicing_address'           => $row['address'],
            'invoicing_address_extension' => $row['address_extension'],
            'invoicing_postal_code'       => $row['postal_code'],
            'invoicing_locality'          => $row['locality'],
        ], fn ($v) => $v !== null && $v !== '');

        if ($row['comment']) {
            $existingNote = trim((string) ($client?->invoicing_note ?? ''));
            if ($existingNote === '') {
                $attributes['invoicing_note'] = $row['comment'];
            } elseif (! Str::contains($existingNote, $row['comment'])) {
                $attributes['invoicing_note'] = $existingNote.' | '.$row['comment'];
            }
        }

        if (! $client) {
            $createData = array_merge([
                'name'         => $row['name'],
                'email'        => $row['email'],
                'address'      => $row['address'],
                'postal_code'  => $row['postal_code'],
                'locality'     => $row['locality'],
                'country_code' => 'CH',
            ], $attributes);

            $client = Client::create($createData);
        } elseif ($attributes !== []) {
            $client->update($attributes);
        }

        if ($registration && $registration->client_id !== $client->id) {
            $this->provisioning->associateRegistrationsToClient([$registration], $client, syncContact: true);
        }

        return $client;
    }

    /**
     * @param  Collection<int, RunRegistration>  $registrations
     */
    protected function matchRegistration(array $row, string $normTarget, Collection $registrations): ?RunRegistration
    {
        if ($normTarget === '') {
            return null;
        }

        $best = null;
        $bestScore = 0;

        foreach ($registrations as $registration) {
            $regName = $registration->invoicing_company_name
                ?: ($registration->company_name ?: $registration->school_name);
            $normReg = $this->provisioning->normalizeName($regName);

            if ($normReg === '') {
                continue;
            }

            if ($normReg === $normTarget) {
                return $registration;
            }

            similar_text($normTarget, $normReg, $percent);
            if ($percent >= 84.0 && $percent > $bestScore) {
                $bestScore = $percent;
                $best = $registration;
            }
        }

        return $best;
    }

    /**
     * @param  Collection<int, Client>  $clients
     */
    protected function matchClient(array $row, string $normTarget, Collection $clients): ?Client
    {
        if ($normTarget === '') {
            return null;
        }

        foreach ($clients as $client) {
            if ($this->provisioning->normalizeName($client->name) === $normTarget) {
                return $client;
            }
        }

        return null;
    }

    protected function parseNumber(string $value): ?float
    {
        $clean = str_replace(["'", ' ', "\u{00A0}", 'CHF'], '', trim($value));
        $clean = str_replace(',', '.', $clean);

        return is_numeric($clean) ? (float) $clean : null;
    }
}
