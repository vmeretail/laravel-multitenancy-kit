<?php

declare(strict_types=1);

namespace VmeRetail\MultitenancyKit\Tests\Feature;

use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Schemas\Schema as ActionSchema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use VmeRetail\MultitenancyKit\Actions\CreateImpersonationToken;
use VmeRetail\MultitenancyKit\Http\Middleware\EnsurePanelSecurity;
use VmeRetail\MultitenancyKit\Jobs\SyncCentralUserToTenantJob;
use VmeRetail\MultitenancyKit\LandlordPanelProvider;
use VmeRetail\MultitenancyKit\Models\CentralUser;
use VmeRetail\MultitenancyKit\Models\Tenant;
use VmeRetail\MultitenancyKit\Security\PanelAuthenticator;
use VmeRetail\MultitenancyKit\Security\PanelLogin;
use VmeRetail\MultitenancyKit\Security\PanelSession;
use VmeRetail\MultitenancyKit\Security\TwoFactorPlugin;
use VmeRetail\MultitenancyKit\Tests\Fixtures\TenantPanelProvider;
use VmeRetail\MultitenancyKit\Tests\Fixtures\TenantUser;
use VmeRetail\MultitenancyKit\Tests\TestCase;

final class PanelSecurityTest extends TestCase
{
    protected $enablesPackageDiscoveries = true;

    private CentralUser $staff;

    private TenantUser $copy;

