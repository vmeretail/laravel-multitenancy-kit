<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Security;

use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Spatie\Multitenancy\Contracts\IsTenant;

final class PanelSession
{
    public static function required(): bool
    {
        return Filament::getAuthGuard() === 'web' || TenantSecurity::requiresTwoFactor();
    }

    public static function verify(Authenticatable&HasAppAuthentication $user): void
    {
        abort_if(blank($user->getAppAuthenticationSecret()), 403);

        session()->put(self::key(), self::fingerprint($user));
    }

    public static function verified(Authenticatable&HasAppAuthentication $user): bool
    {
        return filled($user->getAppAuthenticationSecret())
            && session()->get(self::key()) === self::fingerprint($user);
    }

    private static function key(): string
    {
        return 'kit.mfa.'.Filament::getAuthGuard();
    }

    private static function fingerprint(Authenticatable&HasAppAuthentication $user): string
    {
        $scope = Filament::getAuthGuard() === 'web' ? 'landlord' : app(IsTenant::class)::current()?->getKey();

        return hash('sha256', $scope.':'.$user->getAuthIdentifier().':'.$user->getAppAuthenticationSecret());
    }
}
