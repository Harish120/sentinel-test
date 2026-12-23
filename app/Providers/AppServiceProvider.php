<?php

namespace App\Providers;

use App\Support\SecurityEventLog;
use Harryes\SentinelLog\Events\SecurityEvent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        // One listener on the interface receives every SentinelLog security event.
        Event::listen(SecurityEvent::class, [SecurityEventLog::class, 'record']);
    }
}
