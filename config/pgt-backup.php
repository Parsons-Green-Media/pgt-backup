<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Backup Disk
    |--------------------------------------------------------------------------
    |
    | The filesystem disk to store backups on. This should be a disk defined
    | in config/filesystems.php. Defaults to 's3', which uses the standard
    | AWS_* environment variables already present in most Laravel apps.
    |
    */

    'disk' => env('BACKUP_DISK', 's3'),

    /*
    |--------------------------------------------------------------------------
    | Storage Path
    |--------------------------------------------------------------------------
    |
    | The directory path within the disk where backups are stored.
    | Backups are named by timestamp: 2026-01-15_02-00-00_backup.sql.gz
    |
    */

    'path' => env('BACKUP_PATH', 'backups'),

    /*
    |--------------------------------------------------------------------------
    | Database Connection
    |--------------------------------------------------------------------------
    |
    | The database connection to back up. Leave null to use the default
    | connection defined in config/database.php.
    | Supported drivers: mysql, pgsql, sqlite.
    |
    */

    'connection' => env('BACKUP_CONNECTION'),

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    |
    | How many backup files to keep on the disk. Once this limit is exceeded,
    | the oldest backups are pruned automatically after each successful run.
    | Set to null to keep all backups indefinitely.
    |
    */

    'keep' => env('BACKUP_KEEP', 30),

    /*
    |--------------------------------------------------------------------------
    | Schedule
    |--------------------------------------------------------------------------
    |
    | Cron expression controlling when the backup runs. Defaults to 2am daily.
    | Set to null to disable automatic scheduling (run manually via artisan).
    |
    | The timezone defaults to your app's timezone if not set here.
    |
    */

    'cron' => env('BACKUP_CRON', '0 2 * * *'),

    'timezone' => env('BACKUP_TIMEZONE'),

];
