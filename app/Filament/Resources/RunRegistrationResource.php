<?php

namespace App\Filament\Resources;

use App\Models\Client;
use App\Models\School;
use Filament\Tables\Table;
use Filament\Actions\Action;
use Filament\Schemas\Schema;
use App\Helpers\CountryHelper;
use App\Enums\SchoolClassLevel;
use App\Models\RunRegistration;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Actions\ActionGroup;
use App\Enums\RunRegistrationType;
use Illuminate\Support\Facades\URL;
use Rap2hpoutre\FastExcel\FastExcel;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Text;
use Filament\Actions\DeleteBulkAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\TextColumn;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use App\Filament\Actions\InvoicePdfAction;
use App\Filament\Actions\SendInvoiceAction;
use App\Services\ClientProvisioningService;
use Filament\Schemas\Components\Utilities\Get;
use App\Filament\Actions\RelaunchInvoiceAction;
use App\Filament\Actions\PrintEliteContractAction;
use App\Filament\Actions\SendClientVouchersAction;
use App\Filament\Actions\RegistrationExportActions;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use App\Filament\Actions\GenerateRegistrationInvoiceAction;
use App\Filament\Actions\ReconcileRegistrationsTableAction;
use App\Filament\Actions\GenerateRegistrationInvoicesBulkAction;
use App\Filament\Actions\ProvisionRegistrationClientsBulkAction;
use App\Filament\Resources\RunRegistrationResource\Pages\EditRunRegistration;
use App\Filament\Resources\RunRegistrationResource\Pages\ListRunRegistrations;
use App\Filament\Resources\RunRegistrationResource\Pages\CreateRunRegistration;
use App\Filament\Resources\RunRegistrationResource\RelationManagers\RunRegistrationElementsRelationManager;

class RunRegistrationResource extends Resource
{
    protected static ?string $model = RunRegistration::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static string|\UnitEnum|null $navigationGroup = 'Courses';

    protected static ?string $modelLabel = 'Inscription course';

