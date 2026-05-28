<?php

namespace Pgt\Backup\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

class BackupCommand extends Command
{
    protected $signature = 'pgt:backup
                            {--connection= : Override the database connection to back up}
                            {--disk= : Override the storage disk}';

    protected $description = 'Back up the database and store it on S3';

    public function handle(): int
    {
        $connection = $this->option('connection') ?? config('pgt-backup.connection') ?? config('database.default');
        $disk = $this->option('disk') ?? config('pgt-backup.disk');

        $this->info("Starting database backup for connection [{$connection}]...");

        try {
            $this->validateConfig($connection, $disk);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $driver = config("database.connections.{$connection}.driver");
        $tmpPath = sys_get_temp_dir().'/pgt-backup-'.uniqid().'.sql.gz';

        try {
            $this->dump($driver, $connection, $tmpPath);
            $remote = $this->upload($tmpPath, $disk);
            $this->prune($disk);

            $this->info("Backup complete → {$remote}");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Backup failed: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            if (file_exists($tmpPath)) {
                unlink($tmpPath);
            }
        }
    }

    /**
     * Validate that everything needed for the backup is in place before starting.
     *
     * @throws \InvalidArgumentException
     */
    protected function validateConfig(string $connection, string $disk): void
    {
        if (! config("database.connections.{$connection}")) {
            throw new \InvalidArgumentException("Database connection [{$connection}] is not configured.");
        }

        $driver = config("database.connections.{$connection}.driver");
        $supported = ['mysql', 'pgsql', 'sqlite'];

        if (! in_array($driver, $supported)) {
            throw new \InvalidArgumentException(
                "Unsupported database driver [{$driver}]. Supported drivers: ".implode(', ', $supported).'.'
            );
        }

        if ($driver === 'mysql' && ! $this->binaryExists('mysqldump')) {
            throw new \InvalidArgumentException(
                '`mysqldump` was not found. Ensure it is installed and available in $PATH.'
            );
        }

        if ($driver === 'pgsql' && ! $this->binaryExists('pg_dump')) {
            throw new \InvalidArgumentException(
                '`pg_dump` was not found. Ensure it is installed and available in $PATH.'
            );
        }

        // Verify the disk is configured.
        try {
            Storage::disk($disk);
        } catch (\InvalidArgumentException) {
            throw new \InvalidArgumentException(
                "Storage disk [{$disk}] is not configured in config/filesystems.php."
            );
        }
    }

    protected function dump(string $driver, string $connection, string $tmpPath): void
    {
        match ($driver) {
            'mysql' => $this->dumpMysql($connection, $tmpPath),
            'pgsql' => $this->dumpPostgres($connection, $tmpPath),
            'sqlite' => $this->dumpSqlite($connection, $tmpPath),
        };
    }

    protected function dumpMysql(string $connection, string $tmpPath): void
    {
        $c = config("database.connections.{$connection}");

        $args = [
            'mysqldump',
            '--user='.$c['username'],
            '--host='.($c['host'] ?? '127.0.0.1'),
            '--port='.($c['port'] ?? 3306),
            '--single-transaction',
            '--no-tablespaces',
            $c['database'],
        ];

        // Pass the password via environment variable to avoid it appearing in
        // the process list.
        $this->runDump($args, ['MYSQL_PWD' => $c['password']], $tmpPath);
    }

    protected function dumpPostgres(string $connection, string $tmpPath): void
    {
        $c = config("database.connections.{$connection}");

        $args = [
            'pg_dump',
            '--username='.$c['username'],
            '--host='.($c['host'] ?? '127.0.0.1'),
            '--port='.($c['port'] ?? 5432),
            $c['database'],
        ];

        $this->runDump($args, ['PGPASSWORD' => $c['password']], $tmpPath);
    }

    protected function dumpSqlite(string $connection, string $tmpPath): void
    {
        $database = config("database.connections.{$connection}.database");

        if (! file_exists($database)) {
            throw new \RuntimeException("SQLite database file not found at [{$database}].");
        }

        $in = fopen($database, 'rb');
        if ($in === false) {
            throw new \RuntimeException("Could not open SQLite database file for reading.");
        }

        $gz = gzopen($tmpPath, 'wb9');
        if ($gz === false) {
            fclose($in);
            throw new \RuntimeException("Could not open temporary file for writing.");
        }

        try {
            while (! feof($in)) {
                gzwrite($gz, fread($in, 8192));
            }
        } finally {
            fclose($in);
            gzclose($gz);
        }
    }

    /**
     * Stream the dump process output directly through gzip into the temp file,
     * avoiding writing an uncompressed file to disk at any point.
     */
    protected function runDump(array $args, array $env, string $tmpPath): void
    {
        $gz = gzopen($tmpPath, 'wb9');
        if ($gz === false) {
            throw new \RuntimeException("Could not open temporary file for writing.");
        }

        $process = new Process($args);
        $process->setEnv($env);
        $process->setTimeout(3600);

        $stderrBuffer = '';

        $process->start(function (string $type, string $buffer) use ($gz, &$stderrBuffer): void {
            if ($type === Process::OUT) {
                gzwrite($gz, $buffer);
            } else {
                $stderrBuffer .= $buffer;
            }
        });

        $process->wait();
        gzclose($gz);

        if (! $process->isSuccessful()) {
            throw new ProcessFailedException($process);
        }

        if ($stderrBuffer !== '') {
            $this->warn('Dump warnings: '.trim($stderrBuffer));
        }
    }

    protected function upload(string $tmpPath, string $disk): string
    {
        $path = rtrim(config('pgt-backup.path'), '/');
        $format = config('pgt-backup.replace') ? 'Y-m-d' : 'Y-m-d_H-i-s';
        $filename = Carbon::now()->format($format).'_backup.sql.gz';
        $remote = "{$path}/{$filename}";

        $this->line("Uploading to [{$disk}://{$remote}]...");

        $stream = fopen($tmpPath, 'rb');
        if ($stream === false) {
            throw new \RuntimeException("Could not open backup file for upload.");
        }

        try {
            $success = Storage::disk($disk)->put($remote, $stream);
        } finally {
            fclose($stream);
        }

        if (! $success) {
            throw new \RuntimeException("Upload to disk [{$disk}] failed.");
        }

        return $remote;
    }

    protected function prune(string $disk): void
    {
        $keep = config('pgt-backup.keep');
        $keepForDays = config('pgt-backup.keep_for_days');

        if (! $keep && ! $keepForDays) {
            return;
        }

        $path = rtrim(config('pgt-backup.path'), '/');
        $storage = Storage::disk($disk);

        $files = collect($storage->files($path))->sort()->values();

        $cutoff = $keepForDays
            ? Carbon::now()->subDays((int) $keepForDays)
            : null;

        $toDelete = $files->filter(function (string $file) use ($files, $keep, $cutoff, $storage): bool {
            // Count-based: file is outside the last $keep files
            if ($keep && $files->search($file) < $files->count() - (int) $keep) {
                return true;
            }

            // Age-based: file is older than the cutoff
            if ($cutoff && Carbon::createFromTimestamp($storage->lastModified($file))->lt($cutoff)) {
                return true;
            }

            return false;
        });

        foreach ($toDelete as $file) {
            $storage->delete($file);
            $this->line("Pruned: {$file}");
        }
    }

    protected function binaryExists(string $binary): bool
    {
        $process = new Process(['which', $binary]);
        $process->run();

        return $process->isSuccessful();
    }
}
