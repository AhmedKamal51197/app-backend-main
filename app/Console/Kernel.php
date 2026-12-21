<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('exchange-rates:update')->daily();
        $schedule->command('tap:sync')->everyFiveMinutes()->withoutOverlapping();
        $schedule->command('notifications:retry-failed')->everyTenMinutes()->withoutOverlapping();
        // Wipe personal data of accounts deleted more than 30 days ago.
        $schedule->command('users:purge-deleted')->dailyAt('03:30');

        // Remove expired sign-ups that never confirmed their email OTP.
        $schedule->command('model:prune', ['--model' => [\App\Models\PendingRegistration::class]])->daily();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
