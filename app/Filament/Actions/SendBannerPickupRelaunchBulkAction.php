<?php

declare(strict_types=1);

namespace App\Filament\Actions;

class SendBannerPickupRelaunchBulkAction extends SendBannerPickupBulkAction
{
    protected bool $isRelaunch = true;

    public static function getDefaultName(): ?string
    {
        return 'sendBannerPickupRelaunch';
    }

    protected function configureModalTexts(): void
    {
        $this->label('Relancer pour les banderoles')
            ->icon('heroicon-o-arrow-path')
            ->color('warning')
            ->modalHeading('Relancer pour la récupération des banderoles')
            ->modalDescription('Vérifiez la liste : seuls les destinataires cochés recevront le rappel. Les clients déjà renseignés ou déjà relancés sont décochés par défaut.')
            ->modalSubmitActionLabel('Envoyer le rappel aux destinataires cochés');
    }
}
