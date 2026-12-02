<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// The hosting target (shared hosting) has proc_open/exec disabled, and Schedule::command() ALWAYS
// spawns a real OS subprocess to run the command. Schedule::call() with Artisan::call() runs the
// command's handle() in-process, with the same scheduling API (dailyAt …) and no subprocess.
// Every job below rides the one per-minute cron hitting `artisan schedule:run`.
Schedule::call(fn () => Artisan::call('zaylotix:expire-subscriptions'))->dailyAt('00:05');
Schedule::call(fn () => Artisan::call('zaylotix:payment-reminders'))->dailyAt('08:00');
Schedule::call(fn () => Artisan::call('zaylotix:backup'))->dailyAt('02:00');

// A long-running `queue:work` daemon is not an option on that host either, so queued jobs are
// drained in-process on the same cron tick: it processes whatever is due and exits once the queue
// is empty (--stop-when-empty) or after 50s (--max-time), whichever comes first.
Schedule::call(fn () => Artisan::call('queue:work', [
    '--stop-when-empty' => true,
    '--max-time' => 50,
    '--tries' => 1,
]))->everyMinute();
