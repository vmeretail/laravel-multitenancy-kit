<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Security;

use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use VmeRetail\MultitenancyKit\Actions\UpdateTenantSecurity;

final class TenantSecurity
{
    public static function requiresTwoFactor(): bool
    {
        if (! config('multitenancy-kit.tenant_model')::checkCurrent()) {
            return false;
        }

        return (bool) DB::connection(config('multitenancy-kit.tenant_database_connection_name'))
            ->table('tenant_security')
            ->where('id', 1)
            ->value('require_two_factor');
    }

    public static function settingsAction(): Action
    {
        return Action::make('tenantSecurity')
            ->label('Security')
            ->icon('heroicon-o-shield-check')
            ->visible(fn (): bool => self::manager() !== null)
            ->requiresConfirmation()
            ->modalHeading('Tenant security')
            ->modalDescription('Set up your authenticator in Profile first. When you turn this on, everyone must set up 2FA before they can continue. Turning it off keeps existing authenticators active.')
            ->modalSubmitActionLabel('Save changes')
            ->schema([
                Toggle::make('require_two_factor')
                    ->label('Require two-factor authentication')
                    ->default(fn (): bool => self::requiresTwoFactor())
                    ->markAsRequired(false)
                    ->required(),
            ])
            ->action(function (array $data, UpdateTenantSecurity $update, ?Schema $schema): void {
                try {
                    $update->execute($data['require_two_factor']);
                } catch (ValidationException $exception) {
                    if (! $schema) {
                        throw $exception;
                    }

                    throw ValidationException::withMessages([
                        $schema->getStatePath().'.require_two_factor' => $exception->errors()['require_two_factor'],
                    ]);
                }
            });
    }

    public static function manager(): ?Authenticatable
    {
        if (! config('multitenancy-kit.tenant_model')::checkCurrent()) {
            return null;
        }

        $user = auth(config('multitenancy-kit.tenant_auth_guard'))->user();

        if (
            ! $user
            || $user->central_user
            || ! Gate::has('manage-tenant-security')
            || ! Gate::forUser($user)->allows('manage-tenant-security')
        ) {
            return null;
        }

        return $user;
    }
}
