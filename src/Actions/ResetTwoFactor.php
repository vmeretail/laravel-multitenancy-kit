<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Spatie\Multitenancy\Contracts\IsTenant;
use VmeRetail\MultitenancyKit\Models\ImpersonationToken;

final readonly class ResetTwoFactor
{
    public function execute(Model $user, string $reference): void
    {
        $tenant = app(IsTenant::class)::current();
        $user->getConnection()->transaction(function () use ($user, $tenant): void {
            $user->forceFill([
                'app_authentication_secret' => null,
                'app_authentication_recovery_codes' => null,
                'two_factor_reset_id' => (string) Str::uuid(),
                'remember_token' => null,
            ])->saveQuietly();

            if (! $tenant) {
                ImpersonationToken::where('central_user_id', $user->getKey())->delete();
            }
        });

        Log::notice('Panel two-factor authentication reset', [
            'tenant_id' => $tenant?->getKey(),
            'user_id' => $user->getKey(),
            'reference' => $reference,
        ]);
    }
}
