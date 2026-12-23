<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Spatie\Multitenancy\Contracts\IsTenant;

final readonly class EnsureDownloadSecurity implements AuthenticatesRequests
{
    public function __construct(private EnsurePanelSecurity $security) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $tenant = app(IsTenant::class)::current();
        abort_unless($tenant || $request->getHost() === config('multitenancy-kit.central_domain'), 403);

        // Match Filament's AuthenticateDownload before it looks up a user on the wrong connection.
        $signedGuard = $request->hasValidSignature(absolute: false) ? $request->query('authGuard') : null;
        $guard = $tenant ? config('multitenancy-kit.tenant_auth_guard') : 'web';
        abort_unless(($signedGuard ?? auth()->getDefaultDriver()) === $guard, 403);
        abort_unless(auth($guard)->check(), 401);

        $panelId = config($tenant ? 'multitenancy-kit.tenant_panel_id' : 'multitenancy-kit.landlord_panel_id');
        $panels = array_filter(
            Filament::getPanels(),
            static fn (Panel $panel): bool => $panel->getAuthGuard() === $guard
                && ($panelId === null || $panel->getId() === $panelId)
                && in_array(EnsurePanelSecurity::class, $panel->getAuthMiddleware(), true),
        );
        abort_unless(count($panels) === 1, 403);

        return $this->security->handle($request, $next, array_key_first($panels));
    }
}
