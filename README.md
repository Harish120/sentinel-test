# sentinel-test

Demo application for the [`harryes/laravel-sentinellog`](https://github.com/Harish120/laravel-sentinellog) package.
It exercises every major feature so you can see real behaviour rather than reading theory.

---

## What this demo covers

| Feature | Where to see it |
|---------|----------------|
| Login / logout event logging | Dashboard → Recent Authentication Logs |
| Brute-force protection | Login page: after 5 wrong passwords for one account, that account is throttled from your IP (HTTP 429). After 20 from any IPs, new browsers wait to sign in; browsers that signed in before still can |
| Device recognition (HttpOnly cookie) | Dashboard → Current Device panel |
| Location verification (verify / deny email links) | Triggered on first login from a new city |
| Two-factor authentication (TOTP) | Dashboard → Setup 2FA |
| 2FA recovery codes | Shown once when you turn on 2FA, used on the verify page |
| Trusted devices (skip 2FA for 30 days) | Tick "Remember this device" on the verify page; manage them under Active Sessions |
| Password check for sensitive actions | Signing out devices, removing trusted devices, turning 2FA off and making new recovery codes |
| SSO token generation & login | Dashboard → Generate SSO Token |
| Geo-fencing | Enable via `SENTINEL_LOG_GEO_FENCING_ENABLED=true` |
| Session hijacking detection | Automatic: a session cookie used from another browser is logged out |
| Active sessions (sign out other devices) | Dashboard → Active Sessions (asks for your password before signing out) |
| Password change signs out other devices *(new in v1.6)* | Active Sessions → Change password: this browser stays signed in, every other one is signed out, and you get an email |
| Session limit (3 per user in this demo) | Sign in from a 4th browser: the login form explains why it's refused |
| Security events | Dashboard → Recent Security Events |
| Daily cleanup | `routes/console.php` |
| Upgrade notes | `/changelog` route |

---

## Requirements

- PHP ^8.2
- Composer
- SQLite (default — zero config) **or** MySQL / PostgreSQL

---

## Quick start

```bash
git clone https://github.com/Harish120/sentinel-test.git
cd sentinel-test

composer install

cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan db:seed          # creates demo user
php artisan serve
```

Default demo credentials (see `database/seeders/DatabaseSeeder.php`):

| Field    | Value             |
|----------|-------------------|
| Email    | test@example.com  |
| Password | password123       |

---

## Package version

```json
"harryes/laravel-sentinellog": "^1.6"
```

---

## Integration guide

### 1. User model

Your `User` model must use the `NotifiesAuthenticationEvents` trait and implement both
contracts so the middleware and listeners can work correctly:

```php
use Harryes\SentinelLog\Contracts\NotifiableWithFailedAttempt;
use Harryes\SentinelLog\Contracts\TwoFactorAuthenticatable;
use Harryes\SentinelLog\Traits\NotifiesAuthenticationEvents;

class User extends Authenticatable implements TwoFactorAuthenticatable, NotifiableWithFailedAttempt
{
    use NotifiesAuthenticationEvents, HasFactory, Notifiable;

    protected function casts(): array
    {
        return [
            'two_factor_secret'     => 'encrypted',  // encrypts TOTP seed at rest
            'two_factor_enabled_at' => 'datetime',
            'password'              => 'hashed',
        ];
    }

    public function getTwoFactorSecret(): ?string
    {
        return $this->two_factor_secret;
    }

    public function getTwoFactorEnabledAt(): ?\DateTimeInterface
    {
        return $this->two_factor_enabled_at;
    }
}
```

### 2. Migrations

```bash
php artisan migrate
```

The package's migrations create these tables:

| Table | Purpose |
|-------|---------|
| `authentication_logs` | Every login / logout / failed event |
| `sentinel_sessions` | Active session tracking |
| `sentinel_blocked_ips` | IPs blocked for password spraying |
| `sentinel_sso_tokens` | SSO one-time tokens (stored as hashes) |
| `location_verifications` | Pending verify / deny email links |
| `sentinel_recovery_codes` | Unused 2FA recovery codes (stored as hashes) *(new in v1.3)* |
| `sentinel_trusted_devices` | Browsers that skip the 2FA challenge (tokens stored as hashes) *(new in v1.5)* |
| Users table columns | `two_factor_secret` (TEXT), `two_factor_enabled_at` |

Upgrading to v1.6, `php artisan migrate` also replaces the session IDs stored in these tables
with keyed hashes, and adds indexes for the daily cleanup. Signed-in users stay signed in.

### 3. Middleware

The package registers its middleware aliases unconditionally. Add them to any route group;
they pass through safely when the feature is disabled:

```php
Route::middleware(['auth', 'sentinel-log.geofence', 'sentinel-log.2fa'])->group(function () {
    // protected routes, including the 2FA verify and setup pages
});
```

Your app must define named routes that the 2FA middleware redirects to:

```php
Route::get('/two-factor/verify', ...)->name('two-factor.verify');
Route::get('/two-factor/setup',  ...)->name('two-factor.setup');
```

The middleware never redirects a page to itself, and lets through routes whose names start
with `two-factor.verify.` (like `two-factor.verify.code`), so the verify pages can live inside
the protected group.

The session middleware (`TrackSessionActivity`) needs no setup: the package adds it to the `web`
and `api` groups itself. It signs out revoked sessions, stolen session cookies and, since v1.6,
every other device after a password change.

### 4. Two-factor verify route

The `sentinel-log.2fa` middleware sends users who have 2FA turned on to `two-factor.verify`
until they pass the challenge. Check the code with `attempt()`:

```php
Route::post('/two-factor/verify', function (Request $request, TwoFactorAuthenticationService $twoFactor) {
    if ($twoFactor->attempt($request->user(), (string) $request->input('code'))) {
        return redirect()->intended(route('dashboard'));
    }

    return back()->withErrors(['code' => 'Invalid 2FA code']);
})->name('two-factor.verify.code');
```

`attempt()` limits wrong guesses (5 per 15 minutes by default) and marks the session as
verified for that user only.

> **Upgrading from v0.x or v1.1?** Don't use `verifyCode()` plus `session(['2fa_verified' => true])`
> any more. Up to v1.1.0 that let a 2FA pass on one account carry over to another account, and it
> never limited guesses.

### 5. Recovery codes *(new in v1.3)*

Create codes when a user turns on 2FA, and show them once:

```php
$codes = $twoFactor->generateRecoveryCodes($user);
```

Accept one on the verify page:

```php
Route::post('/two-factor/recovery', function (Request $request, TwoFactorAuthenticationService $twoFactor) {
    if ($twoFactor->attemptRecoveryCode($request->user(), (string) $request->input('recovery_code'))) {
        return redirect()->route('dashboard');
    }

    return back()->withErrors(['recovery_code' => 'Invalid recovery code']);
})->name('two-factor.verify.recovery');
```

Each code works once. Call `deleteRecoveryCodes($user)` when the user turns 2FA off.

Put `password.confirm` on the routes that turn 2FA off and make new recovery codes. Otherwise
someone at an unlocked computer could switch off 2FA, or take a fresh set of codes and get past
2FA later from anywhere:

```php
Route::post('/two-factor/recovery-codes', ...)->middleware('password.confirm')->name('two-factor.recovery-codes');
Route::delete('/two-factor/disable', ...)->middleware('password.confirm')->name('2fa.disable');
```

### 6. Active sessions page *(new in v1.4)*

`SessionTrackingService` lists a user's signed-in devices and signs them out:

```php
Route::get('/sessions', fn (SessionTrackingService $sessions) => view('sessions', [
    'sessions' => $sessions->activeSessions(auth()->user()),
]))->name('sessions.index');

Route::delete('/sessions/{reference}', function (string $reference, SessionTrackingService $sessions) {
    abort_unless($sessions->revokeSession(auth()->user(), $reference), 404);

    return back();
})->middleware('password.confirm')->name('sessions.destroy');

Route::delete('/sessions', function (SessionTrackingService $sessions) {
    $sessions->revokeOtherSessions(auth()->user());

    return back();
})->middleware('password.confirm')->name('sessions.destroy-others');
```

Each session has `device`, `ip_address`, `location`, `last_activity`, `is_current` and a
`reference` for the sign-out button. The real session ID is never shown. A signed-out device
is logged out on its next request.

The two sign-out routes use Laravel's `password.confirm` middleware, so someone at an
unlocked computer can't sign the owner out of their other devices. It sends the user to a
route named `password.confirm` unless they typed their password in the last 3 hours
(`auth.password_timeout`). The demo's confirm page is in `routes/web.php`:

```php
Route::get('/confirm-password', fn () => view('confirm_password'))->name('password.confirm');

Route::post('/confirm-password', function (Request $request) {
    if (! Hash::check((string) $request->input('password'), $request->user()->password)) {
        return back()->withErrors(['password' => 'That password is incorrect.']);
    }

    $request->session()->passwordConfirmed();

    return redirect()->intended(route('sessions.index'));
})->middleware('throttle:5,1')->name('password.confirm.store');
```

`throttle:5,1` limits tries to 5 a minute, so a password can't be guessed here. For a button
that sends a POST or DELETE request (Sign out, Stop trusting, Disable 2FA), Laravel sends the
user back to the page they came from after confirming, so they click the button once more.

### 7. Trusted devices *(new in v1.5)*

Users can skip the 2FA code on a browser they trust. The verify form has a "Remember this
device" checkbox, and the verify route calls `trust()` after a correct code:

```php
if ($twoFactor->attempt($user, (string) $request->input('code'))) {
    if ($request->boolean('remember_device')) {
        $devices->trust($user); // TrustedDeviceService
    }

    return redirect()->intended(route('dashboard'));
}
```

`trust()` gives that browser its own HttpOnly cookie, for that user only, lasting
`two_factor.trusted_devices.days` (30). On the next sign-in there, `sentinel-log.2fa` lets
the user straight through. Changing the password or the 2FA secret ends the trust.

The Active sessions page lists trusted devices, and users can remove one or all of them:

```php
Route::delete('/trusted-devices/{id}', function (string $id, TrustedDeviceService $devices) {
    abort_unless($devices->revoke(auth()->user(), $id), 404);

    return back();
})->middleware('password.confirm')->name('trusted-devices.destroy');

Route::delete('/trusted-devices', function (TrustedDeviceService $devices) {
    $devices->revokeAll(auth()->user());

    return back();
})->middleware('password.confirm')->name('trusted-devices.destroy-all');
```

`devices($user)` returns each device's `name`, `ip_address`, `last_used_at`, `expires_at` and
`is_current`. `revoke()` only matches the signed-in user's own devices. The demo also calls
`revokeAll()` when the user turns 2FA off.

### 8. Password change *(new in v1.6)*

Change the password the usual way. The package notices it after the request, so nothing extra
is needed in the route (`routes/web.php`, `password.update`):

```php
Route::put('/password', function (Request $request) {
    $request->validate([
        'current_password' => ['required', 'current_password'],
        'password'         => ['required', 'confirmed', Password::min(8), 'different:current_password'],
    ]);

    $request->user()->update(['password' => $request->input('password')]);

    return back()->with('success', 'Password changed.');
})->middleware(['auth', 'throttle:5,1']);
```

What happens next:

- this browser stays signed in;
- every other session and "remember me" login is signed out on its next request;
- the user gets a "Your password was changed" email (`notifications.password_changed`);
- `PasswordChanged` is dispatched, and `password_changed` is written to the log.

A password reset signs out every session. Laravel's `Auth::logoutOtherDevices()` signs out the
other devices without an email. For a password changed outside a web request (an admin panel,
a console command), call `app(SessionTrackingService::class)->passwordChanged($user)`.
Turn the sign-out off with `SENTINEL_LOG_END_SESSIONS_ON_PASSWORD_CHANGE=false`.

### 9. Security events *(new in v1.4)*

Every event implements `Harryes\SentinelLog\Events\SecurityEvent`, so one listener receives
them all. This demo registers one in `AppServiceProvider`:

```php
Event::listen(SecurityEvent::class, [SecurityEventLog::class, 'record']);
```

`app/Support/SecurityEventLog.php` keeps each user's last 10 events in the cache for the
dashboard. In a real app you might post to Slack, page someone, or open a ticket instead.

| Event | When |
|-------|------|
| `AccountThrottled` | An account hits the wrong-password limit from one IP, or from many IPs (`acrossIps`) |
| `IpBlocked` | An IP is blocked for trying many accounts |
| `GeoFenceBlocked` | A request comes from a country that isn't allowed |
| `TwoFactorLockedOut` | Too many wrong 2FA codes |
| `RecoveryCodeUsed` | A recovery code is used (with how many are left) |
| `NewDeviceDetected` | A sign-in from a device not seen before |
| `SessionHijacked` | A session cookie is used from another browser |
| `LocationLoginDenied` | The user clicks "this wasn't me" in a location email |
| `DeviceTrusted` | A user ticks "Remember this device" and the browser is trusted |
| `PasswordChanged` | The password was changed; other devices are signed out *(new in v1.6)* |

### 10. Scheduler: daily cleanup

Add to `routes/console.php`:

```php
Schedule::command('sentinel-log:prune')->daily();
```

It removes old authentication logs, expired location checks, IP blocks, stale sessions, SSO tokens
and expired trusted devices.

### 11. Key config options (`config/sentinel-log.php`)

```php
// This demo allows 3 sessions per user (package default since v1.6: no limit).
'sessions' => [
    'max_active'             => env('SENTINEL_LOG_MAX_SESSIONS', 3),
    'end_on_password_change' => env('SENTINEL_LOG_END_SESSIONS_ON_PASSWORD_CHANGE', true),
],

'brute_force' => [
    'threshold'         => 5,  // wrong passwords for one account from one IP
    'account_threshold' => env('SENTINEL_LOG_BRUTE_FORCE_ACCOUNT_THRESHOLD', 20), // from any IPs
    'block_minutes'     => env('SENTINEL_LOG_BRUTE_FORCE_BLOCK_MINUTES', 15),     // first IP block, doubles after
],

'two_factor' => [
    'enabled'       => env('SENTINEL_LOG_2FA_ENABLED', false),
    'required'      => env('SENTINEL_LOG_2FA_REQUIRED', false), // force all users to set up 2FA
    'setup_route'   => 'two-factor.setup',
    'verify_route'  => 'two-factor.verify',
    'max_attempts'  => 5,  // wrong codes before a 15-minute lockout
    'decay_minutes' => 15,
    'trusted_devices' => [
        'enabled' => env('SENTINEL_LOG_2FA_TRUSTED_DEVICES_ENABLED', true),
        'days'    => env('SENTINEL_LOG_2FA_TRUSTED_DEVICES_DAYS', 30),
    ],
],

'geo_provider_url' => env('SENTINEL_LOG_GEO_PROVIDER_URL', 'https://ipwho.is'),

'location_verification' => [
    'enabled'   => env('SENTINEL_LOG_LOCATION_VERIFICATION_ENABLED', true),
    'token_ttl' => 1440, // minutes until verify/deny links expire (24 hours)
],
```

### 12. Customising location verification views (optional)

The package serves its own Blade views for the verify/deny confirmation pages — no
publishing required. If you want to customise them:

```bash
php artisan vendor:publish --tag=sentinel-log-views
```

Views are published to `resources/views/sentinel-log/location/`.

---

## Environment variables reference

| Variable | Default | Purpose |
|----------|---------|---------|
| `SENTINEL_LOG_ENABLED` | `true` | Master on/off switch |
| `SENTINEL_LOG_2FA_ENABLED` | `false` | Enable 2FA middleware registration |
| `SENTINEL_LOG_2FA_REQUIRED` | `false` | Force all users to configure 2FA |
| `SENTINEL_LOG_2FA_TRUSTED_DEVICES_ENABLED` | `true` | Let users trust a browser to skip 2FA |
| `SENTINEL_LOG_2FA_TRUSTED_DEVICES_DAYS` | `30` | Days a trusted browser skips 2FA |
| `SENTINEL_LOG_NOTIFY_NEW_DEVICE` | `true` | Email on new device login |
| `SENTINEL_LOG_NOTIFY_FAILED_ATTEMPT` | `true` | Email after repeated failures |
| `SENTINEL_LOG_NOTIFY_PASSWORD_CHANGED` | `true` | Email when the password changes *(v1.6)* |
| `SENTINEL_LOG_BRUTE_FORCE_ENABLED` | `true` | Throttle repeated failed logins |
| `SENTINEL_LOG_BRUTE_FORCE_IP_THRESHOLD` | `50` | Failures from one IP before the whole IP is blocked |
| `SENTINEL_LOG_BRUTE_FORCE_BLOCK_MINUTES` | `15` | First IP block; each new block doubles *(v1.6)* |
| `SENTINEL_LOG_BRUTE_FORCE_ACCOUNT_THRESHOLD` | `20` | Failures against one account from any IPs before it is locked *(v1.6)* |
| `SENTINEL_LOG_GEO_FENCING_ENABLED` | `false` | Block logins outside allowed countries |
| `SENTINEL_LOG_GEO_FENCING_ALLOWED_COUNTRIES` | `United States,Canada` | Comma-separated list |
| `SENTINEL_LOG_GEO_PROVIDER_URL` | `https://ipwho.is` | Geolocation API base URL; empty turns lookups off |
| `SENTINEL_LOG_LOCATION_VERIFICATION_ENABLED` | `true` | Send verify/deny emails on new location |
| `SENTINEL_LOG_SSO_ENABLED` | `false` | Log SSO logins as `sso_login` |
| `SENTINEL_LOG_SSO_CLIENT_ID` | `default_client` | Client ID SSO tokens are issued for |
| `SENTINEL_LOG_SSO_TOKEN_TTL_MINUTES` | `5` | Minutes an SSO token stays valid |
| `SENTINEL_LOG_SESSIONS_ENABLED` | `true` | Track and limit active sessions |
| `SENTINEL_LOG_MAX_SESSIONS` | `3` in this demo (package: no limit) | Most devices signed in at once *(v1.6)* |
| `SENTINEL_LOG_END_SESSIONS_ON_PASSWORD_CHANGE` | `true` | Sign out other devices after a password change *(v1.6)* |
| `SENTINEL_LOG_PRUNE_DAYS` | `30` | Days of authentication logs to keep |

---

## License

MIT
