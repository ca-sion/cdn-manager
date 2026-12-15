<?php

namespace App\Filament\Resources;

use Exception;
use Filament\Forms;
use App\Models\Client;
use App\Models\Edition;
use App\Models\Provision;
use App\Helpers\AppHelper;
use Filament\Tables\Table;
use Filament\Actions\Action;
use Filament\Schemas\Schema;
use App\Models\ClientCategory;
use App\Models\ClientEngagement;
use App\Models\ProvisionElement;
use App\Services\InvoiceService;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Actions\ActionGroup;
use Filament\Support\Enums\Width;
use App\Enums\EngagementStageEnum;
use App\Enums\EngagementStatusEnum;
use Filament\Tables\Filters\Filter;
use Illuminate\Contracts\View\View;
use App\Services\ClientMergeService;
use Filament\Forms\Components\Radio;
use App\Enums\BannerPickupStatusEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Tabs;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use App\Filament\Actions\ClientPdfAction;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Actions\ForceDeleteBulkAction;
use App\Filament\Actions\InvoiceActionGroup;
use Filament\Tables\Columns\TextInputColumn;
use Illuminate\Database\Eloquent\Collection;
use Spatie\MediaLibrary\Support\MediaStream;
use App\Filament\Actions\ClientMailingAction;
use App\Filament\Actions\CopyEmailBulkAction;
use App\Filament\Actions\SendInvoiceBulkAction;
use App\Filament\Actions\Support\ClientMailing;
use App\Filament\Actions\FillBannerPickupAction;
use App\Filament\Actions\SendBannerPickupAction;
use App\Filament\Actions\SendMediaMissingAction;
use App\Filament\Actions\SendVouchersBulkAction;
use App\Filament\Actions\ClientMailingBulkAction;
use App\Filament\Actions\SendClientVouchersAction;
use App\Filament\Actions\RelaunchInvoiceBulkAction;
use App\Filament\Actions\SendBannerPickupBulkAction;
use App\Filament\Actions\SendMediaMissingBulkAction;
use App\Filament\Actions\SendVipInvitationBulkAction;
use App\Filament\Actions\SendBannerPickupRelaunchAction;
use App\Filament\Actions\SendMediaMissingRelaunchAction;
use App\Filament\Actions\GenerateClientInvoicesBulkAction;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use App\Filament\Resources\ClientResource\Pages\EditClient;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use App\Filament\Actions\SendBannerPickupRelaunchBulkAction;
use App\Filament\Actions\SendMediaMissingRelaunchBulkAction;
use App\Filament\Resources\ClientResource\Pages\ListClients;
use App\Filament\Resources\ClientResource\Pages\CreateClient;
use App\Filament\Resources\ClientResource\RelationManagers\ContactsRelationManager;
use App\Filament\Resources\ClientResource\RelationManagers\InvoicesRelationManager;
use App\Filament\Resources\ClientResource\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\ClientResource\RelationManagers\ProvisionElementsRelationManager;

class ClientResource extends Resource
{
    protected static ?string $model = Client::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-home-modern';

    protected static ?string $pluralModelLabel = 'Clients';

