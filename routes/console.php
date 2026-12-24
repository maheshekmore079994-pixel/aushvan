<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// Hosted installs: a daily verified backup, kept under storage/app/backups (retention in config/shop.php)
// and downloadable from Settings → Backup. Needs the server's cron to run `php artisan schedule:run`.
Schedule::command('backup:run --if-due')->dailyAt('21:30')->withoutOverlapping();

// Spent request keys (repeat-safe POSTs) are only useful for a retry minutes later; a week is generous.
Schedule::call(fn () => DB::table('idempotency_keys')->where('created_at', '<', now()->subDays(7))->delete())
    ->name('prune-idempotency-keys')->daily()->withoutOverlapping();
