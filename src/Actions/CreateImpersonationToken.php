<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Actions;

use Filament\Facades\Filament;
use Spatie\Multitenancy\Contracts\IsTenant;
use VmeRetail\MultitenancyKit\Models\ImpersonationToken;
use VmeRetail\MultitenancyKit\Security\PanelSession;

final readonly class CreateImpersonationToken
{
    public function execute(IsTenant $tenant, int $tenantUserId, ?string $redirectUrl = null): ImpersonationToken
    {
        $guard = config('multitenancy-kit.tenant_auth_guard');

        if (config('multitenancy-kit.two_factor_enabled')) {
            $staff = auth('web')->user();
            abort_unless(
                $staff
                && Filament::getAuthGuard() === 'web'
                && $staff->canAccessPanel(Filament::getCurrentOrDefaultPanel())
                && PanelSession::verified($staff),
                403,
            );
        }

        return ImpersonationToken::create([
            ...isset($staff) ? ['central_user_id' => $staff->getAuthIdentifier()] : [],
            'tenant_id' => $tenant->id,
            'tenant_user_id' => $tenantUserId,
            'auth_guard' => $guard,
            'redirect_url' => $redirectUrl,
        ]);
    }
}
