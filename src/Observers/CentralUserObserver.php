<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Observers;

use VmeRetail\MultitenancyKit\Actions\SyncCentralUser;
use VmeRetail\MultitenancyKit\Models\CentralUser;

final readonly class CentralUserObserver
{
    public function __construct(
        private SyncCentralUser $syncCentralUser,
    ) {}

    public function created(CentralUser $centralUser): void
    {
        $this->syncCentralUser->execute($centralUser);
    }

    public function updated(CentralUser $centralUser): void
    {
        if (! $centralUser->wasChanged(['email', ...config('multitenancy-kit.sync_fields')])) {
            return;
        }

        $originalEmail = $centralUser->getOriginal('email');
        $previousEmail = $centralUser->wasChanged('email') && is_string($originalEmail)
            ? $originalEmail
            : null;

        $this->syncCentralUser->execute($centralUser, $previousEmail);
    }
}
