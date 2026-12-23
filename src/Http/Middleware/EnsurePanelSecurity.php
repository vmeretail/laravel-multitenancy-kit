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
    public function handle(Request $request, Closure $next): mixed
    {
        if ($request->routeIs('*.auth.logout')) {
            return $next($request);
        }

        $guard = Filament::auth();
        $user = $guard->user();
        abort_unless($user, 403);

        $setup = $request->routeIs('*.auth.multi-factor-authentication.set-up-required');

        if (Filament::getAuthGuard() !== 'web') {
            $tenant = app(IsTenant::class)::current();
            abort_unless($tenant, 403);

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
            || ($reset && session('kit.reset.'.Filament::getAuthGuard()) !== $reset)
            || ($enrolled && ! PanelSession::verified($user))
        ) {
            $guard->logout();

            return redirect()->guest(Filament::getLoginUrl());
        }

        if (! $setup && ! $enrolled && ($reset || PanelSession::required())) {
            return redirect()->guest(Filament::getSetUpRequiredMultiFactorAuthenticationUrl());
        }

        return $next($request);
    }
}
