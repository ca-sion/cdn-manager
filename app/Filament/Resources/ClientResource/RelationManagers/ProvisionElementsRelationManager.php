<?php

namespace App\Filament\Resources\ClientResource\RelationManagers;

use App\Models\Client;
use App\Models\Edition;
use App\Helpers\AppHelper;
use Filament\Tables\Table;
use Filament\Actions\Action;
use Filament\Schemas\Schema;
use Filament\Actions\EditAction;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ReplicateAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Filament\Notifications\Notification;
use App\Enums\ProvisionElementStatusEnum;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Actions\ForceDeleteBulkAction;
use App\Filament\Actions\InvoiceActionGroup;
use App\Filament\Actions\ClientMailingAction;
use App\Filament\Actions\CopyEmailBulkAction;
use App\Filament\Actions\ExportMediaBulkAction;
use App\Filament\Actions\Support\ClientMailing;
use App\Filament\Actions\FillBannerPickupAction;
use App\Filament\Actions\SendBannerPickupAction;
use App\Filament\Actions\SendMediaMissingAction;
use Filament\Tables\Enums\RecordActionsPosition;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use App\Filament\Actions\SendBannerPickupBulkAction;
use App\Filament\Actions\SendMediaMissingBulkAction;
use App\Filament\Resources\ProvisionElementResource;
use App\Filament\Actions\GenerateClientInvoiceAction;
use App\Filament\Actions\SendVipInvitationBulkAction;
use App\Filament\Actions\SendBannerPickupRelaunchAction;
use App\Filament\Actions\SendMediaMissingRelaunchAction;
use Filament\Resources\RelationManagers\RelationManager;
use App\Filament\Actions\BulkEditProvisionElementsAction;
use App\Filament\Actions\SendBannerPickupRelaunchBulkAction;
use App\Filament\Actions\SendMediaMissingRelaunchBulkAction;

class ProvisionElementsRelationManager extends RelationManager
{
    protected static string $relationship = 'provisionElements';

    protected static ?string $title = 'Prestations';

