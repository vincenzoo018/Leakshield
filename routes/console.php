<?php

use App\Models\TeamInvitation;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    TeamInvitation::query()
        ->whereNotNull('expires_at')
        ->where('expires_at', '<', now())
        ->delete();
})->daily()->description('Delete expired team invitations');

// ARTA monitoring for CART (CART pages also run it, throttled, when the scheduler is not running)
Schedule::command('arta:monitor')->everyFiveMinutes()->withoutOverlapping();

// Officer-in-Charge designations that started or ended today move the waiting documents (LGC Sec. 46)
Schedule::command('oic:sync')->everyFiveMinutes()->withoutOverlapping();

// SMS that were spaced out or failed once (timeout, Semaphore busy) are sent / retried here
Schedule::command('sms:send-pending')->everyMinute()->withoutOverlapping();

// Emails held back by the daily cap go out as it allows; sends interrupted half-way are marked failed
Schedule::command('email:send-pending')->everyMinute()->withoutOverlapping();

// LeakShield: approved folders with an hourly / daily / weekly schedule are scanned when due; old scan history pruned
Schedule::command('leakshield:scan --due')->everyFifteenMinutes()->withoutOverlapping(30);
// LeakShield's server is a single point of failure: daily backups of its metadata database, weekly masked report exports
Schedule::command('leakshield:backup --scheduled')->dailyAt('01:00')->timezone('Asia/Manila')->withoutOverlapping();
Schedule::command('leakshield:export-reports --scheduled')->weeklyOn(1, '06:00')->timezone('Asia/Manila')->withoutOverlapping();

// Queued jobs (email sending and its retries), so the scheduler alone is enough; a separate `php artisan queue:work`
// (or `composer dev`) may run as well, the queue hands each job to one worker only
Schedule::command('queue:work --stop-when-empty --max-time=50')->everyMinute()->withoutOverlapping();