    protected static ?string $modelLabel = 'Client';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'email', 'long_name', 'note'];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Tabs::make('Tabs')
                    ->persistTabInQueryString()
                    ->tabs([
                        Tab::make('Base')
                            ->columns(2)
                            ->schema([
                                TextInput::make('name')
                                    ->label('Nom')
                                    ->required(),
                                TextInput::make('long_name')
                                    ->label('Nom long'),
                                Select::make('category_id')
                                    ->searchable()
                                    ->label('Catégorie')
                                    ->required()
                                    ->relationship('category', 'name'),
                                Textarea::make('note')
                                    ->label('Note'),
                            ]),
                        Tab::make('Contact')
                            ->columns(12)
                            ->schema([
                                TextInput::make('email')
                                    ->label('Email')
                                    ->email()
                                    ->columnSpan(4),
                                TextInput::make('phone')
                                    ->label('Téléphone')
                                    ->tel()
                                    ->columnSpan(4),
                                TextInput::make('website')
                                    ->label('Site web')
                                    ->columnSpan(4),
                                TextInput::make('address')
                                    ->label('Adresse')
                                    ->required()
                                    ->columnSpan(4),
                                TextInput::make('address_extension')
                                    ->label('Adresse (complément)')
                                    ->columnSpan(3),
                                TextInput::make('postal_code')
                                    ->label('Code postal')
                                    ->required()
                                    ->columnSpan(2),
                                TextInput::make('locality')
                                    ->label('Localité')
                                    ->required()
                                    ->columnSpan(3),
                                /*
                            Forms\Components\TextInput::make('country_code')
                                ->label('Pays'),
                            */
                            ]),
                        Tab::make('Facturation')
                            ->columns(2)
                            ->schema([
                                Fieldset::make('Contact et adresse de facturation')
                                    // ->description('Laisser vide si pas de changement par rapport à l\'adresse de base')
                                    ->columns(12)
                                    ->schema([
                                        TextInput::make('invoicing_name')
                                            ->label('Nom')
                                            ->columnSpan(6),
                                        TextInput::make('invoicing_email')
                                            ->label('Email')
                                            ->columnSpan(6),
                                        TextInput::make('invoicing_address')
                                            ->label('Adresse')
                                            ->columnSpan(4),
                                        TextInput::make('invoicing_address_extension')
                                            ->label('Adresse (complément)')
                                            ->columnSpan(3),
                                        TextInput::make('invoicing_postal_code')
                                            ->label('Code postal')
                                            ->columnSpan(2),
                                        TextInput::make('invoicing_locality')
                                            ->label('Localité')
                                            ->columnSpan(3),
                                    ]),
                                Fieldset::make('Relation bancaire')
                                    ->columns(3)
                                    ->schema([
                                        TextInput::make('ide')
                                            ->label('CH-IDE'),
                                        TextInput::make('iban')
                                            ->label('IBAN'),
                                        TextInput::make('iban_qr')
                                            ->label('QR IBAN'),
                                    ]),
                                Textarea::make('invoicing_note')
                                    ->label('Note pour la facturation')
                                    ->autosize()
                                    ->columnSpanFull(),
                            ]),
                        Tab::make('Style')
                            ->schema([
                                SpatieMediaLibraryFileUpload::make('logo')
                                    ->label('Logo')
                                    ->collection('logos')
                                    ->image()
                                    ->imagePreviewHeight('100')
                                    ->openable()
                                    ->downloadable(),
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('category.name')
                    ->label('Catégorie')
                    ->badge()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('currentEngagement.stage')
                    ->label('Progression')
                    ->badge()
                    ->toggleable(),
                TextColumn::make('currentEngagement.status')
                    ->label('Statut')
                    ->badge()
                    ->toggleable(),
                TextInputColumn::make('currentEngagement.responsible')
                    ->label('Responsable')
                    ->toggleable(),
                TextColumn::make('name')
                    ->label('Nom')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('long_name')
                    ->label('Raison sociale')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->searchable(),
                SpatieMediaLibraryImageColumn::make('logo')
                    ->label('Logo')
                    ->collection('logos'),
                TextColumn::make('email')
                    ->label('E-mail')
                    ->copyable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable()
                    ->searchable(),
                TextColumn::make('invoicing_email')
                    ->label('E-mail facturation')
                    ->copyable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable()
                    ->searchable(),
                TextColumn::make('phone')
                    ->label('Téléphone')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable()
                    ->searchable(),
                TextColumn::make('address')
                    ->label('Adresse')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable()
                    ->searchable(),
                TextColumn::make('address_extension')
                    ->label('Complément d\'adresse')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable()
                    ->searchable(),
                TextColumn::make('locality')
                    ->label('Localité')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable()
                    ->searchable(),
                TextColumn::make('postal_code')
                    ->label('NPA')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable()
                    ->searchable(),
                TextColumn::make('vouchers_summary')
                    ->label('Vouchers')
                    ->state(function (Client $record) {
                        $cdnQuota = $record->cdn_vouchers_quota;
                        $trailQuota = $record->trail_vouchers_quota;
                        $assigned = $record->assigned_vouchers_count;

                        if ($cdnQuota === 0 && $trailQuota === 0 && $assigned === 0) {
                            return null;
                        }

                        $parts = [];
                        if ($cdnQuota > 0 || $assigned > 0) {
                            $parts[] = "CDN: {$assigned}/{$cdnQuota}";
                        }
                        if ($trailQuota > 0) {
                            $parts[] = "Trail: {$trailQuota}";
                        }

                        return implode(' | ', $parts);
                    })
                    ->badge()
                    ->color(fn (Client $record) => $record->missing_vouchers_count > 0 ? 'warning' : 'success')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('banner_pickup_status')
                    ->label('Banderoles')
                    ->state(fn (Client $record): ?BannerPickupStatusEnum => $record->bannerPickupStatus())
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('currentEngagement.sent_at')
                    ->label('Env. le')
                    ->date()
                    ->dateTimeTooltip('d.m.Y H:i:s')
                    ->toggleable(),
                TextColumn::make('currentEngagement.viewed_at')
                    ->label('Vu le')
                    ->date()
                    ->dateTimeTooltip('d.m.Y H:i:s')
                    ->toggleable(),
                TextColumn::make('currentEngagement.relaunched_at')
                    ->label('Rel. le')
                    ->date()
                    ->dateTimeTooltip('d.m.Y H:i:s')
                    ->toggleable(),
                TextColumn::make('to_invoice_summary')
                    ->label('À facturer')
                    ->state(function (Client $record): ?string {
                        $preview = InvoiceService::previewInvoiceByClient($record->id);
                        if ($preview['action'] === 'nothing') {
                            return null;
                        }

                        return $preview['count'].' prest. · '.number_format($preview['amount'], 0, '.', "'").' CHF';
                    })
                    ->badge()
                    ->color('warning')
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('current_invoices_list')
                    ->label('Factures')
                    ->state(fn (Client $record): ?string => $record->currentInvoices->isNotEmpty() ? '1' : null)
                    ->toggleable()
                    ->formatStateUsing(fn (Model $record): View => view(
                        'tables.columns.client-invoices',
                        ['record' => $record],
                    )),
            ])
            ->filters([
                TrashedFilter::make(),
                Filter::make('to_invoice')
                    ->label('Prestations à facturer')
                    ->query(function (Builder $query): Builder {
                        $candidateIds = Client::query()
                            ->whereHas('currentProvisionElements', function (Builder $q) {
                                $q->where('has_product', true)
                                    ->orWhere(fn (Builder $q2) => $q2->whereNull('has_product')->whereHas('provision', fn (Builder $p) => $p->whereNotNull('product_id')));
                            })
                            ->pluck('id')
                            ->all();

                        if ($candidateIds === []) {
                            return $query->whereRaw('1 = 0');
                        }

                        InvoiceService::prime($candidateIds);
                        $toInvoiceIds = collect($candidateIds)
                            ->filter(fn (int $id) => InvoiceService::previewInvoiceByClient($id)['action'] !== 'nothing')
                            ->values()
                            ->all();

                        return $toInvoiceIds !== []
                            ? $query->whereIn('id', $toInvoiceIds)
                            : $query->whereRaw('1 = 0');
                    }),
                SelectFilter::make('category')
                    ->label('Catégorie')
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->relationship('category', 'name'),
                SelectFilter::make('stage')
                    ->label('Progression')
                    ->options(EngagementStageEnum::class)
                    ->query(function (Builder $query, array $data): Builder {
                        if (empty($data['value'])) {
                            return $query;
                        }

                        return $query->whereHas('currentEngagement', function (Builder $query) use ($data) {
                            $query->where('stage', $data['value']);
                        });
                    }),

                SelectFilter::make('status')
                    ->label('Statut')
                    ->options(EngagementStatusEnum::class)
                    ->query(function (Builder $query, array $data): Builder {
                        if (empty($data['value'])) {
                            return $query;
                        }

                        return $query->whereHas('currentEngagement', function (Builder $query) use ($data) {
                            $query->where('status', $data['value']);
                        });
                    }),
                SelectFilter::make('provision_in')
                    ->label('Prestations')
                    ->multiple()
                    ->searchable()
                    ->options(fn () => Provision::orderBy('name')->pluck('name', 'id')->all())
                    ->query(function (Builder $query, array $data): Builder {
                        $values = $data['values'] ?? [];
                        if (empty($values)) {
                            return $query;
                        }

                        $editionId = AppHelper::getCurrentEditionId() ?? config('cdn.default_edition_id');

                        return $query->whereRelation('provisionElements', function (Builder $query) use ($values, $editionId) {
                            $query->whereIn('provision_id', $values)
                                ->where('edition_id', $editionId);
                        });
                    }),
                SelectFilter::make('provision_not_in')
                    ->label('N\'a pas les prestations')
                    ->multiple()
                    ->searchable()
                    ->options(fn () => Provision::orderBy('name')->pluck('name', 'id')->all())
                    ->query(function (Builder $query, array $data): Builder {
                        $values = $data['values'] ?? [];
                        if (empty($values)) {
                            return $query;
                        }

                        $editionId = AppHelper::getCurrentEditionId() ?? config('cdn.default_edition_id');

                        return $query->whereDoesntHave('provisionElements', function (Builder $query) use ($values, $editionId) {
                            $query->whereIn('provision_id', $values)
                                ->where('edition_id', $editionId);
                        });
                    }),
                SelectFilter::make('banner_pickup_status')
                    ->label('Récupération banderoles')
                    ->options(BannerPickupStatusEnum::class)
                    ->query(function (Builder $query, array $data): Builder {
                        $statusValue = $data['value'] ?? null;
                        $bannerIds = ProvisionElement::bannerProvisionIds();

                        if (blank($statusValue) || $bannerIds === []) {
                            return $query;
                        }

                        $matchingIds = Client::query()
                            ->whereHas('currentProvisionElements', fn (Builder $q) => $q->whereIn('provision_id', $bannerIds))
                            ->with('currentProvisionElements')
                            ->get()
                            ->filter(fn (Client $client): bool => $client->bannerPickupStatus()?->value === $statusValue)
                            ->pluck('id')
                            ->all();

                        return $query->whereIn('id', $matchingIds);
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    ClientPdfAction::make(),
                    SendClientVouchersAction::make(),
                    SendMediaMissingAction::make(),
                    SendMediaMissingRelaunchAction::make(),
                    SendBannerPickupAction::make(),
                    SendBannerPickupRelaunchAction::make(),
                    FillBannerPickupAction::make(),
                ])->iconButton(),
                ActionGroup::make(
                    collect(ClientMailing::DEFINITIONS)->keys()->map(fn (string $key) => ClientMailingAction::for($key))->all()
                )
                    ->label('Envois')
                    ->icon('heroicon-o-paper-airplane')
                    ->iconButton(),
                InvoiceActionGroup::make(
                    invoice: fn (Client $record) => $record->latestInvoice(),
                    clientId: fn (?Model $record) => $record?->id,
                    withRegistrations: true,
                )->iconButton(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    GenerateClientInvoicesBulkAction::make(),
                    SendInvoiceBulkAction::make()->invoiceUsing(fn (Client $record) => $record->latestInvoice()),
                    RelaunchInvoiceBulkAction::make()->invoiceUsing(fn (Client $record) => $record->latestInvoice()),
                    ClientMailingBulkAction::for('send_advertiser_form'),
                    BulkAction::make('send_company_registration_invitation')
                        ->label('Envoyer invitation inscription entreprise (Lien signé)')
                        ->icon('heroicon-o-paper-airplane')
                        ->color('warning')
                        ->action(function (Collection $records) {
                            $sentCount = 0;
                            foreach ($records as $client) {
                                $signedUrl = URL::signedRoute('front.run-registration.create', [
                                    'type'      => 'company',
                                    'client_id' => $client->id,
                                ]);

                                try {
                                    $editionId = AppHelper::getCurrentEditionId() ?? config('cdn.default_edition_id');
                                    $vouchers = $client->vouchers()->where('edition_id', $editionId)->get();

                                    $client->notify(new ClientSendVouchers(
                                        $vouchers,
                                        "Veuillez utiliser ce lien pré-rempli pour compléter l'inscription de vos coureurs d'entreprise :\n".$signedUrl,
                                        $client->trail_vouchers_quota
                                    ));
                                    $sentCount++;
                                } catch (Exception $e) {
                                    // Ignore mail errors
                                }
                            }
                            Notification::make()
                                ->title($sentCount.' invitation(s) d\'inscription entreprise envoyée(s)')
                                ->success()
                                ->send();
                        }),
                    ClientMailingBulkAction::for('relaunch_advertiser_form'),
                    ClientMailingBulkAction::for('send_interclass_donors_email'),
                    ClientMailingBulkAction::for('relaunch_interclass_donors_email'),
                    SendMediaMissingBulkAction::make(),
                    SendMediaMissingRelaunchBulkAction::make(),
                    SendBannerPickupBulkAction::make(),
                    SendBannerPickupRelaunchBulkAction::make(),
                    SendVipInvitationBulkAction::make()->forRecipients(),
                    SendVouchersBulkAction::make(),
                    BulkAction::make('mark_as_relaunched')
                        ->label('Marquer comme relancé (manuellement)')
                        ->icon('heroicon-o-check-badge')
                        ->color('info')
                        ->action(function (Collection $records) {
                            foreach ($records as $client) {
                                // ClientEngagement
                                $engagement = $client->currentEngagement()->firstOrCreate([
                                    'edition_id' => AppHelper::getCurrentEditionId(),
                                ]);
                                $engagement->stage = EngagementStageEnum::ProposalSent;
                                $engagement->status = EngagementStatusEnum::Relaunched;
                                $engagement->sent_at = now();
                                $engagement->save();
                            }
                            Notification::make()
                                ->title('Clients marqués comme relancés manuellement')
                                ->success()
                                ->send();
                        }),
                    CopyEmailBulkAction::make()->emailUsing(fn ($record) => $record->contactEmail),
                    BulkAction::make('update_engagement')
                        ->label('Modifier le statut')
                        ->icon('heroicon-o-briefcase')
                        ->form([
                            Select::make('stage')
                                ->label('Progression')
                                ->nullable()
                                ->options(EngagementStageEnum::class)
                                ->default(EngagementStageEnum::Prospect),
                            Select::make('status')
                                ->label('Statut')
                                ->nullable()
                                ->options(EngagementStatusEnum::class)
                                ->default(EngagementStatusEnum::Idle),
                            TextInput::make('responsible')
                                ->label('Responsable')
                                ->nullable(),
                        ])
                        ->action(function (Collection $records, array $data) {
                            foreach ($records as $client) {
                                $engagement = $client->currentEngagement()->firstOrCreate([
                                    'edition_id' => AppHelper::getCurrentEditionId(),
                                ]);

                                $engagement->stage = $data['stage'];
                                $engagement->status = $data['status'];
                                $engagement->responsible = $data['responsible'];
                                $engagement->save();
                            }

                            Notification::make()
                                ->title('Engagements mis à jour')
                                ->body(count($records).' engagements ont été mis à jour.')
                                ->success()
                                ->send();
                        }),
                    BulkAction::make('bulkEdit')
                        ->label('Éditer en masse')
                        ->icon('heroicon-m-pencil-square')
                        ->schema([
                            Select::make('category_id')
                                ->label('Catégorie')
                                ->relationship('category', 'name')
                                ->searchable()
                                ->preload()
                                ->nullable(),
                            TextInput::make('locality')
                                ->label('Localité')
                                ->nullable(),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            $updatedCount = 0;
                            foreach ($records as $record) {
                                $changed = false;
                                foreach (collect($data)->keys() as $key) {
                                    if (! empty($data[$key])) {
                                        $record->$key = $data[$key];
                                        $changed = true;
                                    }
                                }
                                if ($changed) {
                                    $record->save();
                                    $updatedCount++;
                                }
                            }

                            Notification::make()
                                ->title('Clients mis à jour')
                                ->body("{$updatedCount} client(s) ont été mis à jour.")
                                ->success()
                                ->send();
                        }),
                    BulkAction::make('copy_previous_responsible')
                        ->label('Reprendre les responsables (édition précédente)')
                        ->icon('heroicon-o-arrow-path')
                        ->schema([
                            Forms\Components\Toggle::make('only_if_empty')
                                ->label('Remplacer uniquement si le responsable actuel est vide')
                                ->default(true),
                        ])
                        ->action(function (Collection $records, array $data) {
                            $currentEditionId = AppHelper::getCurrentEditionId();
                            $currentEdition = Edition::find($currentEditionId);
                            $previousEdition = Edition::where('year', '<', $currentEdition?->year)
                                ->orderBy('year', 'desc')
                                ->first();

                            if (! $previousEdition) {
                                Notification::make()
                                    ->title('Aucune édition précédente trouvée')
                                    ->warning()
                                    ->send();

                                return;
                            }

                            $updatedCount = 0;
                            foreach ($records as $client) {
                                $prevEngagement = $client->clientEngagements()
                                    ->where('edition_id', $previousEdition->id)
                                    ->first();

                                if (! $prevEngagement || (! $prevEngagement->responsible && ! $prevEngagement->responsible_contact_id)) {
                                    continue;
                                }

                                $currentEngagement = $client->currentEngagement()->firstOrCreate([
                                    'edition_id' => $currentEditionId,
                                ]);

                                if ($data['only_if_empty'] && $currentEngagement->responsible) {
                                    continue;
                                }

                                $currentEngagement->responsible = $prevEngagement->responsible;
                                $currentEngagement->responsible_contact_id = $prevEngagement->responsible_contact_id;
                                $currentEngagement->save();
                                $updatedCount++;
                            }

                            Notification::make()
                                ->title('Responsables copiés')
                                ->body("Le responsable a été repris de l'édition {$previousEdition->year} pour {$updatedCount} client(s).")
                                ->success()
                                ->send();
                        }),
                    BulkAction::make('export_logos')
                        ->label('Exporter les logos (.zip)')
                        ->icon('heroicon-o-arrow-down-on-square-stack')
                        ->action(function (Collection $records) {
                            $downloads = $records->map(function ($record) {
                                $media = $record->getMedia('logos')->first();
                                if ($media) {
                                    $media->name = str()->slug($record->name.'-logo');
                                    $media->file_name = str()->slug($record->name).'-logo.'.pathinfo($media->file_name, PATHINFO_EXTENSION);
                                    $media->save();

                                    return $media;
                                }

                                return null;
                            });
                            $downloads = $downloads->filter();

                            return MediaStream::create('logos.zip')->addMedia($downloads);
                        }),
                    BulkAction::make('merge_clients')
                        ->label('Fusionner les clients')
                        ->icon('heroicon-o-user-group')
                        ->requiresConfirmation()
                        ->form(function (Collection $records) {
                            if ($records->count() !== 2) {
                                Notification::make()
                                    ->title('Sélection invalide')
                                    ->body('Veuillez sélectionner exactement deux clients à fusionner.')
                                    ->danger()
                                    ->send();

                                return [];
                            }

                            [$clientA, $clientB] = $records->all();

                            return [
                                Radio::make('primary_client_id')
                                    ->label('Client principal')
                                    ->helperText('Sélectionnez le client qui sera conservé. L\'autre sera supprimé.')
                                    ->options([
                                        $clientA->id => $clientA->name,
                                        $clientB->id => $clientB->name,
                                    ])
                                    ->required(),
                                Fieldset::make('Données à conserver')
                                    ->columns(2)
                                    ->schema(function () use ($clientA, $clientB) {
                                        $fields = ['name', 'long_name', 'email', 'phone', 'website', 'address', 'address_extension', 'postal_code', 'locality', 'invoicing_name', 'invoicing_email', 'invoicing_address', 'invoicing_address_extension', 'invoicing_postal_code', 'invoicing_locality', 'ide', 'iban', 'iban_qr'];
                                        $radioFields = [];
                                        foreach ($fields as $field) {
                                            if ($clientA->$field !== $clientB->$field) {
                                                $radioFields[] = Radio::make($field)
                                                    ->label(str_replace('_', ' ', ucfirst($field)))
                                                    ->options([
                                                        'A' => $clientA->$field ?? 'Vide',
                                                        'B' => $clientB->$field ?? 'Vide',
                                                    ])
                                                    ->default('A');
                                            }
                                        }
                                        $radioFields[] = Textarea::make('note')
                                            ->label('Note')
                                            ->default(trim($clientA->note."\n---\n".$clientB->note))
                                            ->helperText('Les notes des deux clients seront fusionnées par défaut.');
                                        $radioFields[] = Textarea::make('invoicing_note')
                                            ->label('Note de facturation')
                                            ->default(trim($clientA->invoicing_note."\n---\n".$clientB->invoicing_note))
                                            ->helperText('Les notes de facturation des deux clients seront fusionnées par défaut.');

                                        return $radioFields;
                                    }),
                            ];
                        })
                        ->action(function (Collection $records, array $data) {
                            if ($records->count() !== 2) {
                                return;
                            }

                            [$clientA, $clientB] = $records->all();

                            $primaryClientId = $data['primary_client_id'];
                            $primaryClient = ($clientA->id == $primaryClientId) ? $clientA : $clientB;
                            $secondaryClient = ($clientA->id != $primaryClientId) ? $clientA : $clientB;

                            try {
                                app(ClientMergeService::class)->merge($primaryClient, $secondaryClient, $data, $clientA, $clientB);

                                Notification::make()
                                    ->title('Fusion réussie')
                                    ->body("Le client '{$secondaryClient->name}' a été fusionné dans '{$primaryClient->name}'.")
                                    ->success()
                                    ->send();

                            } catch (Exception $e) {
                                Notification::make()
                                    ->title('Erreur lors de la fusion')
                                    ->body($e->getMessage())
                                    ->danger()
                                    ->send();
                            }
                        })
                        ->modalWidth(Width::FourExtraLarge),

                    DeleteBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ])->dropdownWidth(Width::Large),
            ])
            ->headerActions([
                Action::make('client_provisions_matrix_report')
                    ->label('Rapport matrice')
                    ->color('gray')
                    ->icon('heroicon-o-table-cells')
                    ->schema(function () {
                        $editions = Edition::orderBy('year', 'desc')->pluck('year', 'id');
                        $currentEdition = Edition::find(AppHelper::getCurrentEditionId());
                        $clientCategories = ClientCategory::orderBy('name')->pluck('name', 'id');

                        return [
                            Select::make('edition_id')
                                ->searchable()
                                ->label('Édition')
                                ->options($editions)
                                ->default($currentEdition?->id)
                                ->required(),
                            Select::make('client_category_ids')
                                ->label('Catégories de client (Optionnel)')
                                ->options($clientCategories)
                                ->multiple()
                                ->searchable()
                                ->preload(),
                            Radio::make('export_format')
                                ->label('Format d\'exportation')
                                ->options([
                                    'pdf'   => 'Document PDF (Format paysage)',
                                    'excel' => 'Fichier Excel (.xlsx)',
                                ])
                                ->default('pdf')
                                ->required(),
                        ];
                    })
                    ->action(function (array $data) {
                        $edition = Edition::find($data['edition_id']);
                        $params = [
                            'edition' => $edition?->year ?? setting('edition_id'),
                        ];

                        if (! empty($data['client_category_ids'])) {
                            $params['client_category_ids'] = $data['client_category_ids'];
                        }

                        if (($data['export_format'] ?? 'pdf') === 'excel') {
                            $params['export'] = 1;
                        }

                        $url = route('reports.client-provisions-matrix', $params);

                        return redirect($url);
                    })
                    ->openUrlInNewTab()
                    ->modalSubmitActionLabel('Générer le rapport'),
                Action::make('provisions_comparison_report')
                    ->label('Rapport comparatif')
                    ->color('gray')
                    ->icon('heroicon-o-chart-bar-square')
                    ->schema(function () {
                        $editions = Edition::orderBy('year', 'desc')->pluck('year', 'id');
                        $currentEdition = Edition::find(AppHelper::getCurrentEditionId());
                        $previousEdition = Edition::where('year', '<', $currentEdition?->year)->orderBy('year', 'desc')->first();
                        $clientCategories = ClientCategory::orderBy('name')->pluck('name', 'id');

                        return [
                            Select::make('reference_edition_id')
                                ->searchable()
                                ->label('Édition de référence')
                                ->options($editions)
                                ->default($currentEdition?->id)
                                ->required(),
                            Select::make('comparison_edition_id')
                                ->searchable()
                                ->label('Édition de comparaison')
                                ->options($editions)
                                ->default($previousEdition?->id)
                                ->required(),
                            Select::make('client_category_ids')
                                ->label('Catégories de client')
                                ->options($clientCategories)
                                ->multiple()
                                ->searchable()
                                ->preload(),
                        ];
                    })
                    ->action(function (array $data) {
                        $params = [
                            'reference_edition_id'  => $data['reference_edition_id'],
                            'comparison_edition_id' => $data['comparison_edition_id'],
                        ];

                        if (! empty($data['client_category_ids'])) {
                            $params['client_category_ids'] = $data['client_category_ids'];
                        }

                        $url = route('reports.provisions-comparison', $params);

                        return redirect($url);
                    })
                    ->openUrlInNewTab()
                    ->modalSubmitActionLabel('Générer le rapport'),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            ProvisionElementsRelationManager::class,
            ContactsRelationManager::class,
            DocumentsRelationManager::class,
            InvoicesRelationManager::class,
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['category', 'currentEngagement', 'currentInvoices', 'media']);
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListClients::route('/'),
            'create' => CreateClient::route('/create'),
            'edit'   => EditClient::route('/{record}/edit'),
        ];
    }
}
