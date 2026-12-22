<?php

namespace Dkvadratu\DashboardCore\Notifications;

use Filament\Auth\MultiFactor\Email\Notifications\VerifyEmailAuthentication as FilamentVerifyEmailAuthentication;

class VerifyEmailAuthentication extends FilamentVerifyEmailAuthentication
{
    /** @return array<string, string> */
    public function viaConnections(): array
    {
        return ['mail' => 'sync'];
    }
}
