<?php

namespace App\Support;

use App\Models\User;
use Harryes\SentinelLog\Events\AccountThrottled;
use Harryes\SentinelLog\Events\DeviceTrusted;
use Harryes\SentinelLog\Events\GeoFenceBlocked;
use Harryes\SentinelLog\Events\IpBlocked;
use Harryes\SentinelLog\Events\LocationLoginDenied;
use Harryes\SentinelLog\Events\NewDeviceDetected;
use Harryes\SentinelLog\Events\PasswordChanged;
use Harryes\SentinelLog\Events\RecoveryCodeUsed;
use Harryes\SentinelLog\Events\SecurityEvent;
use Harryes\SentinelLog\Events\SessionHijacked;
use Harryes\SentinelLog\Events\TwoFactorLockedOut;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;

/**
 * Demo listener for the package's security events.
 *
 * Every event implements SecurityEvent, so one listener on that interface
 * receives all of them. A real app would page someone, post to Slack or open
 * a ticket here. The demo keeps each user's last few events in the cache and
 * shows them on the dashboard.
 */
class SecurityEventLog
{
    private const KEEP = 10;

    public function record(SecurityEvent $event): void
    {
        $user = $this->userOf($event);

        // Events about an IP rather than an account (IpBlocked, or a throttled
        // username that doesn't exist) have no dashboard to show them on.
        if ($user === null) {
            return;
        }

        $key = $this->key($user);
        $entries = Cache::get($key, []);

        array_unshift($entries, [
            'name'    => class_basename($event),
            'details' => $this->describe($event),
            'at'      => now()->toIso8601String(),
        ]);

        Cache::put($key, array_slice($entries, 0, self::KEEP), now()->addDay());
    }

    /**
     * @return list<array{name: string, details: string, at: string}>
     */
    public function recent(Authenticatable $user): array
    {
        return Cache::get($this->key($user), []);
    }

    private function userOf(SecurityEvent $event): ?Authenticatable
    {
        if ($event instanceof LocationLoginDenied) {
            return User::find($event->verification->authenticatable_id);
        }

        return property_exists($event, 'user') ? $event->user : null;
    }

    private function describe(SecurityEvent $event): string
    {
        return match (true) {
            $event instanceof AccountThrottled    => $event->acrossIps
                ? "{$event->attempts} wrong passwords from several IPs. New browsers must wait to sign in; yours that signed in before still can."
                : "{$event->attempts} wrong passwords from {$event->ip}. Sign-ins from that IP are paused.",
            $event instanceof PasswordChanged     => 'Your password was changed. Every other device was signed out.',
            $event instanceof IpBlocked           => "IP {$event->ip} was blocked.",
            $event instanceof GeoFenceBlocked     => "Blocked a request from {$event->ip} (" . ($event->location['country'] ?? 'unknown country') . ').',
            $event instanceof TwoFactorLockedOut  => "Too many wrong 2FA codes. Locked for {$event->secondsUntilUnlocked} seconds.",
            $event instanceof RecoveryCodeUsed    => "A recovery code was used. {$event->remaining} left.",
            $event instanceof NewDeviceDetected   => 'Signed in from a new device (' . ($event->log->ip_address ?? 'unknown IP') . ').',
            $event instanceof SessionHijacked     => "Possible session hijacking: {$event->reason}.",
            $event instanceof LocationLoginDenied => "A sign-in from {$event->verification->ip_address} was denied from the email link.",
            $event instanceof DeviceTrusted       => ($event->device->name ?: 'A device') . ' will skip the 2FA code until ' . $event->device->expires_at->toFormattedDateString() . '.',
            default                               => class_basename($event),
        };
    }

    private function key(Authenticatable $user): string
    {
        return 'demo.security_events.' . $user->getAuthIdentifier();
    }
}
