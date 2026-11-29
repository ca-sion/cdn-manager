<?php

declare(strict_types=1);

namespace App\Notifications;

class ClientBannerPickupRelaunch extends ClientBannerPickupRequest
{
    public function __construct()
    {
        parent::__construct(isRelaunch: true);
    }
}
