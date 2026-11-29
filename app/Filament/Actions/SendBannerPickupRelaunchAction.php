<?php

declare(strict_types=1);

namespace App\Filament\Actions;

use Illuminate\Database\Eloquent\Model;
use Filament\Notifications\Notification;
use App\Notifications\ClientBannerPickupRelaunch;

class SendBannerPickupRelaunchAction extends SendBannerPickupAction
{
    public static function getDefaultName(): ?string
    {
        return 'sendBannerPickupRelaunch';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Relancer pour les banderoles')
            ->icon('heroicon-o-arrow-path')
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription('Un e-mail de rappel n\'est envoyé que si le client a une banderole sans information de récupération.')
            ->action(function (?Model $record) {
                $client = $this->resolveClient($record);

                if ($client && self::sendTo($client, new ClientBannerPickupRelaunch)) {
                    Notification::make()->title('Rappel pour banderoles envoyé')->success()->send();
                } else {
                    Notification::make()->title('Aucune information de banderole manquante')->warning()->send();
                }
            });
    }
}
