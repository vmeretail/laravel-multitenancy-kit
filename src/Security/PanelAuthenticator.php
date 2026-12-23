<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Security;

use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Facades\Filament;
use SensitiveParameter;

final class PanelAuthenticator extends AppAuthentication
{
    public function getBrandName(): string
    {
        return config('app.name').' ('.request()->getHost().')';
    }

    public function getActions(): array
    {
        if (Filament::auth()->user()->central_user ?? false) {
            return [];
        }

        return array_filter(parent::getActions(), fn ($action): bool => $action->getName() !== 'disableAppAuthentication' || ! PanelSession::required());
    }

    public function saveSecret(HasAppAuthentication $user, #[SensitiveParameter] ?string $secret): void
    {
        abort_if(($user->central_user ?? false) || ($secret === null && PanelSession::required()), 403);

        $user->two_factor_reset_id = null;
        parent::saveSecret($user, $secret);

        if ($secret !== null) {
            PanelSession::verify($user);
        }
    }
}
