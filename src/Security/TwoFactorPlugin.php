<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Security;

use Filament\Actions\Action;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Panel;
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

        // Filament builds the setup route before a tenant is available.
        $panel->login(PanelLogin::class)
            ->multiFactorAuthentication(PanelAuthenticator::make()->recoverable(), isRequired: true)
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
