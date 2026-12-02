<?php

declare(strict_types=1);

namespace App\Filament\Imports;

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
                ->requiredMapping()
                ->rules(['required', 'max:255']),
            ImportColumn::make('last_name')
                ->requiredMapping()
                ->rules(['required', 'max:255']),
            ImportColumn::make('birthdate')
                ->rules(['nullable', 'date']),
            ImportColumn::make('gender')
                ->rules(['nullable', 'in:M,F']),
            ImportColumn::make('nationality')
                ->rules(['nullable', 'max:255']),
            ImportColumn::make('email')
                ->rules(['nullable', 'email', 'max:255']),
            ImportColumn::make('team')
                ->rules(['nullable', 'max:255']),
            ImportColumn::make('address')
                ->rules(['nullable', 'max:255']),
            ImportColumn::make('address_extension')
                ->rules(['nullable', 'max:255']),
            ImportColumn::make('postal_code')
                ->rules(['nullable', 'max:50']),
            ImportColumn::make('locality')
                ->rules(['nullable', 'max:255']),
            ImportColumn::make('country')
                ->rules(['nullable', 'max:255']),
            ImportColumn::make('iban')
                ->rules(['nullable', 'max:255']),
            ImportColumn::make('has_free_registration_fee')
                ->boolean(),
            ImportColumn::make('has_bonus_start')
                ->boolean(),
            ImportColumn::make('bonus_start_amount')
                ->numeric()
                ->rules(['nullable', 'numeric', 'min:0']),
            ImportColumn::make('bonus_ranking_amount')
                ->numeric()
                ->rules(['nullable', 'numeric', 'min:0']),
            ImportColumn::make('bonus_arrival_amount')
                ->numeric()
                ->rules(['nullable', 'numeric', 'min:0']),
            ImportColumn::make('has_accommodation')
                ->boolean(),
            ImportColumn::make('accommodation_friday')
                ->boolean(),
            ImportColumn::make('accommodation_saturday')
                ->boolean(),
            ImportColumn::make('accommodation_precision')
                ->rules(['nullable', 'string']),
            ImportColumn::make('has_expense_reimbursement')
                ->boolean(),
            ImportColumn::make('expense_reimbursement_precision')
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

    public static function getCompletedNotificationBody(Import $import): string
    {
        $body = number_format($import->successful_rows).' coureur(s) élite importé(s) ou mis à jour.';
        if ($failedRowsCount = $import->getFailedRowsCount()) {
            $body .= ' '.number_format($failedRowsCount).' ligne(s) en erreur.';
        }

        return $body;
    }
}