    public function form(Schema $schema): Schema
    {
        return ProvisionElementResource::form($schema);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->reorderable('order_column')
            ->defaultSort('order_column')
            ->columns([
                TextColumn::make('provision.name')
                    ->label('Prestation')
                    ->searchable(),
                TextColumn::make('status_view')
                    ->label('Statut')
                    ->badge()
                    ->sortable(['status'])
                    ->state(fn (Model $record) => $record->status),
                SelectColumn::make('status')
                    ->label('')
                    ->options(ProvisionElementStatusEnum::class),
                ProvisionElementResource::invoiceStateColumn(),
                TextColumn::make('precision')
                    ->label('Précision'),
                TextColumn::make('price')
                    ->label('Montant')
                    ->state(fn (Model $record) => $record->has_product ? $record->price->amount('c') : null)
                    ->description(fn (Model $record) => $record->has_product && $record->price->netAmount('c') != $record->price->amount('c') ? $record->price->netAmount('c') : null),
                TextColumn::make('vip_category')
                    ->label('Catégorie (VIP)')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('vip_invitation_number')
                    ->label('Nombre d\'invitation')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('note')
                    ->label('Note')
                    ->verticallyAlignStart()
                    ->searchable()
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                TrashedFilter::make(),
                SelectFilter::make('status')
                    ->label('Statut')
                    ->multiple()
                    ->searchable()
                    ->options(ProvisionElementStatusEnum::class),
                SelectFilter::make('provision')
                    ->label('Prestation')
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->relationship('provision', 'name'),
            ])
            ->headerActions([
                CreateAction::make()->icon('heroicon-o-plus'),
                GenerateClientInvoiceAction::make()
                    ->clientIdUsing(fn () => $this->ownerRecord->id),
                ActionGroup::make(
                    collect(ClientMailing::DEFINITIONS)->keys()
                        ->map(fn (string $key) => ClientMailingAction::for($key)->clientUsing(fn () => $this->ownerRecord))
                        ->all()
                )
                    ->label('Envois')
                    ->icon('heroicon-o-paper-airplane')
                    ->button()
                    ->color('gray'),
                Action::make('copy_previous')
                    ->label("Reprendre de l'édition précédente")
                    ->icon('heroicon-o-clipboard-document-list')
                    ->requiresConfirmation()
                    ->modalHeading('Reprendre les prestations')
                    ->modalDescription("Êtes-vous sûr de vouloir copier les prestations de l'édition précédente ? Les prestations existantes pour l'édition actuelle ne seront pas affectées.")
                    ->action(function (RelationManager $livewire) {
                        $client = $livewire->getOwnerRecord();
                        $currentEdition = Edition::find(AppHelper::getCurrentEditionId());

                        if (! $currentEdition) {
                            Notification::make()->title('Aucune édition actuelle définie')->warning()->send();

                            return;
                        }

                        $previousEdition = Edition::where('year', '<', $currentEdition->year)
                            ->orderBy('year', 'desc')
                            ->first();

                        if (! $previousEdition) {
                            Notification::make()->title('Aucune édition précédente trouvée')->warning()->send();

                            return;
                        }

                        $provisionsToCopy = $client->provisionElements()
                            ->where('edition_id', $previousEdition->id)
                            ->get();

                        if ($provisionsToCopy->isEmpty()) {
                            Notification::make()->title("Aucune prestation à copier depuis l'édition {$previousEdition->year}")->info()->send();

                            return;
                        }

                        foreach ($provisionsToCopy as $provision) {
                            $newProvision = $provision->replicate([
                                'edition_id', 'client_id',
                            ]);
                            $newProvision->fill([
                                'edition_id' => $currentEdition->id,
                                'status'     => ProvisionElementStatusEnum::Confirmed,
                            ]);
                            $client->provisionElements()->save($newProvision);
                        }

                        Notification::make()->title('Prestations copiées')->body("{$provisionsToCopy->count()} prestations ont été copiées depuis l'édition {$previousEdition->year}.")->success()->send();
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    ReplicateAction::make(),
                    Action::make('frontEditLink')
                        ->label('Lien d\'édition client')
                        ->icon('heroicon-o-pencil-square')
                        ->visible(fn () => $this->ownerRecord instanceof Client)
                        ->url(fn () => $this->ownerRecord instanceof Client ? $this->ownerRecord->frontEditLink : null)
                        ->openUrlInNewTab(),
                    SendMediaMissingAction::make()
                        ->visible(fn () => $this->ownerRecord instanceof Client)
                        ->clientUsing(fn () => $this->ownerRecord instanceof Client ? $this->ownerRecord : null),
                    SendMediaMissingRelaunchAction::make()
                        ->visible(fn () => $this->ownerRecord instanceof Client)
                        ->clientUsing(fn () => $this->ownerRecord instanceof Client ? $this->ownerRecord : null),
                    SendBannerPickupAction::make()
                        ->visible(fn () => $this->ownerRecord instanceof Client)
                        ->clientUsing(fn () => $this->ownerRecord instanceof Client ? $this->ownerRecord : null),
                    SendBannerPickupRelaunchAction::make()
                        ->visible(fn () => $this->ownerRecord instanceof Client)
                        ->clientUsing(fn () => $this->ownerRecord instanceof Client ? $this->ownerRecord : null),
                    FillBannerPickupAction::make()
                        ->visible(fn () => $this->ownerRecord instanceof Client)
                        ->clientUsing(fn () => $this->ownerRecord instanceof Client ? $this->ownerRecord : null),
                    DeleteAction::make(),
                    ForceDeleteAction::make(),
                    RestoreAction::make(),
                ]),
                InvoiceActionGroup::make(
                    invoice: fn (Model $record) => $this->ownerRecord instanceof Client ? $this->ownerRecord->latestInvoice() : null,
                    clientId: fn () => $this->ownerRecord instanceof Client ? $this->ownerRecord->id : null,
                ),
            ], position: RecordActionsPosition::BeforeColumns)
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    CopyEmailBulkAction::make()->emailUsing(fn ($record) => $record->recipientContactEmail),
                    SendVipInvitationBulkAction::make(),
                    ExportMediaBulkAction::make(),
                    SendMediaMissingBulkAction::make()
                        ->visible(fn () => $this->ownerRecord instanceof Client)
                        ->clientUsing(fn () => $this->ownerRecord instanceof Client ? $this->ownerRecord : null),
                    SendMediaMissingRelaunchBulkAction::make()
                        ->visible(fn () => $this->ownerRecord instanceof Client)
                        ->clientUsing(fn () => $this->ownerRecord instanceof Client ? $this->ownerRecord : null),
                    SendBannerPickupBulkAction::make()
                        ->visible(fn () => $this->ownerRecord instanceof Client)
                        ->clientUsing(fn () => $this->ownerRecord instanceof Client ? $this->ownerRecord : null),
                    SendBannerPickupRelaunchBulkAction::make()
                        ->visible(fn () => $this->ownerRecord instanceof Client)
                        ->clientUsing(fn () => $this->ownerRecord instanceof Client ? $this->ownerRecord : null),
                    BulkEditProvisionElementsAction::make(),
                ]),
            ])
            ->modifyQueryUsing(fn (Builder $query) => $query->currentEdition()->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]));
    }
}
