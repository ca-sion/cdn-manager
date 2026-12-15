<?php

namespace App\Filament\Resources;

use App\Classes\Price;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Provision;
use App\Support\VatRates;
use Filament\Tables\Table;
use Filament\Actions\Action;
use Filament\Schemas\Schema;
use App\Enums\MediaStatusEnum;
use App\Models\ClientCategory;
use Illuminate\Support\Number;
use App\Models\ProvisionElement;
use App\Services\InvoiceService;
use App\Services\PricingService;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Illuminate\Support\HtmlString;
use App\Enums\BannerPickupStatusEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ReplicateAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Actions\DeleteBulkAction;
use Filament\Schemas\Components\Group;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Tables\Columns\ColumnGroup;
use App\Enums\ProvisionElementStatusEnum;
use App\Filament\Actions\ClientPdfAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TimePicker;
use Filament\Schemas\Components\Fieldset;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Filament\Forms\Components\Placeholder;
use App\Filament\Actions\InvoiceActionGroup;
use Filament\Forms\Components\MorphToSelect;
use Filament\Tables\Columns\Summarizers\Sum;
use App\Filament\Actions\ClientMailingAction;
use App\Filament\Actions\CopyEmailBulkAction;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use App\Filament\Actions\ExportMediaBulkAction;
use App\Filament\Actions\Support\ClientMailing;
use App\Filament\Actions\FillBannerPickupAction;
use App\Filament\Actions\SendBannerPickupAction;
use App\Filament\Actions\SendMediaMissingAction;
use Filament\Tables\Enums\RecordActionsPosition;
use App\Filament\Actions\ClientMailingBulkAction;
use Filament\Forms\Components\MorphToSelect\Type;
use App\Filament\Actions\SendBannerPickupBulkAction;
use App\Filament\Actions\SendMediaMissingBulkAction;
use App\Filament\Actions\SendVipInvitationBulkAction;
use App\Filament\Actions\SendBannerPickupRelaunchAction;
use App\Filament\Actions\SendMediaMissingRelaunchAction;
use App\Filament\Actions\BulkEditProvisionElementsAction;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use App\Filament\Actions\SendBannerPickupRelaunchBulkAction;
use App\Filament\Actions\SendMediaMissingRelaunchBulkAction;
use App\Filament\Resources\ProvisionElementResource\Pages\EditProvisionElement;
use App\Filament\Resources\ProvisionElementResource\Pages\ListProvisionElements;
use App\Filament\Resources\ProvisionElementResource\Pages\CreateProvisionElement;
use App\Filament\Resources\ClientResource\RelationManagers\ProvisionElementsRelationManager;

class ProvisionElementResource extends Resource
{
    protected static ?string $model = ProvisionElement::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-queue-list';

    protected static ?string $modelLabel = 'Élément de prestations';

    protected static ?string $pluralModelLabel = 'Éléments de prestations';

