<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Tests\Feature;

use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Livewire\SimpleUserMenu;
use Filament\Panel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use VmeRetail\MultitenancyKit\Actions\UpdateTenantSecurity;
use VmeRetail\MultitenancyKit\Security\TenantSecurity;
use VmeRetail\MultitenancyKit\Tests\Fixtures\TenantUser;
use VmeRetail\MultitenancyKit\Tests\TestCase;

final class TenantSecurityTest extends TestCase
{
    protected $enablesPackageDiscoveries = true;

    private TenantUser $user;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'database.default' => 'landlord',
            'auth.providers.tenant' => ['driver' => 'eloquent', 'model' => TenantUser::class],
            'auth.guards.tenant' => ['driver' => 'session', 'provider' => 'tenant'],
        ]);

        $migration = require __DIR__.'/../../database/migrations/tenant/2026_12_23_000002_create_tenant_security_table.php';
        DB::usingConnection('tenant', $migration->up(...));
        app('currentTenant')->id = 42;

        $this->user = new TenantUser([
            'id' => 7,
            'name' => 'Admin',
            'central_user' => false,
            'app_authentication_secret' => 'test',
        ]);
        $this->actingAs($this->user, 'tenant');
    }

    public function test_security_menu_saves_the_tenant_policy(): void
    {
        // Given an enrolled tenant manager and an optional policy.
        $this->registerManagerPanel();
        $this->assertFalse(TenantSecurity::requiresTwoFactor());

        // When the manager confirms the new requirement in the user menu.
        Livewire::test(SimpleUserMenu::class)
            ->assertSee('Security')
            ->mountAction('tenantSecurity')
            ->assertActionMounted('tenantSecurity')
            ->assertFormFieldExists('require_two_factor')
            ->assertSchemaStateSet(['require_two_factor' => false])
            ->fillForm(['require_two_factor' => true])
            ->callMountedAction()
            ->assertHasNoErrors();

        // Then the tenant requires two-factor authentication.
        $this->assertTrue(TenantSecurity::requiresTwoFactor());
    }

    public function test_manager_can_restore_optional_authentication_and_the_change_is_audited(): void
    {
        // Given a tenant that requires two-factor authentication.
        Gate::define('manage-tenant-security', fn (): bool => true);
        $update = app(UpdateTenantSecurity::class);
        $update->execute(true);
        $log = Log::spy();

        // When a manager makes authentication optional again.
        $update->execute(false);

        // Then the existing policy is updated and the actor is recorded.
        $this->assertFalse(TenantSecurity::requiresTwoFactor());
        $this->assertDatabaseCount('tenant_security', 1, 'tenant');
        $log->shouldHaveReceived('info')->once()->with('Tenant security updated', [
            'tenant_id' => 42,
            'user_id' => 7,
            'require_two_factor' => false,
        ]);
    }

    public function test_missing_gate_denies_even_with_a_global_override(): void
    {
        // Given a host without an explicit tenant security gate.
        Gate::before(fn (): bool => true);

        // When the user attempts to bypass the hidden menu, then the update is denied.
        $this->assertFalse(TenantSecurity::settingsAction()->isVisible());
        $this->expectException(AuthorizationException::class);
        app(UpdateTenantSecurity::class)->execute(true);
    }

    public function test_execution_rechecks_the_gate_after_the_menu_was_shown(): void
    {
        // Given a manager who has opened the settings menu.
        Gate::define('manage-tenant-security', fn (): bool => true);
        $action = TenantSecurity::settingsAction();
        $this->assertTrue($action->isVisible());

        // When permission is revoked before submission, then the action is denied.
        Gate::define('manage-tenant-security', fn (): bool => false);
        $this->expectException(AuthorizationException::class);
        $action->data(['require_two_factor' => true])->call();
    }

    public function test_central_users_cannot_manage_security_even_if_the_gate_allows_it(): void
    {
        // Given an impersonated user with an otherwise permissive gate.
        Gate::define('manage-tenant-security', fn (): bool => true);
        $this->user->central_user = true;

        // When the user attempts to bypass the hidden menu, then the update is denied.
        $this->assertFalse(TenantSecurity::settingsAction()->isVisible());
        $this->expectException(AuthorizationException::class);
        app(UpdateTenantSecurity::class)->execute(true);
    }

    public function test_missing_tenant_prevents_access_to_the_previous_policy(): void
    {
        // Given a mandatory policy on the last active tenant connection.
        Gate::define('manage-tenant-security', fn (): bool => true);
        app(UpdateTenantSecurity::class)->execute(true);

        // When the tenant context ends.
        app()->forgetInstance('currentTenant');

        // Then the previous policy is neither applied nor editable.
        $this->assertFalse(TenantSecurity::requiresTwoFactor());
        $this->assertFalse(TenantSecurity::settingsAction()->isVisible());
        $this->expectException(AuthorizationException::class);
        app(UpdateTenantSecurity::class)->execute(false);
    }

    public function test_managers_must_enrol_before_requiring_two_factor_authentication(): void
    {
        // Given a tenant manager without an authenticator.
        $this->registerManagerPanel();
        $this->user->app_authentication_secret = null;

        // When the manager tries to enable the requirement.
        $menu = Livewire::test(SimpleUserMenu::class)
            ->callAction('tenantSecurity', ['require_two_factor' => true]);

        // Then the field displays a validation error and authentication stays optional.
        $menu->assertHasFormErrors(['require_two_factor']);
        $this->assertFalse(TenantSecurity::requiresTwoFactor());
    }

    private function registerManagerPanel(): void
    {
        Gate::define('manage-tenant-security', fn (TenantUser $user): bool => $user === $this->user);
        $action = TenantSecurity::settingsAction();
        $this->assertTrue($action->isConfirmationRequired());

        $panel = Panel::make()
            ->id('tenant')
            ->authGuard('tenant')
            ->userMenuItems([$action, Action::make('logout')]);
        Filament::registerPanel($panel);
        Filament::setCurrentPanel($panel);
    }
}
