<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Spatie\Multitenancy\Contracts\IsTenant;
use VmeRetail\MultitenancyKit\Security\PanelSession;

final class EnsurePanelSecurity
{
    public function handle(Request $request, Closure $next, ?string $panelId = null): mixed
    {
        if (! config('multitenancy-kit.two_factor_enabled') || $request->routeIs('*.auth.logout')) {
            return $next($request);
        }

        $panel = $panelId === null ? Filament::getCurrentOrDefaultPanel() : Filament::getPanel($panelId);
        $guard = $panel->auth();
        $guardName = $panel->getAuthGuard();
        $user = $guard->user();
        abort_unless($user && $user->canAccessPanel($panel), 403);

        $setup = $request->routeIs('*.auth.multi-factor-authentication.set-up-required');

        if ($guardName !== 'web') {
            $tenant = app(IsTenant::class)::current();
            abort_unless(
                $tenant?->getKey() !== null
                && session('kit.tenant') === [$tenant->getKey(), $user->getAuthIdentifier()],
                403,
            );

            $handoff = session('kit.staff');
            if ($user->central_user || $handoff) {
                abort_if($setup || $request->routeIs('*.auth.profile'), 403);
                abort_unless(
                    $user->central_user
                    && $handoff
                    && $handoff['tenant'] === $tenant->getKey()
                    && $handoff['user'] === $user->getAuthIdentifier(),
                    403,
                );

                $staff = config('multitenancy-kit.central_user_model')::find($handoff['staff']);
                abort_unless(
                    $staff
                    && $staff->email === $user->email
                    && $staff->canAccessPanel(Filament::getPanel(config('multitenancy-kit.landlord_panel_id')))
                    && $handoff['factor'] === hash('sha256', (string) $staff->getAppAuthenticationSecret()),
                    403,
                );

                return $next($request);
            }
        }

        $reset = $user->two_factor_reset_id;
        $enrolled = filled($user->getAppAuthenticationSecret());
        if (
            $guard->viaRemember()
            || ($reset && session('kit.reset.'.$guardName) !== $reset)
            || ($enrolled && ! PanelSession::verified($user, $guardName))
        ) {
            $guard->logout();

            return redirect()->guest($panel->getLoginUrl());
        }

        if (! $setup && ! $enrolled && ($reset || PanelSession::required($guardName))) {
            return redirect()->guest($panel->getSetUpRequiredMultiFactorAuthenticationUrl());
        }

        return $next($request);
    }
}
