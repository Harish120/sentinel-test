<?php

namespace Tests\Feature;

use App\Models\User;
use Harryes\SentinelLog\Models\SentinelSession;
use Harryes\SentinelLog\Models\TrustedDevice;
use Harryes\SentinelLog\Notifications\PasswordChangedAlert;
use Harryes\SentinelLog\Services\TrustedDeviceService;
use Harryes\SentinelLog\Services\TwoFactorAuthenticationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SentinelDemoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // No real geolocation lookups from tests.
        Http::fake(['*' => Http::response(['success' => false], 500)]);
        $this->withoutVite();
    }

    private function user(bool $twoFactor = false): User
    {
        return User::create([
            'name'                  => 'Test User',
            'email'                 => 'test@example.com',
            'password'              => 'password123',
            'two_factor_secret'     => $twoFactor ? app(TwoFactorAuthenticationService::class)->generateSecret() : null,
            'two_factor_enabled_at' => $twoFactor ? now() : null,
        ]);
    }

    private function code(User $user): string
    {
        return app(TwoFactorAuthenticationService::class)->generateCode($user->fresh()->two_factor_secret);
    }

    public function test_login_and_logout(): void
    {
        $this->user();

        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123'])
            ->assertRedirect(route('dashboard'));
        $this->get('/dashboard')->assertOk()->assertSee('Welcome, Test User');

        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_wrong_passwords_are_throttled_for_that_account(): void
    {
        $this->user();

        foreach (range(1, 4) as $i) {
            $this->post('/login', ['email' => 'test@example.com', 'password' => 'wrong'])->assertSessionHasErrors('email');
        }

        $this->post('/login', ['email' => 'test@example.com', 'password' => 'wrong'])->assertStatus(429);
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123'])->assertStatus(429);
        $this->assertGuest();
    }

    public function test_two_factor_challenge_with_an_authenticator_code(): void
    {
        $user = $this->user(twoFactor: true);
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);

        $this->get('/dashboard')->assertRedirect(route('two-factor.verify'));
        $this->get('/two-factor/verify')->assertOk()->assertSee('Lost your phone?');

        $this->post('/two-factor/verify', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post('/two-factor/verify', ['code' => $this->code($user)])->assertRedirect(route('dashboard'));
        $this->get('/dashboard')->assertOk();
    }

    public function test_two_factor_guesses_are_limited(): void
    {
        $user = $this->user(twoFactor: true);
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);

        foreach (range(1, 5) as $i) {
            $this->post('/two-factor/verify', ['code' => '000000']);
        }

        $this->post('/two-factor/verify', ['code' => $this->code($user)])
            ->assertSessionHasErrors(['code' => 'Too many attempts. Try again in 900 seconds.']);
        $this->get('/dashboard')->assertRedirect(route('two-factor.verify'));
    }

    public function test_recovery_code_works_once(): void
    {
        $user  = $this->user(twoFactor: true);
        $codes = app(TwoFactorAuthenticationService::class)->generateRecoveryCodes($user);

        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);
        $this->post('/two-factor/recovery', ['recovery_code' => $codes[0]])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', 'Signed in with a recovery code. 7 codes left.');
        $this->get('/dashboard')->assertOk();

        $this->post('/logout');
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);
        $this->post('/two-factor/recovery', ['recovery_code' => $codes[0]])->assertSessionHasErrors('recovery_code');
        $this->get('/dashboard')->assertRedirect(route('two-factor.verify'));
    }

    public function test_setting_up_two_factor_shows_recovery_codes_once(): void
    {
        $user = $this->user();
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);

        $this->post('/two-factor/setup')->assertOk()->assertSee('Scan this QR code');
        $secret = session('two_factor_setup_secret');
        $this->assertNotEmpty($secret);

        $this->post('/two-factor/setup', ['code' => '000000'])->assertSessionHasErrors('code');

        $code = app(TwoFactorAuthenticationService::class)->generateCode($secret);
        $this->post('/two-factor/setup', ['code' => $code])->assertRedirect(route('two-factor.setup'));

        $this->assertNotNull($user->fresh()->two_factor_enabled_at);
        $this->assertCount(8, session('recovery_codes'));
        $codes = session('recovery_codes');
        $this->get('/two-factor/setup')->assertOk()->assertSee('Your recovery codes')->assertSee($codes[0]);
        $this->get('/two-factor/setup')->assertOk()->assertSee('Recovery codes left: 8')->assertDontSee($codes[0]);
        $this->get('/dashboard')->assertOk();
    }

    public function test_disabling_two_factor_deletes_recovery_codes(): void
    {
        $user    = $this->user(twoFactor: true);
        $service = app(TwoFactorAuthenticationService::class);
        $service->generateRecoveryCodes($user);

        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);
        $this->post('/two-factor/verify', ['code' => $this->code($user)]);
        $this->confirmPassword();
        $this->delete('/two-factor/disable')->assertRedirect(route('dashboard'));

        $this->assertNull($user->fresh()->two_factor_enabled_at);
        $this->assertSame(0, $service->remainingRecoveryCodes($user));
    }

    public function test_sso_token_logs_in_once(): void
    {
        $this->user();
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);
        $token = $this->post('/sso/generate')->assertOk()->viewData('token');
        $this->post('/logout');

        $this->post('/sso/login', ['sso_token' => $token])->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();

        $this->post('/logout');
        $this->post('/sso/login', ['sso_token' => $token])->assertSessionHasErrors('sso');
        $this->assertGuest();
    }

    public function test_dashboard_does_not_print_the_device_cookie(): void
    {
        $this->user();
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);

        $token = collect($this->app['cookie']->getQueuedCookies())
            ->first(fn ($c) => str_starts_with($c->getName(), 'sentinel_device_token'))?->getValue();

        $this->assertNotEmpty($token);
        $this->get('/dashboard')->assertOk()->assertDontSee($token);
    }

    /** As if the user had just confirmed their password on /confirm-password. */
    private function confirmPassword(): void
    {
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    private function otherDevice(User $user, string $id = 'other-device-session', string $ip = '203.0.113.9'): SentinelSession
    {
        return SentinelSession::create([
            'session_id'           => $id,
            'authenticatable_type' => User::class,
            'authenticatable_id'   => $user->id,
            'ip_address'           => $ip,
            'user_agent'           => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0',
            'device_info'          => [],
            'location'             => ['city' => 'Paris', 'country' => 'France'],
            'last_activity'        => now(),
        ]);
    }

    public function test_sessions_page_lists_this_device_and_others(): void
    {
        $user = $this->user();
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);
        $this->otherDevice($user);

        $this->get('/sessions')->assertOk()
            ->assertSee('This device')
            ->assertSee('203.0.113.9')
            ->assertSee('Paris, France')
            ->assertSee('Sign out all other devices')
            ->assertDontSee('other-device-session');
    }

    public function test_signing_out_one_other_device(): void
    {
        $user  = $this->user();
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);
        $other = $this->otherDevice($user);

        $this->confirmPassword();
        $this->from('/sessions')->delete('/sessions/' . $other->reference)
            ->assertRedirect('/sessions')
            ->assertSessionHas('success', 'That device was signed out.');

        $this->assertDatabaseMissing('sentinel_sessions', ['session_id' => 'other-device-session']);
        $this->get('/dashboard')->assertOk();
    }

    public function test_cannot_sign_out_another_users_session(): void
    {
        $this->user();
        $stranger = User::create(['name' => 'Someone Else', 'email' => 'else@example.com', 'password' => 'password123']);
        $theirs   = $this->otherDevice($stranger);

        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);
        $this->confirmPassword();
        $this->delete('/sessions/' . $theirs->reference)->assertNotFound();

        $this->assertDatabaseHas('sentinel_sessions', ['session_id' => 'other-device-session']);
    }

    public function test_signing_out_all_other_devices_keeps_this_one(): void
    {
        $user = $this->user();
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);
        $this->otherDevice($user, 'first-other');
        $this->otherDevice($user, 'second-other');

        $this->confirmPassword();
        $this->from('/sessions')->delete('/sessions')
            ->assertSessionHas('success', 'Signed out of 2 other sessions.');

        $this->assertSame(1, SentinelSession::where('authenticatable_id', $user->id)->count());
        $this->get('/sessions')->assertOk()->assertSee('This device')->assertDontSee('Sign out all other devices');
    }

    public function test_dashboard_lists_security_events(): void
    {
        $user  = $this->user(twoFactor: true);
        $codes = app(TwoFactorAuthenticationService::class)->generateRecoveryCodes($user);
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);

        $this->post('/two-factor/recovery', ['recovery_code' => $codes[0]]);

        $this->get('/dashboard')->assertOk()
            ->assertSee('Recent Security Events')
            ->assertSee('RecoveryCodeUsed')
            ->assertSee('A recovery code was used. 7 left.');
    }

    public function test_two_factor_lockout_shows_up_as_a_security_event(): void
    {
        $user = $this->user(twoFactor: true);
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);

        // Five wrong codes are allowed; the sixth attempt is refused and locks the user out.
        foreach (range(1, 6) as $i) {
            $this->post('/two-factor/verify', ['code' => '000000']);
        }

        $this->assertSame('TwoFactorLockedOut', app(\App\Support\SecurityEventLog::class)->recent($user)[0]['name']);
    }

    public function test_signing_in_on_a_second_device_is_not_a_security_event(): void
    {
        $user = $this->user();
        // Already signed in on another device, active a minute ago.
        $this->otherDevice($user)->forceFill([
            'device_info'   => ['hash' => 'laptop-device'],
            'location'      => ['lat' => 48.85, 'lon' => 2.35, 'city' => 'Paris', 'country' => 'France'],
            'last_activity' => now()->subMinute(),
        ])->save();

        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);

        $names = array_column(app(\App\Support\SecurityEventLog::class)->recent($user), 'name');
        $this->assertNotContains('SessionHijacked', $names);
        $this->get('/dashboard')->assertOk()->assertDontSee('SessionHijacked');
    }

    public function test_signing_out_a_device_asks_for_the_password_first(): void
    {
        $user  = $this->user();
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);
        $other = $this->otherDevice($user);

        $this->from('/sessions')->delete('/sessions/' . $other->reference)
            ->assertRedirect(route('password.confirm'));
        $this->from('/sessions')->delete('/sessions')
            ->assertRedirect(route('password.confirm'));

        $this->assertDatabaseHas('sentinel_sessions', ['session_id' => 'other-device-session']);
    }

    public function test_confirming_the_password_returns_to_the_sessions_page(): void
    {
        $user  = $this->user();
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);
        $other = $this->otherDevice($user);

        $this->from('/sessions')->delete('/sessions/' . $other->reference);
        $this->get('/confirm-password')->assertOk()->assertSee('Confirm your password');

        $this->from('/confirm-password')->post('/confirm-password', ['password' => 'wrong'])
            ->assertSessionHasErrors('password');
        $this->post('/confirm-password', ['password' => 'password123'])
            ->assertRedirect('/sessions');

        $this->from('/sessions')->delete('/sessions/' . $other->reference)
            ->assertRedirect('/sessions')
            ->assertSessionHas('success', 'That device was signed out.');
        $this->assertDatabaseMissing('sentinel_sessions', ['session_id' => 'other-device-session']);
    }

    public function test_password_confirmation_guesses_are_limited(): void
    {
        $this->user();
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);

        foreach (range(1, 5) as $i) {
            $this->post('/confirm-password', ['password' => 'wrong'])->assertSessionHasErrors('password');
        }

        $this->post('/confirm-password', ['password' => 'password123'])->assertStatus(429);
    }

    public function test_confirm_password_page_needs_a_signed_in_user(): void
    {
        $this->get('/confirm-password')->assertRedirect(route('login'));
    }

    public function test_login_past_the_session_limit_shows_a_message(): void
    {
        $user = $this->user();
        foreach (['one', 'two', 'three'] as $id) {
            $this->otherDevice($user, "device-{$id}");
        }

        $this->from('/login')->post('/login', ['email' => 'test@example.com', 'password' => 'password123'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors(['email' => "You're already signed in on 3 devices, the most this demo allows. "
                . 'Sign out on one of them, or wait until one has been idle for 120 minutes.']);

        $this->assertGuest();
        $this->assertSame(3, SentinelSession::where('authenticatable_id', $user->id)->count());
    }

    public function test_sessions_page_explains_the_session_limit(): void
    {
        $this->user();
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);

        $this->get('/sessions')->assertOk()
            ->assertSee('a new sign-in is refused')
            ->assertDontSee('ends the oldest one');
    }

    /**
     * Signs in a 2FA user, passes the challenge (ticking "remember this
     * device" when asked), and carries the trust cookie into later requests,
     * as a browser would.
     */
    private function signInWithTwoFactor(User $user, bool $remember): void
    {
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);

        $response = $this->post('/two-factor/verify', array_filter([
            'code'            => $this->code($user),
            'remember_device' => $remember ? '1' : null,
        ]))->assertRedirect(route('dashboard'));

        $cookie = $response->getCookie(TrustedDeviceService::cookieName($user));

        if ($remember) {
            $this->assertNotNull($cookie, 'A remembered device gets a trust cookie.');
            $this->assertTrue($cookie->isHttpOnly());
            $this->withCookie($cookie->getName(), $cookie->getValue());
        } else {
            $this->assertNull($cookie, 'Without the checkbox, no trust cookie is set.');
        }
    }

    public function test_verify_page_offers_to_remember_the_device(): void
    {
        $this->user(twoFactor: true);
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);

        $this->get('/two-factor/verify')->assertOk()
            ->assertSee('name="remember_device"', false)
            ->assertSee('Remember this device for 30 days');
    }

    public function test_a_remembered_device_skips_the_challenge_next_time(): void
    {
        $user = $this->user(twoFactor: true);
        $this->signInWithTwoFactor($user, remember: true);
        $this->post('/logout');

        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);
        $this->get('/dashboard')->assertOk();
    }

    public function test_without_remembering_the_device_the_challenge_comes_back(): void
    {
        $user = $this->user(twoFactor: true);
        $this->signInWithTwoFactor($user, remember: false);
        $this->post('/logout');

        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);
        $this->get('/dashboard')->assertRedirect(route('two-factor.verify'));
    }

    public function test_trusting_a_device_shows_up_as_a_security_event(): void
    {
        $user = $this->user(twoFactor: true);
        $this->signInWithTwoFactor($user, remember: true);

        $this->get('/dashboard')->assertOk()
            ->assertSee('DeviceTrusted')
            ->assertSee('will skip the 2FA code until ' . now()->addDays(30)->toFormattedDateString());
    }

    public function test_sessions_page_lists_trusted_devices(): void
    {
        $user = $this->user(twoFactor: true);
        $this->signInWithTwoFactor($user, remember: true);

        $this->get('/sessions')->assertOk()
            ->assertSee('Trusted devices')
            ->assertSee('This browser')
            ->assertSee('Stop trusting');
    }

    public function test_sessions_page_explains_trusted_devices_when_there_are_none(): void
    {
        $this->user();
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);

        $this->get('/sessions')->assertOk()
            ->assertSee('Trusted devices')
            ->assertSee('No trusted devices.');
    }

    public function test_removing_a_trusted_device_asks_for_the_password_first(): void
    {
        $user = $this->user(twoFactor: true);
        $this->signInWithTwoFactor($user, remember: true);
        $device = TrustedDevice::firstOrFail();

        $this->from('/sessions')->delete('/trusted-devices/' . $device->id)
            ->assertRedirect(route('password.confirm'));
        $this->from('/sessions')->delete('/trusted-devices')
            ->assertRedirect(route('password.confirm'));

        $this->assertSame(1, TrustedDevice::count());
    }

    public function test_removing_a_trusted_device_brings_the_challenge_back(): void
    {
        $user = $this->user(twoFactor: true);
        $this->signInWithTwoFactor($user, remember: true);
        $device = TrustedDevice::firstOrFail();

        $this->confirmPassword();
        $this->from('/sessions')->delete('/trusted-devices/' . $device->id)
            ->assertRedirect('/sessions')
            ->assertSessionHas('success', 'That device will be asked for a 2FA code next time.');
        $this->assertSame(0, TrustedDevice::count());

        $this->post('/logout');
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);
        $this->get('/dashboard')->assertRedirect(route('two-factor.verify'));
    }

    public function test_cannot_remove_another_users_trusted_device(): void
    {
        $other = User::create(['name' => 'Other', 'email' => 'other@example.com', 'password' => 'password123']);
        $device = TrustedDevice::create([
            'authenticatable_type'    => User::class,
            'authenticatable_id'      => $other->id,
            'token_hash'              => str_repeat('a', 64),
            'credentials_fingerprint' => str_repeat('b', 64),
            'name'                    => 'Firefox on Windows',
            'expires_at'              => now()->addDays(30),
        ]);

        $this->user();
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);
        $this->confirmPassword();

        $this->delete('/trusted-devices/' . $device->id)->assertNotFound();
        $this->assertSame(1, TrustedDevice::count());
    }

    public function test_removing_all_trusted_devices(): void
    {
        $user = $this->user(twoFactor: true);
        $this->signInWithTwoFactor($user, remember: true);

        $this->confirmPassword();
        $this->from('/sessions')->delete('/trusted-devices')
            ->assertRedirect('/sessions')
            ->assertSessionHas('success', 'Removed 1 trusted device. Each will be asked for a 2FA code next time.');
        $this->assertSame(0, TrustedDevice::count());
    }

    public function test_disabling_two_factor_asks_for_the_password_first(): void
    {
        $user = $this->user(twoFactor: true);
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);
        $this->post('/two-factor/verify', ['code' => $this->code($user)]);

        $this->from('/two-factor/setup')->delete('/two-factor/disable')
            ->assertRedirect(route('password.confirm'));
        $this->assertNotNull($user->fresh()->two_factor_enabled_at);
    }

    public function test_disabling_two_factor_forgets_trusted_devices(): void
    {
        $user = $this->user(twoFactor: true);
        $this->signInWithTwoFactor($user, remember: true);

        $this->confirmPassword();
        $this->delete('/two-factor/disable')->assertRedirect(route('dashboard'));
        $this->assertSame(0, TrustedDevice::count());
    }

    public function test_new_recovery_codes_ask_for_the_password_first(): void
    {
        $user    = $this->user(twoFactor: true);
        $service = app(TwoFactorAuthenticationService::class);
        $codes   = $service->generateRecoveryCodes($user);
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);
        $this->post('/two-factor/verify', ['code' => $this->code($user)]);

        $this->from('/two-factor/setup')->post('/two-factor/recovery-codes')
            ->assertRedirect(route('password.confirm'));
        $this->assertTrue($service->attemptRecoveryCode($user, $codes[0]), 'The old codes still work.');

        $this->confirmPassword();
        $this->post('/two-factor/recovery-codes')
            ->assertRedirect(route('two-factor.setup'))
            ->assertSessionHas('recovery_codes');
    }

    public function test_confirming_the_password_returns_to_the_2fa_page(): void
    {
        $user = $this->user(twoFactor: true);
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);
        $this->post('/two-factor/verify', ['code' => $this->code($user)]);

        $this->from('/two-factor/setup')->post('/two-factor/recovery-codes');
        $this->post('/confirm-password', ['password' => 'password123'])
            ->assertRedirect('/two-factor/setup')
            ->assertSessionHas('success', 'Password confirmed. You can continue now.');
    }

    public function test_changelog_shows_the_1_6_release(): void
    {
        $this->get('/changelog')->assertOk()
            ->assertSee('v1.6.0')
            ->assertSee('A password change signs out every other device')
            ->assertSee('v1.5.0');
    }

    public function test_sessions_page_has_a_change_password_form(): void
    {
        $this->user();
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);

        $this->get('/sessions')->assertOk()
            ->assertSee('Change password')
            ->assertSee('Current password');
    }

    public function test_changing_the_password_signs_out_other_devices_and_sends_an_email(): void
    {
        Notification::fake();
        $user = $this->user();
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);
        $this->otherDevice($user);

        $this->from('/sessions')->put('/password', [
            'current_password'      => 'password123',
            'password'              => 'a-new-password-456',
            'password_confirmation' => 'a-new-password-456',
        ])->assertRedirect('/sessions')->assertSessionHas('success');

        $this->assertTrue(Hash::check('a-new-password-456', $user->fresh()->password));
        $this->assertSame(1, SentinelSession::where('authenticatable_id', $user->id)->count());
        Notification::assertSentToTimes($user, PasswordChangedAlert::class, 1);

        // This browser stays signed in, and the change is listed as a security event.
        $this->get('/dashboard')->assertOk()->assertSee('Your password was changed.');
    }

    public function test_changing_the_password_needs_the_current_one(): void
    {
        Notification::fake();
        $user = $this->user();
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);

        $this->from('/sessions')->put('/password', [
            'current_password'      => 'wrong-password',
            'password'              => 'a-new-password-456',
            'password_confirmation' => 'a-new-password-456',
        ])->assertRedirect('/sessions')->assertSessionHasErrors('current_password');

        $this->assertTrue(Hash::check('password123', $user->fresh()->password));
        Notification::assertNothingSentTo($user, PasswordChangedAlert::class);
    }

    public function test_the_new_password_must_differ_and_be_confirmed(): void
    {
        $user = $this->user();
        $this->post('/login', ['email' => 'test@example.com', 'password' => 'password123']);

        $this->from('/sessions')->put('/password', [
            'current_password'      => 'password123',
            'password'              => 'password123',
            'password_confirmation' => 'password123',
        ])->assertSessionHasErrors('password');

        $this->from('/sessions')->put('/password', [
            'current_password'      => 'password123',
            'password'              => 'a-new-password-456',
            'password_confirmation' => 'something-else-789',
        ])->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('password123', $user->fresh()->password));
    }

    public function test_changing_the_password_needs_a_signed_in_user(): void
    {
        $this->put('/password', ['current_password' => 'x', 'password' => 'y', 'password_confirmation' => 'y'])
            ->assertRedirect('/login');
    }
}
