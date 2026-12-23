<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Actions;

use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use VmeRetail\MultitenancyKit\Models\ImpersonationToken;

final readonly class ConsumeStaffHandoff
{
    public function execute(ImpersonationToken $token, Authenticatable $user): void
    {
        abort_unless($token->auth_guard === config('multitenancy-kit.tenant_auth_guard'), 403);

        $staff = null;
        if (config('multitenancy-kit.two_factor_enabled')) {
            $staff = config('multitenancy-kit.central_user_model')::find($token->central_user_id);
            abort_unless(
                $staff
                && $staff->canAccessPanel(Filament::getPanel(config('multitenancy-kit.landlord_panel_id')))
                && filled($staff->getAppAuthenticationSecret())
                && $user->central_user
                && $user->email === $staff->email,
                403,
            );
        }

        $consumed = ImpersonationToken::query()
            ->whereKey($token->getKey())
            ->where('created_at', '>', now()->subMinute())
            ->delete();

        abort_unless($consumed === 1, 403);

        Auth::guard($token->auth_guard)->login($user);

        if ($staff === null) {
            return;
        }

        session()->put('kit.staff', [
            'tenant' => $token->tenant_id,
            'user' => $user->getAuthIdentifier(),
            'staff' => $staff->getAuthIdentifier(),
            'factor' => hash('sha256', $staff->getAppAuthenticationSecret()),
        ]);
    }
}
