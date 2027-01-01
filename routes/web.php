<?php

use Harryes\SentinelLog\Services\SessionTrackingService;
use Harryes\SentinelLog\Services\SsoAuthenticationService;
use Harryes\SentinelLog\Services\TrustedDeviceService;
use Harryes\SentinelLog\Services\TwoFactorAuthenticationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
|--------------------------------------------------------------------------
| Public Routes
|--------------------------------------------------------------------------
*/

Route::get('/', fn () => view('welcome'));
Route::get('/changelog', fn () => view('changelog'))->name('changelog');

/*
|--------------------------------------------------------------------------
| Authentication
| After 5 wrong passwords the package throttles that account from that IP
| (HTTP 429). After 50 from one IP across all accounts, the IP is blocked.
| A user already signed in on sessions.max_active devices (3 in this demo)
| can't sign in again until one of those sessions ends.
|--------------------------------------------------------------------------
*/

Route::get('/login', fn () => view('login'))->name('login')->middleware('guest');

Route::post('/login', function (Request $request) {
    try {
        $signedIn = Auth::attempt($request->only('email', 'password'));
    } catch (HttpException $e) {
        // The package refuses a login when the user already has the maximum
        // number of active sessions. It signs the user out again and aborts
        // with 403. Show that on the form instead of a bare error page.
        if ($e->getMessage() !== 'Maximum active sessions exceeded') {
            throw $e;
        }

        return back()->withErrors(['email' => "You're already signed in on "
            . config('sentinel-log.sessions.max_active') . ' devices, the most this demo allows. '
            . 'Sign out on one of them, or wait until one has been idle for '
            . config('session.lifetime') . ' minutes.'])->onlyInput('email');
    }

    if ($signedIn) {
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    return back()->withErrors(['email' => 'Invalid credentials'])->onlyInput('email');
})->middleware('guest');

/*
|--------------------------------------------------------------------------
| Authenticated Routes
| sentinel-log.2fa sends users who have 2FA turned on to the verify page
| until they pass it. It lets the verify routes themselves through, because
| their names start with the configured verify_route (two-factor.verify).
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'sentinel-log.geofence', 'sentinel-log.2fa'])->group(function () {

    Route::get('/dashboard', fn () => view('dashboard'))->name('dashboard');

    Route::post('/logout', function (Request $request) {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    })->name('logout');

    /*
    | 2FA challenge: authenticator code or recovery code
    */
    Route::get('/two-factor/verify', fn () => view('2fa_verify'))->name('two-factor.verify');

    Route::post('/two-factor/verify', function (Request $request, TwoFactorAuthenticationService $twoFactor, TrustedDeviceService $devices) {
        $user = $request->user();

        // attempt() checks the code, limits wrong guesses and marks the session
        // as verified for this user only.
        if ($twoFactor->attempt($user, (string) $request->input('code'))) {
            // "Remember this device": trust() gives this browser its own
            // HttpOnly cookie, so the next sign-in here skips the challenge
            // for two_factor.trusted_devices.days (30). Changing the password
            // or the 2FA secret ends the trust.
            if ($request->boolean('remember_device')) {
                $devices->trust($user);
            }

            return redirect()->intended(route('dashboard'));
        }

        return back()->withErrors(['code' => $twoFactor->isLockedOut($user)
            ? 'Too many attempts. Try again in ' . $twoFactor->secondsUntilUnlocked($user) . ' seconds.'
            : 'Invalid 2FA code']);
    })->name('two-factor.verify.code');

    Route::post('/two-factor/recovery', function (Request $request, TwoFactorAuthenticationService $twoFactor) {
        $user = $request->user();

        if ($twoFactor->attemptRecoveryCode($user, (string) $request->input('recovery_code'))) {
            return redirect()->route('dashboard')->with('success', 'Signed in with a recovery code. '
                . $twoFactor->remainingRecoveryCodes($user) . ' codes left.');
        }

        return back()->withErrors(['recovery_code' => $twoFactor->isLockedOut($user)
            ? 'Too many attempts. Try again in ' . $twoFactor->secondsUntilUnlocked($user) . ' seconds.'
            : 'Invalid recovery code']);
    })->name('two-factor.verify.recovery');

    /*
    | 2FA setup and management
    | Turning 2FA off and making new recovery codes need a recently confirmed
    | password, so someone at an unlocked computer can't weaken the account.
    */
    Route::get('/two-factor/setup', fn () => view('2fa_setup'))->name('two-factor.setup');

    Route::post('/two-factor/setup', function (Request $request, TwoFactorAuthenticationService $twoFactor) {
        $user = $request->user();

        if ($user->two_factor_enabled_at) {
            return redirect()->route('two-factor.setup');
        }

        // The secret stays in the session until the user proves their app works,
        // rather than travelling through the form.
        if ($request->filled('code')) {
            $secret = $request->session()->get('two_factor_setup_secret');

            if ($secret && $twoFactor->verifyCode($secret, (string) $request->input('code'))) {
                $user->update([
                    'two_factor_secret'     => $secret,
                    'two_factor_enabled_at' => now(),
                ]);
                $request->session()->forget('two_factor_setup_secret');
                $twoFactor->markVerified($user);

                return redirect()->route('two-factor.setup')
                    ->with('recovery_codes', $twoFactor->generateRecoveryCodes($user))
                    ->with('success', '2FA enabled. Save your recovery codes now.');
            }

            return back()->withErrors(['code' => 'Invalid 2FA code']);
        }

        $secret = $twoFactor->generateSecret();
        $request->session()->put('two_factor_setup_secret', $secret);

        return view('2fa_setup', [
            'secret'    => $secret,
            'qrCodeUrl' => $twoFactor->getQrCodeUrl($secret, $user->email, config('app.name')),
        ]);
    });

    Route::post('/two-factor/recovery-codes', function (Request $request, TwoFactorAuthenticationService $twoFactor) {
        return redirect()->route('two-factor.setup')
            ->with('recovery_codes', $twoFactor->generateRecoveryCodes($request->user()))
            ->with('success', 'New recovery codes created. The old ones no longer work.');
    })->middleware('password.confirm')->name('two-factor.recovery-codes');

    Route::delete('/two-factor/disable', function (Request $request, TwoFactorAuthenticationService $twoFactor, TrustedDeviceService $devices) {
        $request->user()->update([
            'two_factor_secret'     => null,
            'two_factor_enabled_at' => null,
        ]);
        $twoFactor->deleteRecoveryCodes($request->user());
        $devices->revokeAll($request->user());

        return redirect()->route('dashboard')->with('success', '2FA disabled.');
    })->middleware('password.confirm')->name('2fa.disable');

    /*
    | Password confirmation
    | Laravel's 'password.confirm' middleware sends the user here when they
    | haven't typed their password recently (auth.password_timeout, 3 hours by
    | default). Tries are limited to 5 a minute.
    */
    Route::get('/confirm-password', fn () => view('confirm_password'))->name('password.confirm');

    Route::post('/confirm-password', function (Request $request) {
        if (! Hash::check((string) $request->input('password'), $request->user()->password)) {
            return back()->withErrors(['password' => 'That password is incorrect.']);
        }

        $request->session()->passwordConfirmed();

        // Back to the page the user was on (Active sessions or 2FA settings),
        // where they can repeat the action.
        return redirect()->intended(route('sessions.index'))
            ->with('success', 'Password confirmed. You can continue now.');
    })->middleware('throttle:5,1')->name('password.confirm.store');

    /*
    | Active sessions: the user's signed-in devices
    | The sign-out routes need a recently confirmed password, so someone at an
    | unlocked computer can't sign the owner out of their other devices.
    */
    Route::get('/sessions', fn (SessionTrackingService $sessions, TrustedDeviceService $devices) => view('sessions', [
        'sessions'       => $sessions->activeSessions(auth()->user()),
        'trustedDevices' => $devices->devices(auth()->user()),
    ]))->name('sessions.index');

    Route::delete('/sessions/{reference}', function (string $reference, SessionTrackingService $sessions) {
        abort_unless($sessions->revokeSession(auth()->user(), $reference), 404);

        return back()->with('success', 'That device was signed out.');
    })->middleware('password.confirm')->name('sessions.destroy');

    Route::delete('/sessions', function (SessionTrackingService $sessions) {
        $count = $sessions->revokeOtherSessions(auth()->user());

        return back()->with('success', "Signed out of {$count} other " . str('session')->plural($count) . '.');
    })->middleware('password.confirm')->name('sessions.destroy-others');

    /*
    | Trusted devices: browsers that skip the 2FA challenge
    | Removing one makes that browser ask for a code at its next sign-in.
    | revoke() only matches the signed-in user's own devices.
    */
    Route::delete('/trusted-devices/{id}', function (string $id, TrustedDeviceService $devices) {
        abort_unless($devices->revoke(auth()->user(), $id), 404);

        return back()->with('success', 'That device will be asked for a 2FA code next time.');
    })->middleware('password.confirm')->name('trusted-devices.destroy');

    Route::delete('/trusted-devices', function (TrustedDeviceService $devices) {
        $count = $devices->revokeAll(auth()->user());

        return back()->with('success', "Removed {$count} trusted " . str('device')->plural($count)
            . '. Each will be asked for a 2FA code next time.');
    })->middleware('password.confirm')->name('trusted-devices.destroy-all');

    /*
    | Change password (new in SentinelLog 1.6)
    | Nothing here calls the package. Its middleware notices the new password
    | after the request: this browser stays signed in, every other session and
    | "remember me" login is signed out on its next request, the user gets a
    | "Your password was changed" email, and PasswordChanged is dispatched.
    */
    Route::put('/password', function (Request $request) {
        $request->validate([
            'current_password' => ['required', 'current_password'],
            'password'         => ['required', 'confirmed', Password::min(8), 'different:current_password'],
        ]);

        $request->user()->update(['password' => $request->input('password')]); // the "hashed" cast hashes it

        return back()->with('success', 'Password changed. Your other devices are signed out, and we emailed you about it.');
    })->middleware('throttle:5,1')->name('password.update');

    /*
    | SSO token generation
    */
    Route::match(['GET', 'POST'], '/sso/generate', function (Request $request, SsoAuthenticationService $sso) {
        if ($request->isMethod('POST')) {
            $token = $sso->generateToken($request->user(), config('sentinel-log.sso.client_id'));

            return view('sso_generate', compact('token'));
        }

        return view('sso_generate');
    })->name('sso.generate');
});

/*
|--------------------------------------------------------------------------
| SSO login
| Tokens work once and expire after sso.token_ttl_minutes (5 by default).
|--------------------------------------------------------------------------
*/

Route::match(['GET', 'POST'], '/sso/login', function (Request $request, SsoAuthenticationService $sso) {
    if (Auth::check()) {
        return redirect()->route('dashboard');
    }

    $token = (string) $request->input('sso_token');

    if ($token === '') {
        return view('sso_login');
    }

    if ($sso->login($token, config('sentinel-log.sso.client_id'))) {
        $request->session()->regenerate();

        return redirect()->route('dashboard')->with('success', 'Logged in via SSO.');
    }

    return redirect()->route('sso.login')->withErrors(['sso' => 'Invalid or expired SSO token']);
})->name('sso.login');
