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
    | Filenames are controlled by the 'replace' option below.
    |
    */

    'path' => env('BACKUP_PATH', 'pgt-backups'),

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
    | Replace Existing
    |--------------------------------------------------------------------------
    |
    | When true, each run overwrites the backup for the current day rather than
    | creating a new timestamped file. Useful if the backup runs more than once
    | a day and you only want one file per day on the disk.
    |
    | true  → filename: 2026-05-28_backup.sql.gz       (one per day, overwrites)
    | false → filename: 2026-05-28_02-00-00_backup.sql.gz (one per run, never overwrites)
    |
    */

    'replace' => env('BACKUP_REPLACE', false),

    /*
    |--------------------------------------------------------------------------
    | Retention — Count
    |--------------------------------------------------------------------------
    |
    | How many backup files to keep on the disk. Once this limit is exceeded,
    | the oldest backups are pruned automatically after each successful run.
    | Set to null to disable count-based pruning.
    |
    */

    'keep' => env('BACKUP_KEEP'),

    /*
    |--------------------------------------------------------------------------
    | Retention — Age
    |--------------------------------------------------------------------------
    |
    | Delete backups older than this many days. Defaults to 30.
    | Set to null to disable age-based pruning.
    |
    | Both 'keep' and 'keep_for_days' can be active simultaneously — a file is
    | pruned if it violates either rule.
    |
    */

    'keep_for_days' => env('BACKUP_KEEP_FOR_DAYS', 30),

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
