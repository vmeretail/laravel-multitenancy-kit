---
title: Panel security and recovery
type: feature
domain: authentication
status: implemented
related: [overview.md]
source_paths: [src/Security, src/Http/Middleware/EnsurePanelSecurity.php, src/Http/Middleware/EnsureDownloadSecurity.php, src/Actions/ConsumeStaffHandoff.php, src/Console/Commands/ResetTwoFactorCommand.php, database/migrations/tenant, database/migrations/security/landlord]
test_paths: [tests/Feature/PanelSecurityTest.php, tests/Feature/TenantSecurityTest.php]
---

## Functional behaviour

After the application opts in, landlord staff must use an authenticator app. Tenant users can enrol individually. Each tenant can require enrolment for all its local users without changing another tenant's policy.

## User workflows

1. Sign in with email and password. If setup is mandatory, complete setup or sign out. Otherwise open Profile to enrol. Scan the QR code, confirm a code and store recovery codes privately.
2. On later logins use an authenticator code or one unused recovery code. Regenerate recovery codes in Profile. Contact support if both the device and recovery codes are lost.
3. An enrolled, authorised tenant manager can open the user menu, select Security, set **Require two-factor authentication** and save. The next protected request applies the change, including for active users. Making enrolment optional leaves existing authenticators active.
4. Staff use **Log In** beside the tenant on the landlord panel. If the link has expired, start again there. Use **Return to Admin** to leave the tenant.

## Business rules

Staff links expire after 60 seconds and work once, even when 2FA is off. With panel security enabled, staff cannot log in directly to tenant panels or change a tenant's policy. A verified landlord session grants access only to that staff member's synced account. Required factors cannot be disabled. A support reset forces a new login and enrolment even under an optional policy.

Export downloads and failed-import CSV files require the same sign-in and enrolment as the panel. An existing link does not exempt its owner from a newly enabled policy. Filament still checks permission to access the file.

## Known limitations

The integration disables remembered sign-in. Apart from Filament downloads, separate APIs and browser routes outside the configured panels do not automatically inherit panel middleware. A lost-device reset requires an operator with console access.

## Technical implementation

1. Use a security-patched Filament 5 release. Review upstream advisories before rollout, particularly for authenticator management and multi-panel sessions. Use HTTPS, isolate tenant sessions by host, and keep handoff URLs out of logs.
2. Run `php artisan vendor:publish --tag=multitenancy-kit-security`. Review and commit the published files. Run the host's normal landlord and per-tenant migrations before activation. Keep the published tenant migrations for new tenants. They assume `users` with `remember_token` and `central_user` on tenant users. The landlord token table gains `central_user_id`.
3. On the tenant user model implement `HasAppAuthentication` and `HasAppAuthenticationRecovery` from `Filament\Auth\MultiFactor\App\Contracts` and use `InteractsWithAppAuthentication` and `InteractsWithAppAuthenticationRecovery` from the sibling `Concerns` namespace. See `tests/Fixtures/TenantUser.php`. Keep factor fields, `central_user` and `two_factor_reset_id` out of user-editable forms. The kit's `CentralUser` already implements both contracts.
4. Register `->plugin(new TwoFactorPlugin)` from `VmeRetail\MultitenancyKit\Security` **after** the tenant panel's guard, login, profile and authentication middleware configuration. The landlord provider registers it automatically. The plugin uses `PanelLogin` for stock logins and preserves custom subclasses of `PanelLogin`. Other custom logins fail registration when enabled. Both user models must implement `FilamentUser`. Define the `manage-tenant-security` Gate for trusted local managers. No definition means no settings access.
5. Protect browser routes sharing panel sessions, including OAuth consent. After resolving the tenant and authenticating the guard, apply `VmeRetail\MultitenancyKit\Http\Middleware\EnsurePanelSecurity::class.':app'`, replacing `app` with the correct panel ID. For routes supporting guests, call the middleware only for authenticated requests. Never accept the panel ID from request input.
6. The kit defaults to off. In the host's `config/multitenancy-kit.php`, set `two_factor_enabled` to `env('MULTITENANCY_KIT_2FA_ENABLED', in_array(env('APP_ENV', 'production'), ['staging', 'production'], true))`. Rebuild cached configuration and routes and invalidate old sessions and legacy links. Disable development login shortcuts whenever protection is on. Disabling the integration also removes enforcement for enrolled accounts.

`EnsurePanelSecurity` runs on authenticated panel routes and persists for Livewire. The login event binds even password-only sessions to their tenant and user. Filament registers setup routes at boot. The middleware reads the tenant's `tenant_security` row at request time. `PanelSession` binds a successful challenge or setup to the guard, user, tenant and current factor. `PanelAuthenticator` routes Filament's transactions to the user's connection. `TenantUserProvider` excludes staff credentials. `ConsumeStaffHandoff` requires a matching tenant user and authorised landlord, then conditionally deletes the unexpired token before logging in. Later requests recheck staff identity and factor.

On `filament.actions`, `EnsureDownloadSecurity` checks the signed guard (or default guard) against the tenant or central host before looking up a user. The kit requires exactly one matching protected panel and delegates to `EnsurePanelSecurity`. Filament's own session and file ownership checks still run. Set `tenant_panel_id` if several panels use the tenant guard. Custom download routes still need explicit protection.

After separate identity verification, run `php artisan multitenancy-kit:reset-2fa <email> <ticket>` in the landlord context for staff, or in the single affected tenant context for a local user. Confirm the displayed scope. The reset clears the encrypted secret, recovery codes and remember token, records a fresh reset ID, and logs the ticket and account scope. A landlord reset deletes outstanding staff links and invalidates active staff access on the next protected request. Never include credentials in the ticket reference.

## Internal dependencies

Filament provides the challenge, QR setup and hashed recovery codes. Its traits encrypt both columns and hide them from serialisation. The host must preserve its application encryption key. Spatie resolves the active tenant. `SyncCentralUserToTenant` excludes factor and reset fields. The kit logs policy changes with tenant, actor and policy state.

## Evidence and uncertainty

`PanelSecurityTest` covers the setup redirect, Filament challenge, recovery code reuse, active policy changes, direct staff login, handoff scope and expiry, and resets. `TenantSecurityTest` exercises the Livewire menu, permission checks and audit. SQLite tests verify sequential consumption, not concurrent requests. Each host still needs its own cached-route, session isolation and non-panel integration checks.
