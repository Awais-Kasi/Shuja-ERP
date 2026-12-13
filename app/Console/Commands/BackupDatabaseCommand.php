<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Process;

/**
 * Writes a timestamped pg_dump of the application database to storage/app/backups
 * (or a chosen path). Dependency-free — it shells out to pg_dump, so schedule it
 * from the OS/cron or Laravel's scheduler for routine off-site backups.
 */
class BackupDatabaseCommand extends Command
{
    protected $signature = 'backup:database {--path= : Directory to write the dump into (defaults to storage/app/backups)}';

    protected $description = 'Write a timestamped pg_dump of the application database';

    public function handle(): int
    {
        $default = config('database.default');
        if ($default !== 'pgsql') {
            $this->error("backup:database supports the pgsql connection only (current: {$default}).");

            return self::FAILURE;
        }

        $db = config('database.connections.pgsql');
        $dir = rtrim((string) ($this->option('path') ?: storage_path('app/backups')), '/\\');
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            $this->error("Could not create backup directory: {$dir}");

            return self::FAILURE;
        }

        $stamp = Carbon::now()->format('Ymd_His');
        $file = $dir.DIRECTORY_SEPARATOR.$db['database']."_{$stamp}.sql";
        $pgDump = (string) config('backup.pg_dump_path', 'pg_dump');

        $this->info("Backing up '{$db['database']}' → {$file}");

        $result = Process::timeout(600)
            ->env(['PGPASSWORD' => (string) ($db['password'] ?? '')])
            ->run([
                $pgDump,
                '-h', (string) $db['host'],
                '-p', (string) $db['port'],
                '-U', (string) $db['username'],
                '-d', (string) $db['database'],
                '--no-owner', '--no-privileges',
                '-f', $file,
            ]);

        if (! $result->successful()) {
            // A half-written dump must not sit there looking like a fresh backup
            // (the dashboard's "Record mehfooz hai?" reads the newest file).
            if (is_file($file)) {
                @unlink($file);
            }
            $this->error('pg_dump failed: '.trim($result->errorOutput() ?: $result->output()));
            $this->line('If pg_dump is not on PATH, set PG_DUMP_PATH in your .env.');

            return self::FAILURE;
        }

        $size = is_file($file) ? number_format(filesize($file) / 1024, 1).' KB' : 'unknown size';
        $this->info("Backup complete ({$size}).");

        $removed = self::prune($dir, (string) $db['database'], (int) config('backup.keep_days', 30), (int) config('backup.keep_min', 7));
        if ($removed > 0) {
            $this->line("Removed {$removed} old backup(s).");
        }

        return self::SUCCESS;
    }

    /**
     * Delete this database's dumps older than $keepDays, always keeping the
     * newest $keepMin, so nightly backups never fill the disk. Returns how many
     * files were removed. $keepDays = 0 keeps everything.
     */
    public static function prune(string $dir, string $database, int $keepDays, int $keepMin = 7, ?int $now = null): int
    {
        if ($keepDays <= 0) {
            return 0;
        }

        $files = glob(rtrim($dir, '/\\').DIRECTORY_SEPARATOR.$database.'_*.sql') ?: [];
        usort($files, fn (string $a, string $b) => (int) @filemtime($b) <=> (int) @filemtime($a)); // newest first

        $cutoff = ($now ?? time()) - $keepDays * 86400;
        $removed = 0;
        foreach (array_slice($files, max(0, $keepMin)) as $file) {
            if ((int) @filemtime($file) < $cutoff && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }
}
