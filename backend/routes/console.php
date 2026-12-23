<?php

use App\Console\Commands\ReleaseExpiredEscrow;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Escrow settlement — pays erranders once the dispute window closes.
// NOTE: in Laravel 11+ schedules live here, NOT in Console Kernel::schedule().
// withoutOverlapping: a slow run must not overlap the next minute's run.
// onOneServer: with several app servers, only one runs it.
Schedule::command(ReleaseExpiredEscrow::class)
    ->everyMinute()
    ->withoutOverlapping(10)
    ->onOneServer();

// Withdrawal safety net — settles pending withdrawals whose transfer webhook
// was missed or whose transfer call timed out.
Schedule::command(\App\Console\Commands\ReconcileWithdrawals::class)
    ->everyFifteenMinutes()
    ->withoutOverlapping(30)
    ->onOneServer();

// Access tokens now expire (sanctum.expiration) — clear dead rows daily.
Schedule::command('sanctum:prune-expired --hours=24')->daily()->onOneServer();
