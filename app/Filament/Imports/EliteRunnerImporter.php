<?php

declare(strict_types=1);

namespace App\Filament\Imports;

use App\Models\Run;
use App\Helpers\CountryHelper;
use App\Models\RunRegistration;
use App\Enums\RunRegistrationType;
use App\Models\RunRegistrationElement;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Models\Import;

class EliteRunnerImporter extends Importer
{
    protected static ?string $model = RunRegistrationElement::class;

    public function getJobConnection(): ?string
    {
        return 'sync';
    }

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('first_name')
                ->label('Prénom')
                ->requiredMapping()
                ->rules(['required', 'max:255']),
            ImportColumn::make('last_name')
                ->label('Nom')
                ->requiredMapping()
                ->rules(['required', 'max:255']),
            ImportColumn::make('birthdate')
                ->label('Date de naissance')
                ->rules(['nullable', 'date']),
            ImportColumn::make('gender')
                ->label('Genre')
                ->castStateUsing(fn (?string $state): ?string => self::normalizeGender($state))
                ->rules(['nullable', 'in:M,F']),
            self::countryColumn('nationality', 'Nationalité'),
            ImportColumn::make('email')
                ->label('Email')
                ->castStateUsing(fn (?string $state): ?string => self::normalizeEmail($state))
                ->rules(['nullable', 'email', 'max:255']),
            ImportColumn::make('team')
                ->label('Équipe / Club')
                ->rules(['nullable', 'max:255']),
            ImportColumn::make('run_id')
                ->label('Course (nom ou ID)')
                ->castStateUsing(fn (mixed $state): ?int => self::resolveRunId($state))
                ->rules(['nullable', 'integer', 'exists:runs,id']),
            ImportColumn::make('address')
                ->label('Adresse')
                ->rules(['nullable', 'max:255']),
            ImportColumn::make('address_extension')
                ->label('Complément d\'adresse')
                ->rules(['nullable', 'max:255']),
            ImportColumn::make('postal_code')
                ->label('Code postal')
                ->rules(['nullable', 'max:50']),
            ImportColumn::make('locality')
                ->label('Localité')
                ->rules(['nullable', 'max:255']),
            self::countryColumn('country', 'Pays'),
            ImportColumn::make('iban')
                ->label('IBAN')
                ->rules(['nullable', 'max:255']),
            self::booleanColumn('has_free_registration_fee', 'Dossard offert'),
            self::booleanColumn('has_bonus_start', 'Prime de départ'),
            ImportColumn::make('bonus_start_amount')
                ->label('Montant prime de départ')
                ->numeric()
                ->rules(['nullable', 'numeric', 'min:0']),
            ImportColumn::make('bonus_ranking_amount')
                ->label('Montant prime de classement')
                ->numeric()
                ->rules(['nullable', 'numeric', 'min:0']),
            ImportColumn::make('bonus_arrival_amount')
                ->label('Montant prime d\'arrivée')
                ->numeric()
                ->rules(['nullable', 'numeric', 'min:0']),
            self::booleanColumn('has_accommodation', 'Hébergement pris en charge'),
            self::booleanColumn('accommodation_friday', 'Nuitée du vendredi'),
            self::booleanColumn('accommodation_saturday', 'Nuitée du samedi'),
            ImportColumn::make('accommodation_precision')
                ->label('Précisions hébergement')
                ->rules(['nullable', 'string']),
            self::booleanColumn('has_expense_reimbursement', 'Remboursement des frais'),
            ImportColumn::make('expense_reimbursement_precision')
                ->label('Précisions remboursement de frais')
                ->rules(['nullable', 'string']),
        ];
    }

    public function resolveRecord(): ?RunRegistrationElement
    {
        $firstName = mb_strtolower(trim((string) ($this->data['first_name'] ?? '')));
        $lastName = mb_strtolower(trim((string) ($this->data['last_name'] ?? '')));

        // Anti-doublon : met à jour si le couple prénom + nom existe déjà en Élite
        $existing = RunRegistrationElement::whereHas('runRegistration', function ($query) {
            $query->where('run_registration_type', RunRegistrationType::Elite->value);
        })
            ->whereRaw('LOWER(first_name) = ?', [$firstName])
            ->whereRaw('LOWER(last_name) = ?', [$lastName])
            ->first();

        if ($existing) {
            return $existing;
        }

        // Sinon crée l'inscription parente Élite + le coureur
        $registration = RunRegistration::create([
            'run_registration_type' => RunRegistrationType::Elite,
        ]);

        return new RunRegistrationElement([
            'run_registration_id' => $registration->id,
        ]);
    }

    protected function beforeSave(): void
    {
        // Si la course est fournie, synchronise aussi son nom
        if (! empty($this->record->run_id)) {
            $run = Run::find($this->record->run_id);
            if ($run) {
                $this->record->run_name = $run->name;
            }

            return;
        }

        // Sinon tente de résoudre la course Élite selon le genre du coureur
        $gender = is_object($this->record->gender)
            ? $this->record->gender->value
            : (string) ($this->record->gender ?? '');

        if ($gender !== '') {
            $run = Run::query()
                ->where('gender', strtoupper($gender))
                ->where(function ($query) {
                    $query->whereJsonContains('available_for_types', RunRegistrationType::Elite->value)
                        ->orWhereNull('available_for_types');
                })
                ->first();

            if ($run) {
                $this->record->run_id = $run->id;
                $this->record->run_name = $run->name;
            }
        }
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        $body = number_format($import->successful_rows).' coureur(s) élite importé(s) ou mis à jour.';
        if ($failedRowsCount = $import->getFailedRowsCount()) {
            $body .= ' '.number_format($failedRowsCount).' ligne(s) en erreur.';
        }

        return $body;
    }

    private static function booleanColumn(string $name, string $label): ImportColumn
    {
        return ImportColumn::make($name)
            ->label($label)
            ->castStateUsing(fn (mixed $state): bool => self::castBoolean($state))
            ->rules(['boolean']);
    }

    private static function countryColumn(string $name, string $label): ImportColumn
    {
        return ImportColumn::make($name)
            ->label($label)
            ->castStateUsing(fn (?string $state): ?string => self::normalizeCountryCode($state))
            ->rules(['nullable', 'max:255']);
    }

    public static function castBoolean(mixed $state): bool
    {
        if (is_bool($state)) {
            return $state;
        }

        if ($state === null) {
            return false;
        }

        $normalized = mb_strtolower(trim((string) $state));

        return in_array($normalized, ['1', 'true', 'yes', 'y', 'oui', 'o', 'vrai', 'x'], true);
    }

    public static function normalizeGender(?string $state): ?string
    {
        if ($state === null || trim($state) === '') {
            return null;
        }

        return match (mb_strtolower(trim($state))) {
            'm', 'h', 'homme', 'male', 'masculin'        => 'M',
            'f', 'femme', 'female', 'féminin', 'feminin' => 'F',
            default                                      => mb_strtoupper(trim($state)),
        };
    }

    public static function normalizeCountryCode(?string $state): ?string
    {
        if ($state === null || trim($state) === '') {
            return null;
        }

        $trimmed = trim($state);
        $upper = mb_strtoupper($trimmed);
        $options = CountryHelper::getOptions();

        if (array_key_exists($upper, $options)) {
            return $upper;
        }

        $aliases = [
            'CH'          => 'SUI',
            'SUISSE'      => 'SUI',
            'SWITZERLAND' => 'SUI',
            'SCHWEIZ'     => 'SUI',
            'SVIZZERA'    => 'SUI',
            'FR'          => 'FRA',
            'DE'          => 'GER',
            'ALLEMAGNE'   => 'GER',
            'DEUTSCHLAND' => 'GER',
            'IT'          => 'ITA',
            'ITALIE'      => 'ITA',
            'ES'          => 'ESP',
            'ESPAGNE'     => 'ESP',
            'PT'          => 'POR',
            'BE'          => 'BEL',
            'BELGIQUE'    => 'BEL',
            'GB'          => 'GBR',
            'UK'          => 'GBR',
            'ROYAUME-UNI' => 'GBR',
            'US'          => 'USA',
            'ÉTATS-UNIS'  => 'USA',
            'ETATS-UNIS'  => 'USA',
            'AT'          => 'AUT',
            'AUTRICHE'    => 'AUT',
            'NL'          => 'NED',
            'PAYS-BAS'    => 'NED',
            'KE'          => 'KEN',
            'ET'          => 'ETH',
            'ÉTHIOPIE'    => 'ETH',
            'ETHIOPIE'    => 'ETH',
            'MA'          => 'MAR',
            'MAROC'       => 'MAR',
        ];

        if (isset($aliases[$upper])) {
            return $aliases[$upper];
        }

        $lower = mb_strtolower($trimmed);
        foreach ($options as $code => $label) {
            $cleanLabel = mb_strtolower((string) preg_replace('/\s*\([A-Z]{3}\)$/', '', $label));
            if ($lower === $cleanLabel) {
                return $code;
            }
        }

        return $trimmed;
    }

    public static function normalizeEmail(?string $state): ?string
    {
        if ($state === null || trim($state) === '') {
            return null;
        }

        // Certains exports contiennent plusieurs emails séparés par ";" ou "," : on garde le premier
        $parts = preg_split('/[;,]+/', $state);
        $first = trim((string) ($parts[0] ?? ''));

        return $first !== '' ? $first : null;
    }

    public static function resolveRunId(mixed $state): ?int
    {
        if ($state === null || trim((string) $state) === '') {
            return null;
        }

        $trimmed = trim((string) $state);

        if (is_numeric($trimmed)) {
            return (int) $trimmed;
        }

        $target = mb_strtolower($trimmed);
        $run = Run::query()
            ->get(['id', 'name'])
            ->first(fn (Run $run): bool => mb_strtolower((string) $run->name) === $target);

        return $run?->id;
    }
}
