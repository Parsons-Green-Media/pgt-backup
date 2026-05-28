<?php

namespace Pgt\Backup;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Pgt\Backup\Console\BackupCommand;

class PgtBackupServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/pgt-backup.php', 'pgt-backup');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/pgt-backup.php' => config_path('pgt-backup.php'),
            ], 'pgt-backup-config');

            $this->commands([BackupCommand::class]);
        }

        $this->registerSchedule();
    }

    protected function registerSchedule(): void
    {
        $cron = config('pgt-backup.cron');

        if (! $cron) {
            return;
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) use ($cron): void {
            $timezone = config('pgt-backup.timezone') ?? config('app.timezone');

            $schedule->command(BackupCommand::class)
                ->cron($cron)
                ->timezone($timezone)
                ->withoutOverlapping()
                ->runInBackground()
                ->appendOutputTo(storage_path('logs/pgt-backup.log'));
        });
    }
}