    protected static ?string $pluralModelLabel = 'Inscriptions courses';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('Details')
                    ->tabs([
                        Tab::make('Général')
                            ->schema([
                                Select::make('run_registration_type')
                                    ->label('Type d\'inscription')
                                    ->options(RunRegistrationType::class)
                                    ->required()
                                    ->reactive(),
                                Select::make('client_id')
                                    ->label('Client associé')
                                    ->relationship('client', 'name')
                                    ->searchable()
                                    ->preload()
                                    ->nullable(),
                                TextInput::make('company_name')
                                    ->label('Nom de l\'entreprise')
                                    ->visible(fn ($get) => in_array($get('run_registration_type'), ['company', RunRegistrationType::Company->value, RunRegistrationType::Company])),
                                Select::make('school_id')
                                    ->label('Établissement scolaire')
                                    ->relationship('school', 'name')
                                    ->searchable()
                                    ->preload()
                                    ->reactive()
                                    ->afterStateUpdated(function ($state, $set) {
                                        if ($state) {
                                            $school = School::find($state);
                                            if ($school) {
                                                $set('school_name', $school->name);
                                                $set('school_postal_code', $school->postal_code);
                                                $set('school_locality', $school->locality);
                                                $set('school_country', CountryHelper::DEFAULT);
                                                if ($school->client_id) {
                                                    $set('client_id', $school->client_id);
                                                }
                                            }
                                        }
                                    })
                                    ->visible(fn ($get) => in_array($get('run_registration_type'), ['school', RunRegistrationType::School->value, RunRegistrationType::School])),
                                TextInput::make('school_name')
                                    ->label('Nom de l\'école')
                                    ->visible(fn ($get) => in_array($get('run_registration_type'), ['school', RunRegistrationType::School->value, RunRegistrationType::School])),
                                TextInput::make('school_postal_code')
                                    ->label('N° Postal École')
                                    ->visible(fn ($get) => in_array($get('run_registration_type'), ['school', RunRegistrationType::School->value, RunRegistrationType::School])),
                                TextInput::make('school_locality')
                                    ->label('Localité École')
                                    ->visible(fn ($get) => in_array($get('run_registration_type'), ['school', RunRegistrationType::School->value, RunRegistrationType::School])),
                                TextInput::make('school_country')
                                    ->label('Pays École')
                                    ->default('SUI')
                                    ->visible(fn ($get) => in_array($get('run_registration_type'), ['school', RunRegistrationType::School->value, RunRegistrationType::School])),
                                Select::make('school_class_level')
                                    ->label('Niveau / Classe')
                                    ->options(SchoolClassLevel::class)
                                    ->visible(fn ($get) => in_array($get('run_registration_type'), ['school', RunRegistrationType::School->value, RunRegistrationType::School])),
                                TextInput::make('school_class_holder_first_name')
                                    ->label('Prénom titulaire classe')
                                    ->visible(fn ($get) => in_array($get('run_registration_type'), ['school', RunRegistrationType::School->value, RunRegistrationType::School])),
                                TextInput::make('school_class_holder_last_name')
                                    ->label('Nom titulaire classe')
                                    ->visible(fn ($get) => in_array($get('run_registration_type'), ['school', RunRegistrationType::School->value, RunRegistrationType::School])),
                                TextInput::make('school_class_holder_email')
                                    ->label('Email titulaire classe')
                                    ->visible(fn ($get) => in_array($get('run_registration_type'), ['school', RunRegistrationType::School->value, RunRegistrationType::School])),
                                TextInput::make('school_class_holder_phone')
                                    ->label('Tél titulaire classe')
                                    ->visible(fn ($get) => in_array($get('run_registration_type'), ['school', RunRegistrationType::School->value, RunRegistrationType::School])),
                                TextInput::make('school_class_holder_address')
                                    ->label('Adresse titulaire classe')
                                    ->visible(fn ($get) => in_array($get('run_registration_type'), ['school', RunRegistrationType::School->value, RunRegistrationType::School])),
                                TextInput::make('school_class_holder_postal_code')
                                    ->label('NPA titulaire classe')
                                    ->visible(fn ($get) => in_array($get('run_registration_type'), ['school', RunRegistrationType::School->value, RunRegistrationType::School])),
                                TextInput::make('school_class_holder_locality')
                                    ->label('Localité titulaire classe')
                                    ->visible(fn ($get) => in_array($get('run_registration_type'), ['school', RunRegistrationType::School->value, RunRegistrationType::School])),
                            ])->columns(2),

                        Tab::make('Personne de contact')
                            ->schema([
                                TextInput::make('contact_first_name')
                                    ->label('Prénom contact')
                                    ->required(),
                                TextInput::make('contact_last_name')
                                    ->label('Nom contact')
                                    ->required(),
                                TextInput::make('contact_email')
                                    ->label('Email contact')
                                    ->email()
                                    ->required(),
                                TextInput::make('contact_phone')
                                    ->label('Téléphone contact'),
                            ])->columns(2),

                        Tab::make('Facturation & Paiement')
                            ->schema([
                                TextInput::make('invoicing_company_name')
                                    ->label('Raison sociale facturation'),
                                TextInput::make('invoicing_address')
                                    ->label('Adresse facturation'),
                                TextInput::make('invoicing_address_extension')
                                    ->label('Complément adresse'),
                                TextInput::make('invoicing_postal_code')
                                    ->label('Code postal'),
                                TextInput::make('invoicing_locality')
                                    ->label('Localité facturation'),
                                TextInput::make('invoicing_email')
                                    ->label('Email facturation')
                                    ->email(),
                                TextInput::make('payment_iban')
                                    ->label('IBAN de paiement'),
                                Textarea::make('invoicing_note')
                                    ->label('Note de facturation'),
                                Textarea::make('payment_note')
                                    ->label('Note de paiement'),
                            ])->columns(2),
                    ])->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label('ID')
                    ->sortable(),
                TextColumn::make('run_registration_type')
                    ->label('Type')
                    ->badge()
                    ->sortable(),
                TextColumn::make('organism')
                    ->label('Organisme / Nom')
                    ->getStateUsing(fn ($record) => $record->company_name ?: ($record->school_name ?: ($record->contact_first_name.' '.$record->contact_last_name)))
                    ->searchable(query: function (Builder $query, string $search) {
                        return $query->where('company_name', 'like', "%{$search}%")
                            ->orWhere('school_name', 'like', "%{$search}%")
                            ->orWhere('contact_first_name', 'like', "%{$search}%")
                            ->orWhere('contact_last_name', 'like', "%{$search}%");
                    }),
                TextColumn::make('contact_name')
                    ->label('Personne de contact')
                    ->getStateUsing(fn ($record) => $record->contact_first_name.' '.$record->contact_last_name)
                    ->description(fn ($record) => $record->contact_email)
                    ->searchable(query: function (Builder $query, string $search) {
                        return $query->where('contact_first_name', 'like', "%{$search}%")
                            ->orWhere('contact_last_name', 'like', "%{$search}%")
                            ->orWhere('contact_email', 'like', "%{$search}%");
                    }),
                TextColumn::make('run_registration_elements_count')
                    ->label('Participants')
                    ->counts('runRegistrationElements')
                    ->sortable(),
                TextColumn::make('estimated_total')
                    ->label('Montant estimé')
                    ->getStateUsing(function (RunRegistration $record): string {
                        if ($record->run_registration_type === RunRegistrationType::Elite) {
                            return 'Élite (0 CHF)';
                        }

                        $total = $record->calculateEstimatedTotal();

                        return number_format($total, 2, '.', "'").' CHF';
                    })
                    ->description(function (RunRegistration $record): ?string {
                        $freeCount = $record->runRegistrationElements->where('has_free_registration_fee', true)->count();
                        if ($freeCount === 0) {
                            return null;
                        }

                        $paidCount = $record->runRegistrationElements->where('has_free_registration_fee', false)->count();

                        return "{$paidCount} payant(s) · {$freeCount} gratuit(s)";
                    })
                    ->color(fn (RunRegistration $record): string => $record->calculateEstimatedTotal() > 0 ? 'success' : 'gray'),
                TextColumn::make('locality')
                    ->label('Localité')
                    ->getStateUsing(fn ($record) => $record->invoicing_locality ?: $record->school_locality)
                    ->sortable(query: function (Builder $query, string $direction) {
                        return $query->orderBy('invoicing_locality', $direction);
                    })
                    ->searchable(query: function (Builder $query, string $search) {
                        return $query->where('invoicing_locality', 'like', "%{$search}%")
                            ->orWhere('school_locality', 'like', "%{$search}%");
                    }),
                TextColumn::make('client.name')
                    ->label('Client')
                    ->placeholder('Non associé')
                    ->url(fn (RunRegistration $record): ?string => $record->client_id ? ClientResource::getUrl('edit', ['record' => $record->client_id]) : null)
                    ->openUrlInNewTab()
                    ->searchable(),
                TextColumn::make('invoicing_target_email')
                    ->label('E-mail facturation')
                    ->getStateUsing(function (RunRegistration $record): ?string {
                        if ($record->client) {
                            return $record->client->invoicingContactEmail ?: 'Aucun e-mail';
                        }

                        return null;
                    })
                    ->placeholder('Client non associé')
                    ->description(function (RunRegistration $record): ?string {
                        $regEmail = $record->invoicing_email ?: $record->contact_email;

                        if (! $record->client) {
                            return $regEmail ? "Inscription : {$regEmail}" : null;
                        }

                        $clientEmail = $record->client->invoicingContactEmail;

                        if ($regEmail && $clientEmail && strcasecmp(trim($regEmail), trim($clientEmail)) !== 0) {
                            return "Inscription : {$regEmail} (différent)";
                        }

                        return null;
                    })
                    ->color(function (RunRegistration $record): ?string {
                        if (! $record->client) {
                            return 'gray';
                        }

                        if (blank($record->client->invoicingContactEmail)) {
                            return 'danger';
                        }

                        $regEmail = $record->invoicing_email ?: $record->contact_email;
                        if ($regEmail && strcasecmp(trim($regEmail), trim($record->client->invoicingContactEmail)) !== 0) {
                            return 'warning';
                        }

                        return null;
                    })
                    ->copyable()
                    ->searchable(query: function (Builder $query, string $search) {
                        return $query->whereHas('client', function (Builder $q) use ($search) {
                            $q->where('invoicing_email', 'like', "%{$search}%")
                                ->orWhere('email', 'like', "%{$search}%");
                        })->orWhere('invoicing_email', 'like', "%{$search}%");
                    }),
                TextColumn::make('invoice_status')
                    ->label('Facture')
                    ->badge()
                    ->color(fn ($record) => $record->invoice ? ($record->invoice->status?->value === 'paid' ? 'success' : 'info') : 'gray')
                    ->getStateUsing(function ($record) {
                        if (! $record->invoice) {
                            return 'Non générée';
                        }
                        $num = $record->invoice->number;
                        $statusLabel = is_object($record->invoice->status) && method_exists($record->invoice->status, 'getLabel')
                            ? $record->invoice->status->getLabel()
                            : (string) ($record->invoice->status?->value ?? $record->invoice->status);

                        return "#{$num} ({$statusLabel})";
                    })
                    ->url(fn ($record) => $record->invoice_id ? InvoiceResource::getUrl('edit', ['record' => $record->invoice_id]) : null)
                    ->openUrlInNewTab(),
                TextColumn::make('created_at')
                    ->label('Créé le')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('run_registration_type')
                    ->label('Type d\'inscription')
                    ->options(RunRegistrationType::class),
                SelectFilter::make('school_class_level')
                    ->label('Degré scolaire')
                    ->options(SchoolClassLevel::class),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),

                    // Fast Client Association
                    Action::make('associateClient')
                        ->label('Associer à un client')
                        ->icon('heroicon-o-user-group')
                        ->schema(function (RunRegistration $record): array {
                            $regEmail = $record->invoicing_email ?: $record->contact_email;
                            $clientsById = Client::orderBy('name')->get(['id', 'name', 'invoicing_email', 'email'])->keyBy('id');

                            return [
                                Select::make('client_id')
                                    ->label('Sélectionner le client')
                                    ->options($clientsById->pluck('name', 'id')->all())
                                    ->searchable()
                                    ->live()
                                    ->required(),
                                Text::make(function (Get $get) use ($clientsById, $regEmail): string {
                                    $clientId = $get('client_id');
                                    if (! $clientId) {
                                        return 'E-mail de l\'inscription : '.($regEmail ?: 'aucun');
                                    }
                                    $client = $clientsById->get((int) $clientId);
                                    $currentEmail = $client?->invoicing_email ?: ($client?->email ?: 'aucun');

                                    return "E-mail facturation actuel du client : {$currentEmail} · E-mail de l'inscription : ".($regEmail ?: 'aucun');
                                }),
                                Checkbox::make('replace_invoicing_email')
                                    ->label('Remplacer l\'e-mail de facturation du client par : '.($regEmail ?: ''))
                                    ->default(false)
                                    ->visible(filled($regEmail)),
                            ];
                        })
                        ->action(function (RunRegistration $record, array $data) {
                            $client = Client::findOrFail((int) $data['client_id']);
                            app(ClientProvisioningService::class)->associateRegistrationsToClient(
                                [$record],
                                $client,
                                syncContact: true,
                                replaceInvoicingEmail: (bool) ($data['replace_invoicing_email'] ?? false),
                            );
                            Notification::make()->title('Client associé avec succès.')->success()->send();
                        }),

                    // Quick Client Creation (with duplicate check)
                    Action::make('createClient')
                        ->label('Créer client rapide')
                        ->icon('heroicon-o-user-plus')
                        ->modalHeading('Créer un nouveau client à partir de cette inscription')
                        ->modalDescription('Vérifiez les coordonnées pré-remplies avant de créer le client.')
                        ->schema(function (RunRegistration $record): array {
                            $service = app(ClientProvisioningService::class);
                            $data = $service->extractClientData($record);
                            $candidates = $service->findCandidates($record);

                            $components = [];
                            if ($candidates->isNotEmpty()) {
                                $top = $candidates->first();
                                $components[] = Text::make(
                                    'Attention, client existant similaire détecté : '.$top['client']->name.' ('.$top['reason'].'). '
                                    .'Utilisez « Associer à un client » si c\'est le même organisme.'
                                )->color('warning');
                            }

                            $components[] = TextInput::make('name')
                                ->label('Nom du client')
                                ->default($data['name'])
                                ->required();

                            $components[] = TextInput::make('email')
                                ->label('E-mail')
                                ->email()
                                ->default($data['email']);

                            $components[] = TextInput::make('address')
                                ->label('Adresse')
                                ->default($data['address']);

                            $components[] = TextInput::make('postal_code')
                                ->label('NPA')
                                ->default($data['postal_code']);

                            $components[] = TextInput::make('locality')
                                ->label('Localité')
                                ->default($data['locality']);

                            return $components;
                        })
                        ->action(function (RunRegistration $record, array $data) {
                            app(ClientProvisioningService::class)->createClientFromRegistration($record, [
                                'name'        => $data['name'] ?? null,
                                'email'       => $data['email'] ?? null,
                                'address'     => $data['address'] ?? null,
                                'postal_code' => $data['postal_code'] ?? null,
                                'locality'    => $data['locality'] ?? null,
                            ]);

                            Notification::make()->title('Client créé et associé !')->success()->send();
                        })
                        ->visible(fn ($record) => $record->client_id === null),

                    // Automatic / Update Invoice Generation
                    GenerateRegistrationInvoiceAction::make()
                        ->label('Facturer les inscriptions'),

                    // Open Generated Invoice Direct Link
                    Action::make('openInvoice')
                        ->label('Ouvrir la facture')
                        ->icon('heroicon-o-arrow-top-right-on-square')
                        ->color('info')
                        ->url(fn (RunRegistration $record) => $record->invoice_id ? InvoiceResource::getUrl('edit', ['record' => $record->invoice_id]) : null)
                        ->openUrlInNewTab()
                        ->visible(fn (RunRegistration $record) => $record->invoice_id !== null),

                    InvoicePdfAction::make()->invoiceUsing(fn (RunRegistration $record) => $record->invoice),
                    SendInvoiceAction::make()->invoiceUsing(fn (RunRegistration $record) => $record->invoice),
                    RelaunchInvoiceAction::make()->invoiceUsing(fn (RunRegistration $record) => $record->invoice),

                    // Imprimer Contrat Élite (PDF)
                    PrintEliteContractAction::make(),
                    SendClientVouchersAction::make(),

                    // Open Public Signed Form
                    Action::make('openPublicForm')
                        ->label('Ouvrir l\'interface publique')
                        ->icon('heroicon-o-arrow-top-right-on-square')
                        ->url(fn (RunRegistration $record) => URL::signedRoute('front.run-registration.edit', [
                            'registration' => $record->id,
                        ]))
                        ->openUrlInNewTab(),
                ]),
            ])
            ->headerActions([
                ActionGroup::make([
                    ReconcileRegistrationsTableAction::make(),
                    // Export Elite
                    Action::make('exportElite')
                        ->label('Export Élite')
                        ->icon('heroicon-o-sparkles')
                        ->color('warning')
                        ->action(function () {
                            $records = RunRegistration::where('run_registration_type', 'elite')->get();
                            $data = collect();
                            foreach ($records as $registration) {
                                foreach ($registration->runRegistrationElements as $element) {
                                    $data->push([
                                        'ID Dossier'          => $registration->id,
                                        'Nom'                 => $element->last_name,
                                        'Prénom'              => $element->first_name,
                                        'Date Naissance'      => $element->birthdate?->format('d.m.Y'),
                                        'Sexe'                => $element->gender?->value ?? $element->gender,
                                        'Nationalité'         => $element->nationality,
                                        'Email'               => $element->email,
                                        'Course'              => $element->run?->name ?? $element->run_name,
                                        'Bloc'                => $element->bloc,
                                        'Adresse'             => $element->address,
                                        'Complément'          => $element->address_extension,
                                        'Code Postal'         => $element->postal_code,
                                        'Localité'            => $element->locality,
                                        'Pays'                => $element->country,
                                        'IBAN'                => $element->iban ?: $registration->payment_iban,
                                        'Frais offerts'       => $element->has_free_registration_fee ? 'Oui' : 'Non',
                                        'Prime départ'        => $element->has_bonus_start ? 'Oui' : 'Non',
                                        'Montant départ'      => $element->bonus_start_amount,
                                        'Montant classement'  => $element->bonus_ranking_amount,
                                        'Montant arrivée'     => $element->bonus_arrival_amount,
                                        'Hébergement'         => $element->has_accommodation ? 'Oui' : 'Non',
                                        'Hébergement Ven'     => $element->accommodation_friday ? 'Oui' : 'Non',
                                        'Hébergement Sam'     => $element->accommodation_saturday ? 'Oui' : 'Non',
                                        'Précisions héb.'     => $element->accommodation_precision,
                                        'Remboursement frais' => $element->has_expense_reimbursement ? 'Oui' : 'Non',
                                        'Précisions frais'    => $element->expense_reimbursement_precision,
                                    ]);
                                }
                            }

                            if ($data->isEmpty()) {
                                Notification::make()->title('Aucune donnée Élite à exporter.')->warning()->send();

                                return null;
                            }

                            return (new FastExcel($data))->download('export_elite_'.date('Ymd_His').'.xlsx');
                        }),

                    ...RegistrationExportActions::header(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    ProvisionRegistrationClientsBulkAction::make(),
                    GenerateRegistrationInvoicesBulkAction::make(),
                    ...RegistrationExportActions::bulk(),
                ]),
            ]);
    }

    public static function generateDatasportSchoolExcel($registrations)
    {
        $data = collect();

        foreach ($registrations as $registration) {
            foreach ($registration->runRegistrationElements as $element) {
                $gender = is_object($element->gender) ? $element->gender->value : ($element->gender ?? '');
                $birthdate = $element->birthdate ? $element->birthdate->format('d.m.Y') : '';
                $classLevel = is_object($registration->school_class_level) ? $registration->school_class_level->value : ($registration->school_class_level ?? '');
                $schoolEtClass = trim(($registration->school_name ?? '').' '.$classLevel);
                $maitre = trim(($registration->school_class_holder_first_name ?? '').' '.($registration->school_class_holder_last_name ?? ''));

                $data->push([
                    'Nom'                            => $element->last_name,
                    'Prénom'                         => $element->first_name,
                    'Date de naissance (jj.mm.aaaa)' => $birthdate,
                    'Genre'                          => $gender,
                    'Nationalité'                    => $element->nationality ?: ($element->country ?: CountryHelper::DEFAULT),
                    'E-mail'                         => $element->email ?: $registration->contact_email,
                    'Code postal'                    => $element->postal_code ?: ($registration->school_postal_code ?: $registration->invoicing_postal_code),
                    'Lieu'                           => $element->locality ?: ($registration->school_locality ?: $registration->invoicing_locality),
                    'Pays'                           => $element->country ?: ($registration->school_country ?: CountryHelper::DEFAULT),
                    'Etablissement et classe'        => $schoolEtClass,
                    'Prénom du responsable '         => $registration->contact_first_name,
                    'Nom du responsable '            => $registration->contact_last_name,
                    'Maître'                         => $maitre,
                    'Etablissement'                  => $registration->school_name,
                    'Degré'                          => $classLevel,
                ]);
            }
        }

        if ($data->isEmpty()) {
            Notification::make()->title('Aucune inscription École à exporter.')->warning()->send();

            return null;
        }

        return (new FastExcel($data))->download('export_datasport_ecoles_'.date('Ymd_His').'.xlsx');
    }

    /**
     * Export interclasses : une ligne par classe (établissement, degré, titulaire, contact, nombre de participants).
     */
    public static function generateSchoolClassesExcel($registrations)
    {
        $data = collect();

        foreach ($registrations as $registration) {
            $classLevel = is_object($registration->school_class_level) ? $registration->school_class_level->value : ($registration->school_class_level ?? '');

            $data->push([
                'Établissement scolaire'           => $registration->school_name,
                'Degré'                            => $classLevel,
                'Nom du titulaire'                 => $registration->school_class_holder_last_name,
                'Prénom du titulaire'              => $registration->school_class_holder_first_name,
                'E-mail du titulaire'              => $registration->school_class_holder_email,
                'Prénom de la personne de contact' => $registration->contact_first_name,
                'Nom de la personne de contact'    => $registration->contact_last_name,
                'E-mail de la personne de contact' => $registration->contact_email,
                'Nombre de participants'           => $registration->runRegistrationElements->count(),
            ]);
        }

        if ($data->isEmpty()) {
            Notification::make()->title('Aucune inscription interclasses à exporter.')->warning()->send();

            return null;
        }

        return (new FastExcel($data))->download('export_classes_interclasses_'.date('Ymd_His').'.xlsx');
    }

    public static function generateDatasportCompanyExcel($registrations)
    {
        $data = collect();

        foreach ($registrations as $registration) {
            foreach ($registration->runRegistrationElements as $element) {
                $gender = is_object($element->gender) ? $element->gender->value : ($element->gender ?? '');
                if (strtolower($gender) === 'male' || strtolower($gender) === 'homme') {
                    $gender = 'M';
                } elseif (strtolower($gender) === 'female' || strtolower($gender) === 'femme') {
                    $gender = 'F';
                }

                $birthdate = $element->birthdate ? $element->birthdate->format('d.m.Y') : '';
                $companyName = $registration->company_name ?: ($element->team ?: '');
                $bloc = $element->bloc ?: ($element->run?->name ?? ($element->run_name ?? ''));

                $data->push([
                    'Nom'                            => $element->last_name,
                    'Prénom'                         => $element->first_name,
                    'Date de naissance (jj.mm.aaaa)' => $birthdate,
                    'Genre'                          => $gender,
                    'Nationalité'                    => $element->nationality ?: CountryHelper::DEFAULT,
                    'E-mail'                         => $element->email ?: $registration->contact_email,
                    'Nom de l\'entreprise'           => $companyName,
                    'Bloc de départ souhaité'        => $bloc,
                    'Vidéo'                          => $element->with_video ? 'oui' : 'non',
                ]);
            }
        }

        if ($data->isEmpty()) {
            Notification::make()->title('Aucune inscription entreprise à exporter.')->warning()->send();

            return null;
        }

        return (new FastExcel($data))->download('export_datasport_entreprises_'.date('Ymd_His').'.xlsx');
    }

    public static function generateDatasportGroupExcel($registrations)
    {
        $data = collect();

        foreach ($registrations as $registration) {
            foreach ($registration->runRegistrationElements as $element) {
                $gender = is_object($element->gender) ? $element->gender->value : ($element->gender ?? '');
                if (strtolower($gender) === 'male' || strtolower($gender) === 'homme') {
                    $gender = 'M';
                } elseif (strtolower($gender) === 'female' || strtolower($gender) === 'femme') {
                    $gender = 'F';
                }

                $birthdate = $element->birthdate ? $element->birthdate->format('d.m.Y') : '';
                $clubName = $element->team ?: ($registration->company_name ?: '');
                $runName = $element->run?->name ?? ($element->run_name ?? '');

                $data->push([
                    'Nom'                            => $element->last_name,
                    'Prénom'                         => $element->first_name,
                    'Date de naissance (jj.mm.aaaa)' => $birthdate,
                    'Genre'                          => $gender,
                    'Nationalité'                    => $element->nationality ?: CountryHelper::DEFAULT,
                    'E-mail'                         => $element->email ?: $registration->contact_email,
                    'Nom du club'                    => $clubName,
                    'Course'                         => $runName,
                    'Vidéo'                          => $element->with_video ? 'oui' : 'non',
                ]);
            }
        }

        if ($data->isEmpty()) {
            Notification::make()->title('Aucune inscription Groupe à exporter.')->warning()->send();

            return null;
        }

        return (new FastExcel($data))->download('export_datasport_groupes_'.date('Ymd_His').'.xlsx');
    }

    public static function generateAggregatedExcel($registrations)
    {
        $data = collect();

        foreach ($registrations as $reg) {
            $typeLabel = $reg->run_registration_type instanceof RunRegistrationType
                ? $reg->run_registration_type->getLabel()
                : (string) $reg->run_registration_type;

            $client = $reg->client;
            $invoice = $reg->invoice;

            $elements = $reg->runRegistrationElements;
            $totalParticipants = $elements->count();
            $freeCount = $elements->where('has_free_registration_fee', true)->count();
            $paidCount = $totalParticipants - $freeCount;

            $data->push([
                'ID dossier'                   => $reg->id,
                'Type'                         => $typeLabel,
                'Organisme / entreprise'       => $reg->company_name ?: ($reg->school_name ?: ($reg->contact_first_name.' '.$reg->contact_last_name)),
                'Degré'                        => is_object($reg->school_class_level) ? $reg->school_class_level->value : ($reg->school_class_level ?? ''),
                'Titulaire'                    => trim($reg->school_class_holder_first_name.' '.$reg->school_class_holder_last_name),
                'Adresse titulaire'            => $reg->school_class_holder_address,
                'NPA titulaire'                => $reg->school_class_holder_postal_code,
                'Localité titulaire'           => $reg->school_class_holder_locality,
                'Personne de contact'          => trim($reg->contact_first_name.' '.$reg->contact_last_name),
                'Email de contact'             => $reg->contact_email,
                'Téléphone de contact'         => $reg->contact_phone,
                'Facturation - raison sociale' => $reg->invoicing_company_name,
                'Facturation - adresse'        => $reg->invoicing_address,
                'Facturation - complément'     => $reg->invoicing_address_extension,
                'Facturation - code postal'    => $reg->invoicing_postal_code ?: $reg->school_postal_code,
                'Facturation - localité'       => $reg->invoicing_locality ?: $reg->school_locality,
                'Facturation - email'          => $reg->invoicing_email,
                'IBAN de paiement'             => $reg->payment_iban,
                'Client partenaire lié'        => $client?->name ?? 'Non associé',
                'Quota inclus contrat (CDN)'   => $client ? (int) $client->cdn_vouchers_quota : 0,
                'Participants totaux'          => $totalParticipants,
                'Dossards inclus appliqués'    => $freeCount,
                'Dossards payants'             => $paidCount,
                'Nombre filles (F)'            => $reg->girls_count,
                'Nombre garçons (M)'           => $reg->boys_count,
                'Montant estimé (CHF)'         => $reg->estimated_total,
                'N° Facture'                   => $invoice?->number ?? 'Non facturé',
                'Statut facture'               => $invoice ? ($invoice->status?->value ?? $invoice->status) : 'Aucune',
                'Date création'                => $reg->created_at?->format('d.m.Y H:i'),
            ]);
        }

        if ($data->isEmpty()) {
            Notification::make()->title('Aucune donnée à exporter.')->warning()->send();

            return null;
        }

        return (new FastExcel($data))->download('export_inscriptions_recapitulatif_'.date('Ymd_His').'.xlsx');
    }

    public static function generateDetailedParticipantsExcel($registrations)
    {
        $data = collect();

        foreach ($registrations as $reg) {
            $typeLabel = $reg->run_registration_type instanceof RunRegistrationType
                ? $reg->run_registration_type->getLabel()
                : (string) $reg->run_registration_type;

            $client = $reg->client;
            $invoice = $reg->invoice;

            foreach ($reg->runRegistrationElements as $element) {
                $gender = is_object($element->gender) ? $element->gender->value : ($element->gender ?? '');
                if (strtolower($gender) === 'male' || strtolower($gender) === 'homme') {
                    $gender = 'M';
                } elseif (strtolower($gender) === 'female' || strtolower($gender) === 'femme') {
                    $gender = 'F';
                }

                $birthdate = $element->birthdate ? $element->birthdate->format('d.m.Y') : '';
                $runName = $element->run?->name ?? ($element->run_name ?? '');
                $cost = (float) ($element->run?->provision?->product?->price?->amount ?? ($element->run?->cost ?? 0));
                $effectiveCost = $element->has_free_registration_fee ? 0.00 : $cost;

                $data->push([
                    'ID dossier'             => $reg->id,
                    'Type inscription'       => $typeLabel,
                    'Organisme / entreprise' => $reg->company_name ?: ($reg->school_name ?: ($reg->contact_first_name.' '.$reg->contact_last_name)),
                    'Client partenaire lié'  => $client?->name ?? 'Non associé',
                    'Nom participant'        => $element->last_name,
                    'Prénom participant'     => $element->first_name,
                    'Date de naissance'      => $birthdate,
                    'Genre'                  => $gender,
                    'Nationalité'            => $element->nationality ?: 'SUI',
                    'Email participant'      => $element->email ?: $reg->contact_email,
                    'Course'                 => $runName,
                    'Bloc de départ'         => $element->bloc ?: '',
                    'Équipe / entreprise'    => $element->team ?: ($reg->company_name ?: ''),
                    'Frais offerts / inclus' => $element->has_free_registration_fee ? 'Oui' : 'Non',
                    'Prix unitaire (CHF)'    => $cost,
                    'Facturé effectif (CHF)' => $effectiveCost,
                    'Option vidéo'           => $element->with_video ? 'Oui' : 'Non',
                    'N° Facture'             => $invoice?->number ?? 'Non facturé',
                    'Statut facture'         => $invoice ? ($invoice->status?->value ?? $invoice->status) : 'Aucune',
                ]);
            }
        }

        if ($data->isEmpty()) {
            Notification::make()->title('Aucun participant à exporter.')->warning()->send();

            return null;
        }

        return (new FastExcel($data))->download('export_participants_detail_'.date('Ymd_His').'.xlsx');
    }

    public static function getRelations(): array
    {
        return [
            RunRegistrationElementsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListRunRegistrations::route('/'),
            'create' => CreateRunRegistration::route('/create'),
            'edit'   => EditRunRegistration::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['client', 'invoice', 'runRegistrationElements.run'])
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }
}
