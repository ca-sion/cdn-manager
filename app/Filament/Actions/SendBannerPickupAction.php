<?php

declare(strict_types=1);

namespace App\Filament\Actions;

use Closure;
use App\Models\Client;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Model;
use Filament\Notifications\Notification;
use App\Notifications\ClientBannerPickupRequest;
use App\Notifications\ClientBannerPickupRelaunch;
use Illuminate\Notifications\Notification as LaravelNotification;

/**
 * Demande au client les informations de récupération de ses banderoles / beachflags
 * (uniquement s'il a une prestation banderole pour l'édition courante et qu'aucune info n'est encore saisie).
 */
class SendBannerPickupAction extends Action
{
    protected ?Closure $clientResolver = null;

    public static function getDefaultName(): ?string
    {
        return 'sendBannerPickup';
    }

    public static function sendTo(Client $client, ?LaravelNotification $notification = null): bool
    {
        if (! $client->needsBannerPickupInfo()) {
            return false;
        }

        $notif = $notification ?? new ClientBannerPickupRequest;
        $client->notify($notif);

        $trackingKey = $notif instanceof ClientBannerPickupRelaunch ? 'relaunched_at' : 'requested_at';
        $client->recordBannerPickupTracking($trackingKey);

        return true;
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

        $this->label('Demander infos banderoles')
            ->icon('heroicon-o-flag')
            ->requiresConfirmation()
            ->modalDescription('Un e-mail n\'est envoyé que si le client a une banderole sans information de récupération.')
            ->visible(fn (?Model $record): bool => $this->resolveClient($record)?->needsBannerPickupInfo() ?? false)
            ->action(function (?Model $record) {
                $client = $this->resolveClient($record);

                if ($client && self::sendTo($client)) {
                    Notification::make()->title('Demande pour banderoles envoyée')->success()->send();
                } else {
                    Notification::make()->title('Aucune information de banderole manquante')->warning()->send();
                }
            });
    }
}
