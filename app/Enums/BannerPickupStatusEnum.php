<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum BannerPickupStatusEnum: string implements HasColor, HasLabel
{
    case NotRequested = 'not_requested';
    case Requested = 'requested';
    case Relaunched = 'relaunched';
    case Completed = 'completed';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::NotRequested => 'À demander',
            self::Requested    => 'En attente',
            self::Relaunched   => 'Relancé',
            self::Completed    => 'Renseigné',
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::NotRequested => 'gray',
            self::Requested    => 'info',
            self::Relaunched   => 'warning',
            self::Completed    => 'success',
        };
    }
}
