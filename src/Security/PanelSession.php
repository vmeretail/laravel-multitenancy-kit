<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Security;

use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Spatie\Multitenancy\Contracts\IsTenant;

final class PanelSession
{
    public static function required(?string $guard = null): bool
    {
        return ($guard ?? Filament::getAuthGuard()) === 'web' || TenantSecurity::requiresTwoFactor();
    }

    public static function verify(Authenticatable&HasAppAuthentication $user): void
    {
        abort_if(blank($user->getAppAuthenticationSecret()), 403);

        $guard = Filament::getAuthGuard();
        session()->put('kit.mfa.'.$guard, self::fingerprint($user, $guard));
    }

    public static function verified(Authenticatable&HasAppAuthentication $user, ?string $guard = null): bool
    {
        $guard ??= Filament::getAuthGuard();

        return filled($user->getAppAuthenticationSecret())
            && session()->get('kit.mfa.'.$guard) === self::fingerprint($user, $guard);
    }

    private static function fingerprint(Authenticatable&HasAppAuthentication $user, string $guard): string
    {
        $scope = $guard === 'web' ? 'landlord' : app(IsTenant::class)::current()?->getKey();

        return hash('sha256', $scope.':'.$user->getAuthIdentifier().':'.$user->getAppAuthenticationSecret());
    }
}
