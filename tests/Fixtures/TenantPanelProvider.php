<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Tests\Fixtures;

use Filament\Panel;
use Filament\PanelProvider;
use Illuminate\Support\Facades\Route;
use VmeRetail\MultitenancyKit\Security\TwoFactorPlugin;

final class TenantPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel->id('tenant')
            ->path('tenant')
            ->authGuard('tenant')
            ->middleware(['web'])
            ->authenticatedRoutes(function (): void {
                Route::get('/protected', fn (): string => 'protected');
            })
            ->plugin(new TwoFactorPlugin);
    }
}