    private Tenant $tenant;

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), LandlordPanelProvider::class, TenantPanelProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'auth.guards.tenant' => ['driver' => 'session', 'provider' => 'tenant'],
            'auth.providers.tenant' => ['driver' => 'kit-tenant', 'model' => TenantUser::class],
            'multitenancy-kit.two_factor_enabled' => true,
            'multitenancy-kit.tenant_user_model' => TenantUser::class,
            'multitenancy-kit.switch_tenant_tasks' => [],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $root = __DIR__.'/../../database/migrations';
        DB::setDefaultConnection('landlord');
        foreach (glob($root.'/landlord/000[123]*.php') as $path) {
            (require $path)->up();
        }
        DB::setDefaultConnection('tenant');
        Schema::connection('tenant')->create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->boolean('central_user')->default(false);
            $table->rememberToken();
            $table->timestamps();
        });
        foreach (glob($root.'/{security/landlord,tenant}/*.php', GLOB_BRACE) as $path) {
            (require $path)->up();
        }

        $this->tenant = Tenant::current();
        $this->tenant->saveQuietly();
        $this->staff = CentralUser::create([
            'name' => 'Staff',
            'email' => 'staff@example.org',
            'password' => 'password',
            'is_admin' => true,
        ]);
        $this->copy = TenantUser::create([
            'name' => 'Staff',
            'email' => $this->staff->email,
            'password' => $this->staff->password,
            'central_user' => true,
        ]);
        Filament::setCurrentPanel(Filament::getPanel('landlord'));
    }

    public function test_secure_custom_login_is_preserved(): void
    {
        // Given a host login page that inherits the challenge flow.
        $login = new class extends PanelLogin {};
        $panel = Panel::make()->id('custom')->login($login::class);

        // When the host registers panel security.
        $panel->plugin(new TwoFactorPlugin);

        // Then the host keeps its own login page.
        $this->assertSame($login::class, $panel->getLoginRouteAction());
    }

    public function test_first_login_requires_setup_before_the_dashboard(): void
    {
        // Given a new landlord administrator without an authenticator.
        $this->actingAs($this->staff, 'web');

        // When the administrator opens the dashboard.
        $response = $this->get('/admin');

        // Then the only way forward is the setup page.
        $url = Filament::getSetUpRequiredMultiFactorAuthenticationUrl();
        $response->assertRedirect($url);
        $this->get($url)->assertOk();
    }

    public function test_enrolled_landlord_must_complete_the_filament_challenge(): void
    {
        // Given a landlord with an encrypted authenticator secret.
        $provider = PanelAuthenticator::make();
        $this->staff->saveAppAuthenticationSecret($provider->generateSecret());
        $this->assertArrayNotHasKey('app_authentication_secret', $this->staff->toArray());
        $this->assertNotSame($this->staff->getAppAuthenticationSecret(), $this->staff->getRawOriginal('app_authentication_secret'));

        // When the user submits the password and then the current authenticator code.
        $login = Livewire::test(PanelLogin::class)
            ->set('data.email', $this->staff->email)
            ->set('data.password', 'password')
            ->call('authenticate')->assertHasNoErrors();
        $this->assertGuest('web');
        $login->set('data.multiFactor.app.code', $provider->getCurrentCode($this->staff))
            ->call('authenticate')->assertHasNoErrors();

        // Then the session is verified for this account.
        $this->assertAuthenticatedAs($this->staff, 'web');
        $this->assertTrue(PanelSession::verified($this->staff));
    }

    public function test_staff_credentials_are_not_accepted_by_the_tenant_guard(): void
    {
        // Given a synced staff account and a regular tenant user.
        $user = TenantUser::create(['name' => 'Local', 'email' => 'local@example.org', 'password' => Hash::make('password')]);

        // When the tenant guard checks both correct passwords.
        $guard = auth('tenant');

        // Then only the local account can sign in.
        $this->assertFalse($guard->attempt(['email' => $this->copy->email, 'password' => 'password']));
        $this->assertTrue($guard->attempt(['email' => $user->email, 'password' => 'password']));
    }

    public function test_enrolment_alone_cannot_issue_a_handoff(): void
    {
        // Given a staff account with no challenge proof in this session.
        $this->staff->saveAppAuthenticationSecret(PanelAuthenticator::make()->generateSecret());
        $this->actingAs($this->staff, 'web');

        // Then the kit must reject the request.
        $this->expectException(HttpException::class);

        // When staff attempt to enter a tenant.
        app(CreateImpersonationToken::class)->execute($this->tenant, $this->copy->id);
    }

    public function test_handoff_is_consumed_once_and_bound_to_the_tenant(): void
    {
        // Given a verified landlord session and an optional tenant.
        $url = $this->handoff();

        // When staff follow the link.
        $this->get($url)->assertRedirect('/');

        // Then the protected route opens only for this tenant and the link cannot be reused.
        $this->assertAuthenticatedAs($this->copy, 'tenant');
        $this->get('/tenant/protected')->assertOk();
        $this->get($url)->assertNotFound();
        $this->tenant->id = 42;
        $this->get('/tenant/protected')->assertForbidden();
    }

    public function test_handoff_expires_at_one_minute(): void
    {
        // Given an unused handoff.
        $url = $this->handoff();

        // When one minute elapses.
        $this->travel(60)->seconds();

        // Then it no longer grants a session.
        $this->get($url)->assertForbidden();
        $this->assertGuest('tenant');
    }

    public function test_disabling_security_does_not_revive_expired_handoffs(): void
    {
        // Given a verified staff link that has reached its expiry time.
        $url = $this->handoff();
        $this->travel(60)->seconds();

        // When panel security is turned off before redemption.
        config(['multitenancy-kit.two_factor_enabled' => false]);

        // Then the expired link cannot create a session.
        $this->get($url)->assertForbidden();
        $this->assertGuest('tenant');
    }

    public function test_local_handoffs_are_single_use_without_two_factor_authentication(): void
    {
        // Given a development handoff without an enrolled landlord.
        config(['multitenancy-kit.two_factor_enabled' => false]);
        $token = app(CreateImpersonationToken::class)->execute($this->tenant, $this->copy->id);
        $url = '/impersonate/'.$token->token;
        $this->travel(59)->seconds();

        // When the link is used just before it expires.
        $this->get($url)->assertRedirect('/');

        // Then the first login succeeds but a second one cannot reuse the link.
        $this->assertAuthenticatedAs($this->copy, 'tenant');
        auth('tenant')->logout();
        $this->get($url)->assertNotFound();
        $this->assertGuest('tenant');
    }

    #[TestWith(['export'])]
    #[TestWith(['import'])]
    public function test_downloads_enforce_current_tenant_policy_and_preserve_ownership(string $type): void
    {
        // Given an owner who can download a file while enrolment is optional.
        $user = TenantUser::create(['name' => 'Owner', 'email' => 'owner@example.org', 'password' => Hash::make('password')]);
        auth('tenant')->login($user);
        $url = $this->downloadUrl($type, $user);
        $this->get($url)->assertOk()->assertDownload();

        // When the tenant requires enrolment during the same session.
        DB::table('tenant_security')->insert(['id' => 1, 'require_two_factor' => true]);

        // Then the owner must complete setup, and a verified non-owner still cannot download.
        $panel = Filament::getPanel('tenant');
        $this->get($url)->assertRedirect($panel->getSetUpRequiredMultiFactorAuthenticationUrl());
        Filament::setCurrentPanel($panel);
        PanelAuthenticator::make()->saveSecret($user, PanelAuthenticator::make()->generateSecret());
        $this->get($url)->assertOk()->assertDownload();
        $other = TenantUser::create(['name' => 'Other', 'email' => 'other@example.org', 'password' => Hash::make('password')]);
        auth('tenant')->login($other);
        PanelAuthenticator::make()->saveSecret($other, PanelAuthenticator::make()->generateSecret());
        $this->get($url)->assertForbidden();
    }

    public function test_landlord_download_requires_the_central_host_and_setup(): void
    {
        // Given a signed landlord download with an authenticated administrator.
        auth('web')->login($this->staff);
        $url = URL::signedRoute('filament.exports.download', ['export' => 1, 'format' => 'csv', 'authGuard' => 'web'], absolute: false);

        // When the administrator follows the link on a tenant host.
        $this->get($url)->assertForbidden();

        // Then only the central host can offer setup and no file is served first.
        app()->forgetInstance('currentTenant');
        $this->get('http://unknown.example.org'.$url)->assertForbidden();
        $this->get('http://localhost'.$url)->assertRedirect(Filament::getPanel('landlord')->getSetUpRequiredMultiFactorAuthenticationUrl());
    }

    public function test_tenant_download_on_the_central_host_never_queries_a_tenant_database(): void
    {
        // Given a tenant session cookie on the central host without a selected tenant database.
        $url = $this->downloadUrl('export', $this->copy);
        $this->withSession([auth('tenant')->getName() => $this->copy->id]);
        app()->forgetInstance('currentTenant');
        $connection = DB::connection('tenant');
        $connection->enableQueryLog();

        // When the browser opens a valid relative tenant link on the landlord domain.
        $response = $this->get('http://localhost'.$url);

        // Then the host mismatch is rejected before resolving the tenant user.
        $response->assertForbidden();
        $this->assertSame([], $connection->getQueryLog());
    }

    public function test_download_rechecks_tenant_identity_and_challenge_proof(): void
    {
        // Given a signed download and an enrolled owner without a verified session.
        $user = TenantUser::create(['name' => 'Owner', 'email' => 'owner@example.org', 'password' => Hash::make('password')]);
        $user->saveAppAuthenticationSecret(PanelAuthenticator::make()->generateSecret());
        $url = $this->downloadUrl('export', $user);
        auth('tenant')->login($user);
        $original = $this->tenant->id;

        // When the same user ID resolves on another tenant.
        $this->tenant->id = 42;
        $this->get($url)->assertForbidden();

        // Then even on the original tenant the owner must complete the challenge.
        $this->tenant->id = $original;
        $this->get($url)->assertRedirect(Filament::getPanel('tenant')->getLoginUrl());
        $this->assertGuest('tenant');
    }

    public function test_optional_sessions_cannot_cross_tenants(): void
    {
        // Given a password-only session in a tenant with optional enrolment.
        $user = TenantUser::create(['name' => 'Local', 'email' => 'local@example.org', 'password' => Hash::make('password')]);
        auth('tenant')->login($user);
        $this->get('/tenant/protected')->assertOk();

        // When a different tenant resolves the same account ID.
        $this->tenant->id = 42;

        // Then the original login cannot grant access.
        $this->get('/tenant/protected')->assertForbidden();
    }

    public function test_external_route_requires_a_challenge_on_the_specified_panel(): void
    {
        // Given an enrolled tenant user signed in outside Filament with the landlord panel current.
        Route::get('/consent', fn (): string => 'consent')->middleware(['web', EnsurePanelSecurity::class.':tenant']);
        $user = TenantUser::create(['name' => 'Local', 'email' => 'local@example.org', 'password' => Hash::make('password')]);
        $user->saveAppAuthenticationSecret(PanelAuthenticator::make()->generateSecret());
        auth('tenant')->login($user);

        // When the user requests consent without passing a challenge.
        $response = $this->get('/consent');

        // Then they must sign in on the tenant panel.
        $response->assertRedirect(Filament::getPanel('tenant')->getLoginUrl());
        $this->assertGuest('tenant');
    }

    public function test_landlord_setup_rolls_back_when_recovery_codes_cannot_be_saved(): void
    {
        // Given a landlord enrolling while the default database is the tenant.
        $this->actingAs($this->staff, 'web');
        $provider = PanelAuthenticator::make()->recoverable();
        $secret = $provider->generateSecret();
        $setup = $provider->getActions()[0];
        $setup->arguments(['encrypted' => encrypt([
            'secret' => $secret,
            'recoveryCodes' => $provider->generateRecoveryCodes(),
            'userKey' => Filament::getUserScopedAuthIdentifier(),
        ])])->data(['code' => $provider->getCurrentCode($this->staff, $secret)]);
        CentralUser::saving(static function (CentralUser $user): void {
            if ($user->isDirty('app_authentication_recovery_codes')) {
                throw new RuntimeException('Recovery save failed');
            }
        });

        // When the second write fails inside the Filament action.
        try {
            $setup->call(['schema' => ActionSchema::make()]);
            $this->fail('The recovery save should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Recovery save failed', $exception->getMessage());
        }

        // Then the secret was rolled back and the tenant connection restored.
        $this->assertNull($this->staff->fresh()->getAppAuthenticationSecret());
        $this->assertSame('tenant', DB::getDefaultConnection());
    }

    public function test_authenticator_changes_do_not_trigger_staff_sync(): void
    {
        // Given an existing staff account.
        Queue::fake();
        $provider = PanelAuthenticator::make()->recoverable();

        // When the administrator sets up authentication and recovery codes.
        $this->staff->saveAppAuthenticationSecret($provider->generateSecret());
        $provider->saveRecoveryCodes($this->staff, $provider->generateRecoveryCodes());

        // Then only a subsequent profile change schedules a sync.
        Queue::assertNotPushed(SyncCentralUserToTenantJob::class);
        $this->staff->update(['name' => 'Updated']);
        Queue::assertPushed(SyncCentralUserToTenantJob::class, 1);
    }

    public function test_policy_change_applies_to_an_active_local_session(): void
    {
        // Given a local user on a tenant with optional enrolment.
        $user = TenantUser::create(['name' => 'Local', 'email' => 'local@example.org', 'password' => Hash::make('password')]);
        auth('tenant')->login($user);
        $this->get('/tenant/protected')->assertOk();

        // When the tenant switches to mandatory enrolment.
        DB::connection('tenant')->table('tenant_security')->insert(['id' => 1, 'require_two_factor' => true]);

        // Then even custom panel routes require setup and setup itself stays accessible.
        $url = Filament::getPanel('tenant')->getSetUpRequiredMultiFactorAuthenticationUrl();
        $this->get('/tenant/protected')->assertRedirect($url);
        $this->get($url)->assertOk();
    }

    public function test_direct_staff_session_cannot_use_an_optional_tenant(): void
    {
        // Given a session created outside the landlord handoff.
        $this->actingAs($this->copy, 'tenant');

        // When the staff member opens a protected route.
        $response = $this->get('/tenant/protected');

        // Then the synced flag alone cannot grant access.
        $response->assertForbidden();
    }

    public function test_reset_revokes_the_active_tenant_session_and_requires_new_setup(): void
    {
        // Given an enrolled local account with a verified session.
        $user = TenantUser::create(['name' => 'Local', 'email' => 'local@example.org', 'password' => Hash::make('password')]);
        Filament::setCurrentPanel(Filament::getPanel('tenant'));
        auth('tenant')->login($user);
        PanelAuthenticator::make()->saveSecret($user, PanelAuthenticator::make()->generateSecret());
        $this->get('/tenant/protected')->assertOk();

        // When an operator confirms a verified reset.
        $this->artisan('multitenancy-kit:reset-2fa local@example.org CASE-42')
            ->expectsConfirmation('Identity verified for local@example.org on test.localhost? Reset 2FA and revoke panel access?', 'yes')
            ->assertSuccessful();

        // Then the old session cannot continue, even though the tenant policy is optional.
        $user->refresh();
        $this->assertNull($user->getAppAuthenticationSecret());
        $this->assertNotNull($user->two_factor_reset_id);
        $this->get('/tenant/protected')->assertRedirect(Filament::getPanel('tenant')->getLoginUrl());
        $this->assertGuest('tenant');

        Livewire::test(PanelLogin::class)
            ->set('data.email', $user->email)
            ->set('data.password', 'password')
            ->call('authenticate')
            ->assertHasNoErrors();
        $this->get('/tenant/protected')->assertRedirect(Filament::getPanel('tenant')->getSetUpRequiredMultiFactorAuthenticationUrl());
    }

    public function test_landlord_reset_revokes_existing_and_unused_handoffs(): void
    {
        // Given a support session and a second unused handoff.
        $url = $this->handoff();
        $unused = app(CreateImpersonationToken::class)->execute($this->tenant, $this->copy->id);
        $this->get($url)->assertRedirect('/');
        $this->get('/tenant/protected')->assertOk();

        // When the operator resets the landlord account.
        app()->forgetInstance('currentTenant');
        $this->artisan('multitenancy-kit:reset-2fa staff@example.org CASE-43')
            ->expectsConfirmation('Identity verified for staff@example.org on landlord? Reset 2FA and revoke panel access?', 'yes')
            ->assertSuccessful();

        // Then both paths back into the tenant are closed.
        app()->instance('currentTenant', $this->tenant);
        $this->get('/tenant/protected')->assertForbidden();
        $this->get('/impersonate/'.$unused->token)->assertNotFound();
    }

    public function test_a_handoff_cannot_be_redeemed_on_another_tenant(): void
    {
        // Given a verified staff handoff intended for one tenant.
        $url = $this->handoff();

        // When it is opened in another tenant with the same local user ID.
        $this->tenant->id = 42;

        // Then the tenant guard stays unauthenticated.
        $this->get($url)->assertForbidden();
        $this->assertGuest('tenant');
    }

    public function test_recovery_code_can_only_be_used_once(): void
    {
        // Given an enrolled user who saved recovery codes.
        $provider = PanelAuthenticator::make()->recoverable();
        $this->staff->saveAppAuthenticationSecret($provider->generateSecret());
        $codes = $provider->generateRecoveryCodes();
        $provider->saveRecoveryCodes($this->staff, $codes);

        // When one code is redeemed.
        $this->assertTrue($provider->verifyRecoveryCode($codes[0], $this->staff));

        // Then it cannot be reused and the other codes remain valid.
        $this->assertFalse($provider->verifyRecoveryCode($codes[0], $this->staff));
        $this->assertTrue($provider->verifyRecoveryCode($codes[1], $this->staff));
    }

    private function downloadUrl(string $type, TenantUser $owner): string
    {
        $root = __DIR__.'/../../vendor/filament/actions/database/migrations';
        (require $root.'/create_'.$type.'s_table.php')->up();
        $attributes = ['user_id' => $owner->id, 'file_name' => 'items', 'total_rows' => 1];

        if ($type === 'export') {
            $export = Export::create($attributes + ['file_disk' => 'local', 'exporter' => Exporter::class]);
            Storage::fake('local')->put($export->getFileDirectory().'/headers.csv', 'Items');

            return URL::signedRoute('filament.exports.download', ['export' => $export, 'format' => 'csv', 'authGuard' => 'tenant'], absolute: false);
        }

        (require $root.'/create_failed_import_rows_table.php')->up();
        $import = Import::create($attributes + ['file_path' => 'items.csv', 'importer' => Importer::class]);

        return URL::signedRoute('filament.imports.failed-rows.download', ['import' => $import, 'authGuard' => 'tenant'], absolute: false);
    }

    private function handoff(): string
    {
        $this->actingAs($this->staff, 'web');
        PanelAuthenticator::make()->saveSecret($this->staff, PanelAuthenticator::make()->generateSecret());
        $token = app(CreateImpersonationToken::class)->execute($this->tenant, $this->copy->id);

        return '/impersonate/'.$token->token;
    }
}
