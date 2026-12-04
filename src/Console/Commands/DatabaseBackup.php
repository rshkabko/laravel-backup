<?php

namespace Flamix\LaravelBackup\Console\Commands;

use Flamix\LaravelBackup\FilesController;
use Flamix\LaravelBackup\TelegramController;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/** backup:database: mysqldump of the default database connection, zipped and sent to Telegram. */
class DatabaseBackup extends Command
{
    protected $signature = 'backup:database';
    protected $description = 'Run database backup and send it to telegram.';

    public function handle(FilesController $filesController, TelegramController $telegram)
    {
        $connection = config('database.connections.' . config('database.default'), []);
        $db_name = $connection['database'] ?? '';
        $db_user = $connection['username'] ?? '';
        $db_pwd = (string) ($connection['password'] ?? '');
        $db_host = $connection['host'] ?? '127.0.0.1';
        $db_port = (string) ($connection['port'] ?? 3306);

        if (!config('backup.database.enabled')) {
            $this->comment("Database backup is disabled!");
            return;
        }

        $this->comment("Start! Delete and create directory {$filesController->path()}");
        $filesController->deleteDirectory();
        $filesController->createDirectory();

        try {
            $structurePath = $filesController->path("structure_{$db_name}.sql");
            $dataPath = $filesController->path("data_{$db_name}.sql");

            $this->comment("Backuping structure...");
            $this->dump(
                ['--no-tablespaces', '--no-data', $db_name],
                $structurePath, $db_host, $db_port, $db_user, $db_pwd
            );
            $this->ensureNotEmpty($structurePath);

            $this->comment("Backuping data...");
            $this->dump(
                array_merge(['--no-tablespaces'], $this->prepareIgnoreTablesArgs($db_name), [$db_name]),
                $dataPath, $db_host, $db_port, $db_user, $db_pwd
            );
            $this->ensureNotEmpty($dataPath);

            $this->comment("Zipping...");
            $zip_path = $filesController->zipping();
            $zip_size = file_exists($zip_path) ? filesize($zip_path) : 0;
            $this->comment("Zip size: {$zip_size} bytes");
            // Only an empty zip fails: a fresh app's whole database zips to a few hundred bytes.
            if ($zip_size === 0) {
                throw new \RuntimeException("Backup zip is empty: {$zip_path}");
            }

            if (config('backup.telegram.enabled')) {
                $parts = $filesController->split($zip_path, (int) config('backup.telegram.chunk_size'));
                $total = count($parts);

                foreach ($parts as $i => $part) {
                    $this->comment("Sending to telegram (" . ($i + 1) . "/{$total})...");
                    $caption = $total > 1 ? sprintf('part %d/%d', $i + 1, $total) : null;
                    $telegram->sendFile($part, $caption);
                }

                if ($total > 1) {
                    $telegram->sendMessage("ℹ️ Backup split into {$total} parts. Restore: cat *.zip.0* > backup.zip && unzip backup.zip");
                }
            }
        } catch (\Throwable $e) {
            $msg = "❌ Database backup failed for " . config('app.name') . ": " . $e->getMessage();
            $this->error($msg);
            if (config('backup.telegram.enabled')) {
                try {
                    $telegram->sendMessage($msg);
                } catch (\Throwable $te) {
                    $this->error("Failed to notify telegram: " . $te->getMessage());
                }
            }
            throw $e;
        } finally {
            $this->comment("Finish! Clear directory!");
            $filesController->deleteDirectory();
        }
    }

    /** Runs mysqldump with stdout streamed to $output; throws on a non-zero exit. */
    private function dump(array $args, string $output, string $host, string $port, string $user, string $pwd): void
    {
        $cmd = array_merge(
            // --no-defaults, and first: a ~/.my.cnf of the system user would override MYSQL_PWD with its own password.
            ['mysqldump', '--no-defaults', '-h', $host, '-P', $port, '-u', $user],
            $args
        );

        // MYSQL_PWD, not -p: argv is visible to every user of the server in ps.
        $process = new Process($cmd, null, ['MYSQL_PWD' => $pwd]);
        $process->setTimeout(600);

        $fp = fopen($output, 'w');
        if ($fp === false) {
            throw new \RuntimeException("Cannot open file for write: {$output}");
        }
        try {
            $process->run(function ($type, $buffer) use ($fp) {
                if ($type === Process::OUT) {
                    fwrite($fp, $buffer);
                }
            });
        } finally {
            fclose($fp);
        }

        if (!$process->isSuccessful()) {
            $err = trim($process->getErrorOutput()) ?: 'unknown error';
            throw new \RuntimeException("mysqldump failed (exit {$process->getExitCode()}): {$err}");
        }
    }

    private function ensureNotEmpty(string $path): void
    {
        if (!file_exists($path) || filesize($path) === 0) {
            throw new \RuntimeException("Dump file is empty: " . basename($path));
        }
    }

    private function prepareIgnoreTablesArgs(string $db_name): array
    {
        $ignore_tables = config('backup.database.ignore', []);
        if (empty($ignore_tables)) {
            return [];
        }
        return array_map(fn($table) => "--ignore-table={$db_name}.{$table}", $ignore_tables);
    }
}
