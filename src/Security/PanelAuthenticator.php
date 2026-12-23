<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Security;

use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Facades\Filament;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

final class PanelAuthenticator extends AppAuthentication
{
    public function getBrandName(): string
    {
        return config('app.name').' ('.request()->getHost().')';
    }

    public function getActions(): array
    {
        if (Filament::auth()->user()->central_user ?? false) {
            return [];
        }

        $actions = array_filter(parent::getActions(), fn (Action $action): bool => $action->getName() !== 'disableAppAuthentication' || ! PanelSession::required());

        // Filament opens its setup and disable transactions on the default connection.
        foreach ($actions as $action) {
            $handler = $action->getActionFunction();
            $action->action(function (Action $action, ?Schema $schema) use ($handler): void {
                $connection = Filament::auth()->user()->getConnection()->getName();
                DB::usingConnection($connection, fn (): mixed => $action->evaluate($handler, ['schema' => $schema]));
            });
        }

        return $actions;
    }

    public function saveSecret(HasAppAuthentication $user, #[SensitiveParameter] ?string $secret): void
    {
        abort_if(($user->central_user ?? false) || ($secret === null && PanelSession::required()), 403);

        $user->two_factor_reset_id = null;
        parent::saveSecret($user, $secret);

        if ($secret !== null) {
            PanelSession::verify($user);
        }
    }
}
