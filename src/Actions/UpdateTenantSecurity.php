<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Actions;

use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use VmeRetail\MultitenancyKit\Security\TenantSecurity;

final readonly class UpdateTenantSecurity
{
    public function execute(bool $requireTwoFactor): void
    {
        $user = TenantSecurity::manager() ?? throw new AuthorizationException;

        if (! $user instanceof HasAppAuthentication || blank($user->getAppAuthenticationSecret())) {
            throw ValidationException::withMessages([
                'require_two_factor' => 'Set up two-factor authentication on your own account first.',
            ]);
        }

        DB::connection(config('multitenancy-kit.tenant_database_connection_name'))
            ->table('tenant_security')
            ->upsert(['id' => 1, 'require_two_factor' => $requireTwoFactor], ['id'], ['require_two_factor']);

        Log::info('Tenant security updated', [
            'tenant_id' => config('multitenancy-kit.tenant_model')::current()->getKey(),
            'user_id' => $user->getAuthIdentifier(),
            'require_two_factor' => $requireTwoFactor,
        ]);
    }
}
