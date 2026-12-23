<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Security;

use Filament\Actions\Action;
use Filament\Auth\Pages\Login;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Panel;
use LogicException;
use VmeRetail\MultitenancyKit\Http\Middleware\EnsurePanelSecurity;

final class TwoFactorPlugin implements Plugin
{
    public function getId(): string
    {
        return 'multitenancy-kit-security';
    }

    public function register(Panel $panel): void
    {
        if (! config('multitenancy-kit.two_factor_enabled')) {
            return;
        }

        $login = $panel->getLoginRouteAction();
        if ($login === null || $login === Login::class) {
            $panel->login(PanelLogin::class);
        } elseif (! is_string($login) || ! is_a($login, PanelLogin::class, true)) {
            throw new LogicException('Custom login pages must extend '.PanelLogin::class.'.');
        }

        // Filament builds the setup route before a tenant is available.
        $panel->multiFactorAuthentication(PanelAuthenticator::make()->recoverable(), isRequired: true)
            ->multiFactorAuthenticationRequiredMiddlewareName(EnsurePanelSecurity::class)
            ->authMiddleware([EnsurePanelSecurity::class], isPersistent: true);

        if (! $panel->hasProfile()) {
            $panel->profile();
        }

        if ($panel->getAuthGuard() === config('multitenancy-kit.tenant_auth_guard')) {
            $panel->userMenuItems([
                'profile' => fn (Action $action): Action => $action->hidden(fn (): bool => (bool) Filament::auth()->user()?->central_user),
                TenantSecurity::settingsAction(),
            ]);
        }
    }

    public function boot(Panel $panel): void {}
}
