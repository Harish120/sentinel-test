# sentinel-test

Demo application for the [`harryes/laravel-sentinellog`](https://github.com/Harish120/laravel-sentinellog) package.
It exercises every major feature so you can see real behaviour rather than reading theory.

---

## What this demo covers

| Feature | Where to see it |
|---------|----------------|
| Login / logout event logging | Dashboard → Recent Authentication Logs |
| Brute-force protection | Login page: after 5 wrong passwords for one account, that account is throttled from your IP (HTTP 429) |
| Device recognition (HttpOnly cookie) | Dashboard → Current Device panel |
| Location verification (verify / deny email links) | Triggered on first login from a new city |
| Two-factor authentication (TOTP) | Dashboard → Setup 2FA |
| 2FA recovery codes | Shown once when you turn on 2FA, used on the verify page |
| SSO token generation & login | Dashboard → Generate SSO Token |
| Geo-fencing | Enable via `SENTINEL_LOG_GEO_FENCING_ENABLED=true` |
| Session hijacking detection | Automatic: a session cookie used from another browser is logged out |
| Active sessions (sign out other devices) | Dashboard → Active Sessions (asks for your password before signing out) |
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
"harryes/laravel-sentinellog": "^1.4"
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
| Users table columns | `two_factor_secret` (TEXT), `two_factor_enabled_at` |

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

`throttle:5,1` limits tries to 5 a minute, so a password can't be guessed here. For a sign-out button (a DELETE request),
Laravel sends the user back to the page they came from after confirming, so they click
Sign out once more.

### 7. Security events *(new in v1.4)*

Every event implements `Harryes\SentinelLog\Events\SecurityEvent`, so one listener receives
them all. This demo registers one in `AppServiceProvider`:

```php
Event::listen(SecurityEvent::class, [SecurityEventLog::class, 'record']);
```

`app/Support/SecurityEventLog.php` keeps each user's last 10 events in the cache for the
dashboard. In a real app you might post to Slack, page someone, or open a ticket instead.

| Event | When |
|-------|------|
| `AccountThrottled` | An account hits the wrong-password limit from one IP |
| `IpBlocked` | An IP is blocked for trying many accounts |
| `GeoFenceBlocked` | A request comes from a country that isn't allowed |
| `TwoFactorLockedOut` | Too many wrong 2FA codes |
| `RecoveryCodeUsed` | A recovery code is used (with how many are left) |
| `NewDeviceDetected` | A sign-in from a device not seen before |
| `SessionHijacked` | A session cookie is used from another browser |
| `LocationLoginDenied` | The user clicks "this wasn't me" in a location email |

### 8. Scheduler: daily cleanup

Add to `routes/console.php`:

```php
Schedule::command('sentinel-log:prune')->daily();
```

It removes old authentication logs, expired location checks, IP blocks, stale sessions and SSO tokens.

### 9. Key config options (`config/sentinel-log.php`)

```php
// This demo allows 3 sessions per user (package default: 5).
'sessions' => [
    'max_active' => 3,
],

'two_factor' => [
    'enabled'       => env('SENTINEL_LOG_2FA_ENABLED', false),
    'required'      => env('SENTINEL_LOG_2FA_REQUIRED', false), // force all users to set up 2FA
    'setup_route'   => 'two-factor.setup',
    'verify_route'  => 'two-factor.verify',
    'max_attempts'  => 5,  // wrong codes before a 15-minute lockout
    'decay_minutes' => 15,
],

'geo_provider_url' => env('SENTINEL_LOG_GEO_PROVIDER_URL', 'https://ipwho.is'),

'location_verification' => [
    'enabled'   => env('SENTINEL_LOG_LOCATION_VERIFICATION_ENABLED', true),
    'token_ttl' => 30, // minutes until verify/deny links expire
],
```

### 10. Customising location verification views (optional)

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
| `SENTINEL_LOG_NOTIFY_NEW_DEVICE` | `true` | Email on new device login |
| `SENTINEL_LOG_NOTIFY_FAILED_ATTEMPT` | `true` | Email after repeated failures |
| `SENTINEL_LOG_BRUTE_FORCE_ENABLED` | `true` | Throttle repeated failed logins |
| `SENTINEL_LOG_BRUTE_FORCE_IP_THRESHOLD` | `50` | Failures from one IP before the whole IP is blocked |
| `SENTINEL_LOG_GEO_FENCING_ENABLED` | `false` | Block logins outside allowed countries |
| `SENTINEL_LOG_GEO_FENCING_ALLOWED_COUNTRIES` | `United States,Canada` | Comma-separated list |
| `SENTINEL_LOG_GEO_PROVIDER_URL` | `https://ipwho.is` | Geolocation API base URL |
| `SENTINEL_LOG_LOCATION_VERIFICATION_ENABLED` | `true` | Send verify/deny emails on new location |
| `SENTINEL_LOG_SSO_ENABLED` | `false` | Log SSO logins as `sso_login` |
| `SENTINEL_LOG_SSO_CLIENT_ID` | `default_client` | Client ID SSO tokens are issued for |
| `SENTINEL_LOG_SSO_TOKEN_TTL_MINUTES` | `5` | Minutes an SSO token stays valid |
| `SENTINEL_LOG_SESSIONS_ENABLED` | `true` | Track and limit active sessions |
| `SENTINEL_LOG_PRUNE_DAYS` | `30` | Days of authentication logs to keep |

---

## License

MIT
