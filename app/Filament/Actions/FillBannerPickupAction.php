<?php

declare(strict_types=1);

namespace App\Filament\Actions;

use Closure;
use App\Models\Client;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Illuminate\Database\Eloquent\Model;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TimePicker;

/**
 * Permet de renseigner ou mettre à jour en une seule saisie les informations de récupération
 * sur toutes les banderoles de l'édition courante d'un client (utile après une réponse par e-mail
 * ou pour fixer la date/heure de tournée).
 */
class FillBannerPickupAction extends Action
{
    protected ?Closure $clientResolver = null;

    public static function getDefaultName(): ?string
    {
        return 'fillBannerPickup';
    }

    public function clientUsing(?Closure $callback): static
    {
        $this->clientResolver = $callback;

        return $this;
    }

    protected function resolveClient(?Model $record): ?Client
    {
        $client = ($record && $this->clientResolver) ? ($this->clientResolver)($record) : $record;

        return $client instanceof Client ? $client : null;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Infos récupération banderoles')
            ->icon('heroicon-o-clipboard-document-check')
            ->visible(fn (?Model $record): bool => $this->resolveClient($record)?->currentBannerProvisionElements()->isNotEmpty() ?? false)
            ->fillForm(function (?Model $record): array {
                $client = $this->resolveClient($record);
                $first = $client?->currentBannerProvisionElements()->first();

                return [
                    'contact_location'    => $first?->contact_location,
                    'contact_text'        => $first?->contact_text,
                    'pickup_availability' => $first?->pickup_availability,
                    'contact_date'        => $first?->contact_date,
                    'contact_time'        => $first?->contact_time,
                ];
            })
            ->schema([
                TextInput::make('contact_location')
                    ->label('Lieu de récupération sur place')
                    ->placeholder('Ex. : Avenue de la Gare 2 / Rez-de-chaussée'),
                TextInput::make('contact_text')
                    ->label('Personne de contact sur place (nom + tél.)')
                    ->placeholder('Ex. : Jean Dupont · 079 123 45 67'),
                Textarea::make('pickup_availability')
                    ->label('Disponibilités / horaires d\'ouverture du client')
                    ->rows(2)
                    ->placeholder('Ex. : Lun-Ven 08h00-12h00 / 13h30-17h00'),
                DatePicker::make('contact_date')
                    ->label('Date de passage prévue (tournée interne)')
                    ->native(false)
                    ->displayFormat('d.m.Y'),
                TimePicker::make('contact_time')
                    ->label('Heure de passage prévue (tournée interne)')
                    ->seconds(false),
            ])
            ->action(function (?Model $record, array $data) {
                $client = $this->resolveClient($record);

                if (! $client) {
                    return;
                }

                $updated = $client->applyBannerPickupInfo($data, fromClient: false);

                Notification::make()
                    ->title("{$updated} prestation(s) banderole mise(s) à jour")
                    ->success()
                    ->send();
            });
    }
}