    protected static bool $hasTitleCaseModelLabel = false;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Group::make([
                    Select::make('edition_id')
                        ->searchable()
                        ->label('Édition')
                        ->relationship('edition', 'year')
                        ->default(session('edition_id'))
                        ->required(),
                    Select::make('provision_id')
                        ->label('Prestation')
                        ->relationship('provision', 'name')
                        ->searchable()
                        ->preload()
                        ->live()
                        ->required(),
                    MorphToSelect::make('recipient')
                        ->label('Bénéficiaire')
                        ->types([
                            Type::make(Contact::class)
                                ->titleAttribute('name'),
                            Type::make(Client::class)
                                ->titleAttribute('name'),
                        ])
                        ->required()
                        ->hiddenOn(ProvisionElementsRelationManager::class),
                    Select::make('status')
                        ->label('Statut')
                        ->default(ProvisionElementStatusEnum::Confirmed)
                        ->options(ProvisionElementStatusEnum::class),
                ])->columns(4),
                Section::make('Champs')
                    ->columns(2)
                    ->live()
                    ->schema([
                        DatePicker::make('due_date')
                            ->label('Echéance')
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_due_date : false),
                        TextInput::make('precision')
                            ->label('Précision')
                            ->maxLength(255)
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_precision : false),
                        TextInput::make('numeric_indicator')
                            ->label('Indicateur numérique')
                            ->numeric()
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_numeric_indicator : false),
                        TextInput::make('textual_indicator')
                            ->label('Indicateur textuel')
                            ->maxLength(255)
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_textual_indicator : false),
                        TextInput::make('goods_to_be_delivered')
                            ->label('Marchandise prévue')
                            ->maxLength(255)
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_goods_to_be_delivered : false),
                        Select::make('contact_id')
                            ->searchable()
                            ->label('Contact')
                            ->relationship('contact', 'name')
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_contact : false),
                        TextInput::make('contact_text')
                            ->label('Contact')
                            ->maxLength(255)
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_contact : false),
                        TextInput::make('contact_location')
                            ->label('Lieu du contact')
                            ->maxLength(255)
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_contact : false),
                        DatePicker::make('contact_date')
                            ->label('Date du contact')
                            ->native(false)
                            ->displayFormat('d.m.Y')
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_contact : false),
                        TimePicker::make('contact_time')
                            ->label('Heure du contact')
                            ->seconds(false)
                            // Heure saisie telle quelle : pas de conversion de fuseau (sinon 14:30 s'afficherait 15:30)
                            ->timezone(config('app.timezone'))
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_contact : false),
                        Textarea::make('meta.pickup_availability')
                            ->label('Disponibilités client (banderoles)')
                            ->rows(2)
                            ->columnSpanFull()
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_contact : false),
                        Select::make('media_status')
                            ->label('Statut du média')
                            ->options(MediaStatusEnum::class)
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_media : false),
                        SpatieMediaLibraryFileUpload::make('medias')
                            ->label('Médias')
                            ->collection('provision_elements')
                            ->multiple()
                            ->reorderable()
                            ->openable()
                            ->downloadable()
                            ->imagePreviewHeight('50')
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_media : false),
                        TextInput::make('responsible')
                            ->label('Responsable')
                            ->maxLength(255)
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_responsible : false),
                        Select::make('dicastry_id')
                            ->searchable()
                            ->label('Dicastère')
                            ->relationship('dicastry', 'name')
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_responsible : false),
                        Select::make('tracking_status')
                            ->label('Statut du média')
                            ->default('to_transmit')
                            ->options([
                                'to_transmit' => 'À transmettre',
                                'transmitted' => 'Transmis',
                                'suspended'   => 'suspendu',
                            ])
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_tracking : false),
                        DatePicker::make('tracking_date')
                            ->label('Suivi le')
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_tracking : false),
                        Select::make('accreditation_type')
                            ->label('Type d\'accréditation du média')
                            ->default('media')
                            ->options([
                                'media'              => 'Média',
                                'press'              => 'Presse',
                                'organisation_cdn'   => 'Organisation CDN',
                                'organisation_trail' => 'Organisation Trail',
                            ])
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_accreditation : false),
                        Fieldset::make('Produit')
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_product : false)
                            ->columns(5)
                            ->columnSpanFull()
                            ->schema([
                                Toggle::make('has_product')
                                    ->label('Produit')
                                    ->inline(false)
                                    ->live()
                                    ->default(true)
                                    ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_product : false),
                                TextInput::make('quantity')
                                    ->label('Quantité')
                                    ->numeric()
                                    ->default(1)
                                    ->live()
                                    ->visible(fn (Get $get) => $get('has_product')),
                                TextInput::make('cost')
                                    ->label('Prix')
                                    ->numeric()
                                    ->prefix('CHF')
                                    ->hintAction(
                                        Action::make('syncCostFromProduct')
                                            ->label('Sync.')
                                            ->icon('heroicon-m-arrow-path')
                                            ->action(function (Set $set, Get $get) {
                                                $set('cost', Provision::find($get('provision_id'))->product?->cost);
                                            })
                                    )
                                    ->live()
                                    ->visible(fn (Get $get) => $get('has_product')),
                                Select::make('tax_rate')
                                    ->label('TVA')
                                    ->options(VatRates::options())
                                    ->suffix('%')
                                    ->hintAction(
                                        Action::make('syncTaxRateFromProduct')
                                            ->label('Sync.')
                                            ->icon('heroicon-m-arrow-path')
                                            ->action(function (Set $set, Get $get) {
                                                $set('tax_rate', Provision::find($get('provision_id'))->product?->tax_rate);
                                            })
                                    )
                                    ->live()
                                    ->visible(fn (Get $get) => $get('has_product')),
                                Checkbox::make('include_vat')
                                    ->label('Inclure TVA')
                                    ->inline(false)
                                    ->hintAction(
                                        Action::make('syncIncludeVatFromProduct')
                                            ->label('')
                                            ->icon('heroicon-m-arrow-path')
                                            ->action(function (Set $set, Get $get) {
                                                $set('include_vat', Provision::find($get('provision_id'))->product?->include_vat ? true : false);
                                            })
                                    )
                                    ->live()
                                    ->visible(fn (Get $get) => $get('has_product')),
                                Placeholder::make('product_price')
                                    ->label('Prix à facturer')
                                    ->content(function (Get $get): string {
                                        $price = PricingService::calculateCostPrice($get('cost'), $get('tax_rate'), $get('include_vat'));
                                        $amount = PricingService::applyQuantity($price, $get('quantity'));

                                        return Number::currency($amount, in: 'CHF', locale: 'fr_CH');
                                    })
                                    ->visible(fn (Get $get) => $get('has_product')),
                                Placeholder::make('product_tax')
                                    ->label('TVA à facturer')
                                    ->content(function (Get $get): string {
                                        $tax = PricingService::calculateCostTax($get('cost'), $get('tax_rate'));
                                        $amount = PricingService::applyQuantity($tax, $get('quantity'));

                                        return Number::currency($amount, in: 'CHF', locale: 'fr_CH');
                                    })
                                    ->visible(fn (Get $get) => $get('has_product')),
                                Placeholder::make('product_net_price')
                                    ->label('Prix net')
                                    ->content(function (Get $get): string {
                                        $price = PricingService::calculateCostNetPrice($get('cost'), $get('tax_rate'), $get('include_vat'));
                                        $amount = PricingService::applyQuantity($price, $get('quantity'));

                                        return Number::currency($amount, in: 'CHF', locale: 'fr_CH');
                                    })
                                    ->visible(fn (Get $get) => $get('has_product')),
                            ]),
                        Select::make('vip_category')
                            ->label('Catégorie VIP')
                            ->options([
                                'individual'        => 'Individu',
                                'company'           => 'Entreprise',
                                'sponsor'           => 'Sponsor',
                                'partner'           => 'Partenaire',
                                'town_council'      => 'Conseil municipal',
                                'general_council'   => 'Conseil général',
                                'states_council'    => 'Conseil d\'État',
                                'national_council'  => 'Conseil national',
                                'council_of_states' => 'Conseil des États',
                                'committee'         => 'Comité (CDN)',
                                'committee_trail'   => 'Comité (Trail)',
                                'trail'             => 'Trail',
                                'swisslife'         => 'Swisslife',
                            ])
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_vip : false),
                        TextInput::make('vip_invitation_number')
                            ->label('Nombre d\'invitation VIP')
                            ->numeric()
                            ->default(1)
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_vip : false),
                        Select::make('vip_response_status')
                            ->label('Réponse VIP')
                            ->placeholder('Sans réponse')
                            ->default(null)
                            ->options([
                                true  => 'Inscrit',
                                false => 'Excusé',
                            ])
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_vip : false),
                        TagsInput::make('vip_guests')
                            ->label('Liste invités')
                            ->splitKeys([',', 'Tab'])
                            ->reorderable()
                            ->nestedRecursiveRules([
                                'min:3',
                                'max:255',
                            ])
                            ->visible(fn (Get $get) => $get('provision_id') ? Provision::find($get('provision_id'))->has_vip : false),
                    ]),
                TextInput::make('note')
                    ->maxLength(255)
                    ->default(null),
            ]);
    }

    /**
     * Badge « facturation » d'une prestation (à facturer / facturée / modifiée après facturation).
     */
    public static function invoiceStateColumn(): TextColumn
    {
        return TextColumn::make('invoice_state')
            ->label('Facturation')
            ->badge()
            ->toggleable()
            ->state(function (Model $record): ?string {
                [$state, $invoice] = InvoiceService::provisionElementInvoiceState($record);

                return match ($state) {
                    'to_invoice' => 'À facturer',
                    'invoiced'   => 'Facturée '.($invoice?->number),
                    'modified'   => 'Modifiée après facturation ('.($invoice?->number).')',
                    default      => null,
                };
            })
            ->color(fn (?string $state): string => match (true) {
                $state === 'À facturer'                      => 'warning',
                str_starts_with((string) $state, 'Modifiée') => 'danger',
                default                                      => 'success',
            });
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('edition.year')
                    ->label('Édition')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('recipient.category.name')
                    ->label('Catégorie')
                    ->html()
                    ->formatStateUsing(fn (Model $record): HtmlString => new HtmlString('<span class="text-white text-xs font-medium me-2 px-2.5 py-0.5 rounded" style="background-color:'.$record->recipient?->category?->color.';">'.$record->recipient?->category?->name.'</span>'))
                    ->verticallyAlignStart()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('provision.name')
                    ->label('Prestation')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('recipient.name')
                    ->label('Bénéficiaire')
                    ->searchable(),
                TextColumn::make('recipient.address')
                    ->label('Adresse')
                    ->formatStateUsing(fn (Model $record): HtmlString => new HtmlString("{$record->recipient?->address}<br>".($record->recipient?->address_extension ? "{$record->recipient?->address_extension}<br>" : null)."{$record->recipient?->postal_code} {$record->recipient?->locality}"))
                    ->verticallyAlignStart()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('recipientContactEmail')
                    ->label('Email de contact')
                    ->copyable()
                    ->toggleable(),
                TextColumn::make('recipientVipContactEmail')
                    ->label('Email VIP')
                    ->copyable()
                    ->toggleable(),
                TextColumn::make('status_view')
                    ->label('Statut')
                    ->badge()
                    ->sortable(['status'])
                    ->state(fn (Model $record) => $record->status),
                SelectColumn::make('status')
                    ->label('')
                    ->options(ProvisionElementStatusEnum::class),
                static::invoiceStateColumn(),

                TextColumn::make('precision')
                    ->label('Précision')
                    ->sortable()
                    ->searchable(),
                TextColumn::make('numeric_indicator')
                    ->label('Indicateur num.')
                    ->numeric()
                    ->summarize(Sum::make())
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('textual_indicator')
                    ->label('Indicateur')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('goods_to_be_delivered')
                    ->label('Marchandise')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('contact.name')
                    ->label('Contact')
                    ->toggleable(),
                TextColumn::make('contact.phone')
                    ->label('Contact - Tél')
                    ->toggleable(),
                TextColumn::make('contact_text')
                    ->label('Contact')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('contact_location')
                    ->label('Lieu')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('contact_date')
                    ->label('Date')
                    ->date()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('contact_time')
                    ->label('Heure')
                    ->time('H:i')
                    ->timezone(config('app.timezone'))
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('pickup_availability')
                    ->label('Disponibilités')
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('banner_pickup_status')
                    ->label('Récupération banderoles')
                    ->state(fn (ProvisionElement $record): ?BannerPickupStatusEnum => $record->isBannerProvision() && $record->recipient instanceof Client ? $record->recipient->bannerPickupStatus() : null)
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true),
                SpatieMediaLibraryImageColumn::make('medias')
                    ->label('Média')
                    ->collection('provision_elements')
                    ->toggleable(),
                TextColumn::make('media_status')
                    ->label('Statut (média)')
                    ->badge()
                    ->sortable()
                    ->toggleable(),

                /*
                TextColumn::make('media_status_view')
                    ->label('Statut (média)')
                    ->badge()
                    ->sortable(['media_status'])
                    ->state(fn (Model $record) => $record->media_status),
                SelectColumn::make('media_status')
                    ->label('')
                    ->options(MediaStatusEnum::class),
                */
                TextColumn::make('responsible')
                    ->label('Responsable')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('dicastry.name')
                    ->label('Dicastère')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('tracking_status')
                    ->label('Statut (suivi)')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('accreditation_type')
                    ->label('Type (accréditation)')
                    ->sortable()
                    ->toggleable(),
                ColumnGroup::make('VIP', [
                    TextColumn::make('vip_category')
                        ->label('Catégorie (VIP)')
                        ->sortable()
                        ->toggleable(),
                    TextColumn::make('vip_invitation_number')
                        ->label('Nombre d\'invitation')
                        ->summarize(Sum::make())
                        ->sortable()
                        ->toggleable(),
                    TextColumn::make('vip_response_status')
                        ->label('Réponse (VIP)')
                        ->sortable()
                        ->toggleable(),
                    TextColumn::make('vip_guests')
                        ->label('Invités')
                        ->badge()
                        ->separator(',')
                        ->formatStateUsing(function ($state) {
                            if (is_array($state)) {
                                return $state['name'] ?? $state['label'] ?? (count($state) ? implode(', ', array_map(fn ($item) => is_array($item) ? ($item['name'] ?? $item['label'] ?? json_encode($item)) : $item, $state)) : null);
                            }

                            return $state;
                        })
                        ->toggleable(),
                ]),
                TextColumn::make('note')
                    ->label('Note')
                    ->verticallyAlignStart()
                    ->searchable()
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('cost')
                    ->label('Montant')
                    ->formatStateUsing(fn (float $state) => $state > 0 ? Price::of($state)->amount('c') : null)
                    ->summarize(Sum::make()->label('Total')->formatStateUsing(fn (float $state) => Price::of($state)->amount('c')))
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('net_amount')
                    ->state(function (Model $record): ?float {
                        return $record->price->net_amount;
                    })
                    ->label('Prix net')
                    ->formatStateUsing(fn (float $state) => $state > 0 ? Price::of($state)->amount('c') : null)
                    ->toggleable(),
                TextColumn::make('amount')
                    ->state(function (Model $record): ?float {
                        return $record->price->amount;
                    })
                    ->label('Prix')
                    ->formatStateUsing(fn (float $state) => $state > 0 ? Price::of($state)->amount('c') : null)
                    ->toggleable(),

                TextColumn::make('deleted_at')
                    ->label('Supprimé')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label('Créé')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label('Mis à jour')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Statut')
                    ->multiple()
                    ->options(ProvisionElementStatusEnum::class),
                SelectFilter::make('provision')
                    ->label('Prestation')
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->relationship('provision', 'name'),
                SelectFilter::make('media_status')
                    ->label('Statut (média)')
                    ->multiple()
                    ->options(MediaStatusEnum::class),
                SelectFilter::make('client')
                    ->label('Client')
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->relationship('client', 'name'),
                SelectFilter::make('client_category')
                    ->label('Catégorie de client')
                    ->multiple()
                    ->searchable()
                    ->options(fn () => ClientCategory::orderBy('name')->pluck('name', 'id')->all())
                    ->query(function (Builder $query, array $data): Builder {
                        $values = $data['values'] ?? [];
                        if (empty($values)) {
                            return $query;
                        }

                        return $query->whereHas('client', fn (Builder $q) => $q->whereIn('category_id', $values));
                    }),
                SelectFilter::make('edition')
                    ->label('Édition')
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->relationship('edition', 'year'),
                SelectFilter::make('banner_pickup_status')
                    ->label('Récupération banderoles')
                    ->options(BannerPickupStatusEnum::class)
                    ->query(function (Builder $query, array $data): Builder {
                        $statusValue = $data['value'] ?? null;
                        $bannerIds = ProvisionElement::bannerProvisionIds();

                        if (blank($statusValue) || $bannerIds === []) {
                            return $query;
                        }

                        $query->whereIn('provision_id', $bannerIds);

                        $matchingClientIds = Client::query()
                            ->whereHas('currentProvisionElements', fn (Builder $q) => $q->whereIn('provision_id', $bannerIds))
                            ->with('currentProvisionElements')
                            ->get()
                            ->filter(fn (Client $client): bool => $client->bannerPickupStatus()?->value === $statusValue)
                            ->pluck('id')
                            ->all();

                        return $query->where('recipient_type', Client::class)
                            ->whereIn('recipient_id', $matchingClientIds);
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    ReplicateAction::make(),
                    DeleteAction::make(),
                    Action::make('frontEditLink')
                        ->label('Lien d\'édition client')
                        ->icon('heroicon-o-pencil-square')
                        ->url(fn (Model $record) => $record->client?->frontEditLink)
                        ->openUrlInNewTab(),
                    ClientPdfAction::make()->clientUsing(fn (Model $record) => $record->recipient),
                    SendMediaMissingAction::make()->clientUsing(fn (Model $record) => $record->recipient),
                    SendMediaMissingRelaunchAction::make()->clientUsing(fn (Model $record) => $record->recipient),
                    SendBannerPickupAction::make()->clientUsing(fn (Model $record) => $record->recipient),
                    SendBannerPickupRelaunchAction::make()->clientUsing(fn (Model $record) => $record->recipient),
                    FillBannerPickupAction::make()->clientUsing(fn (Model $record) => $record->recipient),
                ]),
                ActionGroup::make(
                    collect(ClientMailing::DEFINITIONS)->keys()
                        ->map(fn (string $key) => ClientMailingAction::for($key)->clientUsing(fn (Model $record) => $record->recipient))
                        ->all()
                )
                    ->label('Envois')
                    ->icon('heroicon-o-paper-airplane'),
                InvoiceActionGroup::make(
                    invoice: fn (Model $record) => $record->recipient instanceof Client ? $record->recipient->latestInvoice() : null,
                    clientId: fn (?Model $record) => $record?->recipient instanceof Client ? $record->recipient->id : null,
                ),
            ], position: RecordActionsPosition::BeforeColumns)
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    CopyEmailBulkAction::make()->emailUsing(fn ($record) => $record->recipientContactEmail),
                    SendVipInvitationBulkAction::make(),
                    ExportMediaBulkAction::make(),
                    SendMediaMissingBulkAction::make()->clientUsing(fn (Model $record) => $record->recipient),
                    SendMediaMissingRelaunchBulkAction::make()->clientUsing(fn (Model $record) => $record->recipient),
                    SendBannerPickupBulkAction::make()->clientUsing(fn (Model $record) => $record->recipient),
                    SendBannerPickupRelaunchBulkAction::make()->clientUsing(fn (Model $record) => $record->recipient),
                    ...collect(ClientMailing::DEFINITIONS)->keys()
                        ->map(fn (string $key) => ClientMailingBulkAction::for($key)->clientUsing(fn (Model $record) => $record->recipient))
                        ->all(),
                    BulkEditProvisionElementsAction::make(),
                ]),
            ])
            ->modifyQueryUsing(fn (Builder $query) => $query->currentEdition());
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListProvisionElements::route('/'),
            'create' => CreateProvisionElement::route('/create'),
            'edit'   => EditProvisionElement::route('/{record}/edit'),
        ];
    }
}
