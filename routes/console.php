<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Sentinel Log: daily cleanup
|--------------------------------------------------------------------------
| One command removes old authentication logs, expired location checks,
| IP blocks, stale sessions, SSO tokens and expired trusted devices. See
| `prune` in the config.
|--------------------------------------------------------------------------
*/

Schedule::command('sentinel-log:prune')->daily()->withoutOverlapping();
