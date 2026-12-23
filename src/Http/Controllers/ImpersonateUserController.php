<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Spatie\Multitenancy\Contracts\IsTenant;
use VmeRetail\MultitenancyKit\Actions\ConsumeStaffHandoff;
use VmeRetail\MultitenancyKit\Models\ImpersonationToken;

final class ImpersonateUserController
{
    public function __invoke(string $token, ConsumeStaffHandoff $handoff): RedirectResponse
    {
        $impersonationToken = ImpersonationToken::where('token', $token)->firstOrFail();

        $currentTenant = app(IsTenant::class)::current();

        abort_unless(
            $currentTenant && $currentTenant->id === $impersonationToken->tenant_id,
            403,
            'Token does not belong to the current tenant.',
        );

        $guard = $impersonationToken->auth_guard;
        $tenantUserModel = config('multitenancy-kit.tenant_user_model');
        $user = $tenantUserModel::findOrFail($impersonationToken->tenant_user_id);

        if (config('multitenancy-kit.two_factor_enabled')) {
            $handoff->execute($impersonationToken, $user);
        } else {
            Auth::guard($guard)->login($user);
        }

        $redirectUrl = $impersonationToken->redirect_url ?? '/';

        return redirect($redirectUrl);
    }
}
