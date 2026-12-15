<?php

declare(strict_types=1);

namespace App\Filament\Actions;

use Throwable;
use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\RunRegistration;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Text;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use App\Services\ClientProvisioningService;
use Illuminate\Database\Eloquent\Collection;
use Filament\Schemas\Components\Utilities\Get;

/**
 * Associe ou crée en masse les clients des inscriptions sélectionnées,
 * avec regroupement intra-lot et détection des doublons existants.
 */
class ProvisionRegistrationClientsBulkAction extends BulkAction
{
    public static function getDefaultName(): ?string
    {
        return 'provisionClients';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Associer / créer les clients')
            ->icon('heroicon-o-user-plus')
            ->modalHeading('Associer ou créer les clients en masse')
            ->modalDescription('Les inscriptions sans client sont regroupées par organisation. Vérifiez les correspondances détectées avant de valider.')
            ->modalSubmitActionLabel('Appliquer les actions')
            ->modalWidth('4xl')
            ->deselectRecordsAfterCompletion()
            ->schema(function (Collection $records): array {
                $service = app(ClientProvisioningService::class);
                $alreadyLinkedCount = $records->whereNotNull('client_id')->count();
                $groups = array_values($service->groupRegistrations($records));

                if (empty($groups)) {
                    return [
                        Text::make('Toutes les inscriptions sélectionnées ont déjà un client associé.')
                            ->color('warning'),
                    ];
                }

                $exactCount = collect($groups)->where('status', 'exact')->count();
                $probableCount = collect($groups)->where('status', 'probable')->count();
                $newCount = collect($groups)->where('status', 'new')->count();

                $components = [
                    Text::make(
                        count($groups).' groupe(s) sans client'
                        ." · {$exactCount} correspondance(s) exacte(s)"
                        ." · {$probableCount} doublon(s) probable(s)"
                        ." · {$newCount} nouveau(x) client(s)"
                        .($alreadyLinkedCount ? " · {$alreadyLinkedCount} déjà liée(s) ignorée(s)" : '')
                    )->weight('bold'),
                ];

                $categoryOptions = ClientCategory::orderBy('name')->pluck('name', 'id')->all();
                $clientsById = Client::orderBy('name')
                    ->get(['id', 'name', 'invoicing_email', 'email'])
                    ->keyBy('id');
                $clientOptions = $clientsById->pluck('name', 'id')->all();

                foreach ($groups as $index => $group) {
                    $prefix = "groups.g_{$index}";
                    $regCount = $group['registrations']->count();
                    $data = $group['data'];
                    $topCandidate = $group['candidates']->first();
                    $topClient = is_array($topCandidate) ? ($topCandidate['client'] ?? null) : null;

                    $statusHint = match ($group['status']) {
                        'exact'    => 'Correspondance exacte : '.$topCandidate['client']->name.' ('.$topCandidate['reason'].')',
                        'probable' => 'Doublon probable : '.$topCandidate['client']->name.' ('.$topCandidate['reason'].') — vérifiez avant de créer',
                        default    => 'Aucun client existant détecté',
                    };

                    $defaultMode = match ($group['status']) {
                        'exact', 'probable' => 'associate',
                        default             => 'create',
                    };

                    $components[] = Section::make(($data['name'] ?: 'Sans nom')." ({$regCount} inscription".($regCount > 1 ? 's' : '').')')
                        ->description($statusHint)
                        ->compact()
                        ->collapsible()
                        ->collapsed($group['status'] === 'exact')
                        ->schema([
                            Hidden::make("{$prefix}.registration_ids")
                                ->default(json_encode($group['registrations']->pluck('id')->values()->all())),

                            Select::make("{$prefix}.mode")
                                ->label('Action')
                                ->options([
                                    'associate' => 'Associer à un client existant',
                                    'create'    => 'Créer un nouveau client',
                                    'skip'      => 'Ignorer',
                                ])
                                ->default($defaultMode)
                                ->live()
                                ->required(),

                            Select::make("{$prefix}.client_id")
                                ->label('Client existant')
                                ->options($clientOptions)
                                ->default($topClient?->id)
                                ->searchable()
                                ->live()
                                ->visible(fn (Get $get): bool => $get("{$prefix}.mode") === 'associate')
                                ->required(fn (Get $get): bool => $get("{$prefix}.mode") === 'associate'),

                            Text::make(function (Get $get) use ($clientsById, $prefix, $data): string {
                                $clientId = $get("{$prefix}.client_id");
                                $selectedClient = $clientId ? $clientsById->get((int) $clientId) : null;
                                $currentEmail = $selectedClient?->invoicing_email ?: ($selectedClient?->email ?: 'aucun');
                                $regEmail = $data['invoicing_email'] ?: ($data['email'] ?: 'aucun');

                                return "E-mail facturation actuel du client : {$currentEmail} · E-mail de l'inscription : {$regEmail}";
                            })
                                ->columnSpanFull()
                                ->visible(fn (Get $get): bool => $get("{$prefix}.mode") === 'associate'),

                            Checkbox::make("{$prefix}.replace_invoicing_email")
                                ->label('Remplacer l\'e-mail de facturation du client par : '.($data['invoicing_email'] ?: $data['email']))
                                ->default($topClient ? blank($topClient->invoicing_email) : false)
                                ->columnSpanFull()
                                ->visible(fn (Get $get): bool => $get("{$prefix}.mode") === 'associate' && filled($data['invoicing_email'] ?: $data['email'])),

                            TextInput::make("{$prefix}.name")
                                ->label('Nom du nouveau client')
                                ->default($data['name'])
                                ->visible(fn (Get $get): bool => $get("{$prefix}.mode") === 'create')
                                ->required(fn (Get $get): bool => $get("{$prefix}.mode") === 'create'),

                            TextInput::make("{$prefix}.email")
                                ->label('E-mail principal / facturation')
                                ->email()
                                ->default($data['email'])
                                ->visible(fn (Get $get): bool => $get("{$prefix}.mode") === 'create'),

                            Select::make("{$prefix}.category_id")
                                ->label('Catégorie (optionnel)')
                                ->options($categoryOptions)
                                ->searchable()
                                ->visible(fn (Get $get): bool => $get("{$prefix}.mode") === 'create'),
                        ])
                        ->columns(2);
                }

                return $components;
            })
            ->action(function (array $data): void {
                $groupsData = $data['groups'] ?? [];
                if (empty($groupsData)) {
                    return;
                }

                $service = app(ClientProvisioningService::class);
                $associated = 0;
                $created = 0;
                $skipped = 0;
                $errors = [];

                foreach ($groupsData as $groupData) {
                    $mode = $groupData['mode'] ?? 'skip';
                    $regIds = json_decode((string) ($groupData['registration_ids'] ?? '[]'), true) ?: [];
                    $registrations = RunRegistration::with('school')->whereIn('id', $regIds)->get();

                    if ($registrations->isEmpty() || $mode === 'skip') {
                        $skipped++;

                        continue;
                    }

                    try {
                        if ($mode === 'associate') {
                            $client = Client::findOrFail((int) $groupData['client_id']);
                            $replaceEmail = (bool) ($groupData['replace_invoicing_email'] ?? false);
                            $service->associateRegistrationsToClient($registrations, $client, syncContact: true, replaceInvoicingEmail: $replaceEmail);
                            $associated++;
                        } elseif ($mode === 'create') {
                            $overrides = [
                                'name'        => $groupData['name'] ?? null,
                                'email'       => $groupData['email'] ?? null,
                                'category_id' => $groupData['category_id'] ?? null,
                            ];
                            $service->createClientFromRegistration($registrations->first(), $overrides, $registrations);
                            $created++;
                        }
                    } catch (Throwable $e) {
                        report($e);
                        $errors[] = ($groupData['name'] ?? 'Groupe').' : '.$e->getMessage();
                    }
                }

                $summary = "{$created} client(s) créé(s), {$associated} groupe(s) associé(s)";
                if ($skipped > 0) {
                    $summary .= ", {$skipped} ignoré(s)";
                }

                if (! empty($errors)) {
                    Notification::make()
                        ->title('Traitement terminé avec des erreurs')
                        ->body($summary."\n".implode("\n", $errors))
                        ->warning()
                        ->persistent()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Clients traités avec succès')
                    ->body($summary)
                    ->success()
                    ->send();
            });
    }
}
