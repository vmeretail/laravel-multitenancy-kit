<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Console\Commands;

use Illuminate\Console\Command;
use Spatie\Multitenancy\Contracts\IsTenant;
use VmeRetail\MultitenancyKit\Actions\ResetTwoFactor;

final class ResetTwoFactorCommand extends Command
{
    protected $signature = 'multitenancy-kit:reset-2fa {email} {reference : Identity verification ticket}';

    protected $description = 'Require fresh authentication and enrolment after verified device loss';

    public function handle(ResetTwoFactor $reset): int
    {
        $tenant = app(IsTenant::class)::current();
        $model = config($tenant ? 'multitenancy-kit.tenant_user_model' : 'multitenancy-kit.central_user_model');
        $user = $model::where('email', $this->argument('email'))->first();
        $reference = trim($this->argument('reference'));

        if (! $user || ($tenant && $user->central_user) || blank($reference)) {
            $this->error('Provide a local account and a verification ticket. Reset staff on the landlord only.');

            return self::FAILURE;
        }

        $scope = $tenant?->domain ?? 'landlord';
        if (! $this->confirm("Identity verified for {$user->email} on {$scope}? Reset 2FA and revoke panel access?")) {
            return self::FAILURE;
        }

        $reset->execute($user, $reference);

        return self::SUCCESS;
    }
}
