<?php

declare(strict_types=1);

namespace App\Actions\Backup;

use App\Models\BackupRun;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

/**
 * Guarded database restore from a spatie/laravel-backup archive.
 *
 * THE MOST DANGEROUS OPERATION IN THE APPLICATION — it overwrites the live
 * database. The flow is deliberately ordered:
 *
 *   STEP A — take a pre-restore SAFETY SNAPSHOT (backup:run --only-db).
 *            If it fails, ABORT before touching the database.
 *   STEP B — extract the .sql dump from db-dumps/ inside the zip.
 *   STEP C — import the dump into the default connection (mysql CLI, or
 *            statement-by-statement PDO fallback), keeping backup_runs as it is
 *            now, then empty the runtime tables (queue, cache, sessions).
 *   STEP D — record a BackupRun row describing the outcome.
 *
 * The safety snapshot is intentionally isolated in {@see safetySnapshot()} so
 * tests can subclass and override it to prove that the import (STEP C) is only
 * reached AFTER the snapshot returns successfully.
 */
class RestoreDatabase
{
    /**
     * Restore the database from the SQL dump contained in the given backup zip.
     *
     * @param string $disk The backup destination disk key the zip lives on
     *                     (recorded for provenance; the zip is read by path).
     * @param string $zipPath Absolute filesystem path to the backup .zip.
     * @param int|null $userId The user who triggered the restore (nullable).
     *
     * @throws RuntimeException on any failure (snapshot, extraction or import).
     */
    public function restore(string $disk, string $zipPath, ?int $userId): BackupRun
    {
        // STEP A — pre-restore safety snapshot. Must run (and succeed) FIRST.
        // If this throws, we never reach the extraction/import below and the
        // live database is left untouched.
        $this->safetySnapshot();

        $sqlPath = null;
        $localZip = null;

        try {
            // STEP A2 — materialise the archive on the LOCAL filesystem. The
            // caller passes a disk key + disk-relative path; for a remote disk
            // (ftp/sftp/s3) we stream it down to a temp file first. For a local
            // disk this is a cheap copy. $localZip is cleaned up in finally.
            $localZip = $this->materialiseArchive($disk, $zipPath);

            // STEP A3 — only an archive a backup run of this installation
            // produced. A destination disk can be one an admin defined and
            // runs, so whatever it returns is untrusted until its hash matches
            // a recorded run (security audit 2026-12-02).
            $this->assertArchiveProducedHere($localZip);

            // STEP B — extract the .sql dump from db-dumps/ inside the zip.
            $sqlPath = $this->extractSqlDump($localZip);

            // STEP C — import the dump into the default connection. The dump
            // carries backup_runs as it was when it was taken; the history (and
            // with it every fingerprint that makes a newer archive, the safety
            // snapshot included, restorable) is put back as it is now.
            $this->keepingRunHistory(fn () => $this->importDump($sqlPath));

            // STEP C2 — drop the runtime state the dump brought back with it.
            $this->clearRuntimeState();

            // STEP D — record success.
            return BackupRun::create([
                'type' => 'restore',
                'destination_disk' => $disk,
                'status' => 'success',
                'started_at' => now(),
                'finished_at' => now(),
                'triggered_by_user_id' => $userId,
                'message' => 'Restored database from ' . basename($zipPath),
            ]);
        } catch (Throwable $throwable) {
            // STEP D — record failure, then re-throw so the caller can surface it.
            // After an import that stopped halfway the table may be unusable:
            // the original error is the one that matters.
            try {
                BackupRun::create([
                    'type' => 'restore',
                    'destination_disk' => $disk,
                    'status' => 'failed',
                    'started_at' => now(),
                    'finished_at' => now(),
                    'triggered_by_user_id' => $userId,
                    'message' => 'Restore failed: ' . $throwable->getMessage(),
                ]);
            } catch (Throwable) {
                // Nothing more to record.
            }

            throw $throwable instanceof RuntimeException
                ? $throwable
                : new RuntimeException('Restore failed: ' . $throwable->getMessage(), 0, $throwable);
        } finally {
            // Always clean up the extracted dump. The path is one we created via
            // tempnam() under sys_get_temp_dir(); re-assert that confinement
            // before unlinking so this can never be coerced into touching a file
            // outside the system temp directory.
            if ($sqlPath !== null) {
                $this->safelyDeleteTempFile($sqlPath);
            }

            if ($localZip !== null) {
                $this->safelyDeleteTempFile($localZip);
            }
        }
    }

    /**
     * Pick the sandbox option out of the client's `--help` text.
     */
    public static function sandboxOptionFromHelp(string $text): ?string
    {
        // Only MariaDB's --sandbox refuses every client command that reaches
        // the host (\! shell, \. source, tee). MySQL's --skip-system-command
        // leaves tee and source working, so a MySQL client is not used.
        return preg_match('/^\s*--sandbox\b/m', $text) === 1 ? '--sandbox' : null;
    }

    /**
     * Stream the backup archive off its destination disk into a LOCAL temp file
     * and return the local path. Works for any driver (local/ftp/sftp/s3): the
     * read goes through Storage::disk($disk), not the local filesystem, so a
     * remote backup can be restored too.
     *
     * @throws RuntimeException if the archive cannot be read.
     */
    protected function materialiseArchive(string $disk, string $relativePath): string
    {
        $storage = Storage::disk($disk);

        if (! $storage->exists($relativePath)) {
            throw new RuntimeException('Backup archive not found on disk "' . $disk . '": ' . $relativePath);
        }

        $stream = $storage->readStream($relativePath);

        if ($stream === null) {
            throw new RuntimeException('Could not open backup archive for reading: ' . $relativePath);
        }

        $localPath = $this->makeTempFile('bl-restore-zip-', '.zip');
        $out = fopen($localPath, 'wb');

        if ($out === false) {
            fclose($stream);

            throw new RuntimeException('Could not open a local temp file for the backup archive.');
        }

        try {
            stream_copy_to_stream($stream, $out);
        } finally {
            fclose($stream);
            fclose($out);
        }

        return $localPath;
    }

    /**
     * Create a uniquely-named temp file carrying the given extension, returning
     * its path.
     *
     * tempnam() atomically creates a file WITHOUT the extension (e.g.
     * /tmp/bl-restore-AbC12); appending '.sql' to that string yields a path to
     * a DIFFERENT, non-existent file and orphans the bare tempnam file. We
     * instead rename the file tempnam() actually created onto the
     * extension-bearing path, so exactly one temp file exists and it is the one
     * the caller (and safelyDeleteTempFile) operates on. Stays inside
     * sys_get_temp_dir() so the cleanup confinement still holds.
     *
     * @throws RuntimeException if tempnam() fails or the rename fails.
     */
    protected function makeTempFile(string $prefix, string $extension): string
    {
        $base = tempnam(sys_get_temp_dir(), $prefix);

        if ($base === false) {
            throw new RuntimeException('Could not create a temporary file for the restore.');
        }

        $withExt = $base . $extension;

        // rename() moves the actually-created temp file onto the extensioned
        // path (same directory), leaving no orphan. If it fails, clean up the
        // bare file and abort.
        if (! @rename($base, $withExt)) {
            // $base is the tempnam() path under sys_get_temp_dir(); not user input.
            // nosemgrep: php.lang.security.unlink-use.unlink-use
            @unlink($base);

            throw new RuntimeException('Could not prepare a temporary file for the restore.');
        }

        return $withExt;
    }

    /**
     * Delete a temporary file, but only if it really resolves to a location
     * under the system temp directory (defence-in-depth on the cleanup path).
     */
    protected function safelyDeleteTempFile(string $path): void
    {
        $real = realpath($path);
        $tmpReal = realpath(sys_get_temp_dir());

        if ($real === false || $tmpReal === false) {
            return;
        }

        if (! str_starts_with($real, rtrim($tmpReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
            return;
        }

        // Reconstruct the path from the confined temp dir + the basename only,
        // so the value passed to unlink() can never be an attacker-influenced
        // path that escapes the temp directory (defence-in-depth; the prefix
        // check above already guarantees containment).
        $safe = rtrim($tmpReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . basename($real);

        if (is_file($safe)) {
            // $safe is rebuilt from realpath(sys_get_temp_dir()) + basename();
            // it cannot escape the system temp directory.
            // nosemgrep: php.lang.security.unlink-use.unlink-use
            @unlink($safe);
        }
    }

    /**
     * STEP A — take a fresh DB-only backup BEFORE overwriting anything.
     *
     * Isolated in its own protected method (a) so the ordering guarantee is
     * easy to reason about and (b) so tests can override it to throw and assert
     * that no import happens afterwards.
     *
     * @throws RuntimeException if the snapshot command exits non-zero.
     */
    protected function safetySnapshot(): void
    {
        // Local only: an unreachable remote destination must not block a
        // restore, and the snapshot is needed here, on this server.
        $exitCode = Artisan::call('backup:run', ['--only-db' => true, '--only-to-disk' => 'local']);

        if ($exitCode !== 0) {
            // ABORT: do NOT touch the database when the safety net failed.
            throw new RuntimeException(
                'Pre-restore safety snapshot failed (exit code ' . $exitCode . '); restore aborted.'
            );
        }

        BackupRun::create([
            'type' => 'db',
            'status' => 'success',
            'started_at' => now(),
            'finished_at' => now(),
            'message' => 'pre-restore safety snapshot',
        ]);
    }

    /**
     * STEP B — extract the first .sql dump found under db-dumps/ in the zip to
     * a temporary file, returning its absolute path.
     *
     * @throws RuntimeException if the zip cannot be opened or contains no dump.
     */
    protected function extractSqlDump(string $zipPath): string
    {
        if (! is_file($zipPath)) {
            throw new RuntimeException('Backup archive not found: ' . $zipPath);
        }

        $zip = new ZipArchive;

        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Could not open backup archive: ' . $zipPath);
        }

        try {
            $entry = null;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);

                if (str_starts_with($name, 'db-dumps/') && str_ends_with(strtolower($name), '.sql')) {
                    $entry = $name;
                    break;
                }
            }

            if ($entry === null) {
                throw new RuntimeException('No SQL dump found under db-dumps/ in the archive.');
            }

            // Archives are AES-256 encrypted when BACKUP_ARCHIVE_PASSWORD is
            // set; an unencrypted archive ignores the password.
            $password = config('backup.backup.password');

            if (is_string($password) && $password !== '') {
                // With a password configured every archive this installation
                // makes is encrypted: a plain entry was not made here.
                if ((int) ($zip->statName($entry)['encryption_method'] ?? ZipArchive::EM_NONE) === ZipArchive::EM_NONE) {
                    throw new RuntimeException('The SQL dump in this archive is not encrypted although a backup password is configured, so it is not restored.');
                }

                $zip->setPassword($password);
            }

            // Streamed to disk: the dump is hundreds of MB and the web request
            // runs under a much smaller memory limit than that.
            $in = $zip->getStream($entry);

            if ($in === false) {
                throw new RuntimeException('Could not read SQL dump from the archive (wrong backup password?): ' . $entry);
            }

            $sqlPath = $this->makeTempFile('bl-restore-', '.sql');
            $out = fopen($sqlPath, 'wb');

            try {
                $copied = $out === false ? false : stream_copy_to_stream($in, $out);
            } finally {
                fclose($in);

                if ($out !== false) {
                    fclose($out);
                }
            }

            if ($copied === false || ($zip->statName($entry)['size'] ?? -1) !== $copied) {
                throw new RuntimeException('Could not extract the SQL dump from the archive (wrong backup password?): ' . $entry);
            }

            return $sqlPath;
        } finally {
            $zip->close();
        }
    }

    /**
     * Refuse an archive whose SHA-256 no backup run recorded. The hash is of
     * the local copy just materialised, i.e. of exactly the bytes that will be
     * extracted and imported.
     *
     * @throws RuntimeException if no backup run produced this archive.
     */
    protected function assertArchiveProducedHere(string $localZip): void
    {
        $hash = is_file($localZip) ? hash_file('sha256', $localZip) : false;

        // Any successful run that produced this exact archive: the nightly
        // backup ("backup") and the ones started from the Backup & Health page
        // ("full", "db", "files") alike.
        $known = is_string($hash) && BackupRun::query()
            ->where('status', 'success')
            ->where('archive_sha256', $hash)
            ->exists();

        if (! $known) {
            throw new RuntimeException(
                'This archive was not produced by a backup of this installation, so it is not restored. '
                . 'Only archives made after the backup fingerprint was introduced can be restored: run a new backup first.'
            );
        }
    }

    /**
     * STEP C — import the SQL dump into the default database connection.
     *
     * Prefers the `mysql` CLI (shell-escaped credentials) when available and
     * able to run sandboxed, which handles large dumps and multi-statement SQL
     * natively; otherwise falls back to DB::unprepared() with the dump
     * contents.
     *
     * @throws RuntimeException if the import fails.
     */
    protected function importDump(string $sqlPath): void
    {
        $connection = config('database.default');
        $config = config('database.connections.' . $connection, []);
        $driver = $config['driver'] ?? null;

        // The mysql client runs its own commands found in the dump, `\!` (a
        // shell command on this host) among them. It is used only when it can
        // be told to refuse them; otherwise the dump goes through PDO, where
        // such a line is just an SQL error (security audit 2026-11-13).
        if (in_array($driver, ['mysql', 'mariadb'], true) && $this->mysqlClientAvailable() && $this->clientSandboxOption() !== null) {
            $this->importViaMysqlClient($sqlPath, $config);

            return;
        }

        $this->importViaPdo($sqlPath);
    }

    /**
     * Run the dump statement by statement. A production dump is hundreds of MB:
     * read whole it would exceed both PHP's memory and the server's
     * max_allowed_packet. mysqldump ends every statement with ";" at the end of
     * a line and escapes line breaks inside values, so a line ending in ";"
     * closes a statement.
     */
    protected function importViaPdo(string $sqlPath): void
    {
        $in = fopen($sqlPath, 'rb');

        if ($in === false) {
            throw new RuntimeException('Could not read the extracted SQL dump for import.');
        }

        try {
            $statement = '';

            while (($line = fgets($in)) !== false) {
                $statement .= $line;

                if (str_ends_with(rtrim($line), ';')) {
                    DB::unprepared($statement);
                    $statement = '';
                }
            }

            if (trim($statement) !== '') {
                DB::unprepared($statement);
            }
        } finally {
            fclose($in);
        }
    }

    /**
     * Empty the tables that hold runtime state, not records: as they were when
     * the dump was taken they are wrong now. Jobs that were waiting then would
     * run a second time, sessions closed since then (a logout, a password
     * change) would be valid again, and cached values would be stale. Everyone
     * signs in again after a restore.
     */
    protected function clearRuntimeState(): void
    {
        foreach (['jobs', 'job_batches', 'cache', 'cache_locks', 'sessions'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }
    }

    /**
     * Run the import, then put backup_runs back as it was before it.
     *
     * backup_runs is the record of what happened on this installation: which
     * archives exist and their fingerprints. Rolled back to the dump's copy,
     * every archive made after that dump (the safety snapshot just taken among
     * them) would be refused as unknown.
     *
     * @param callable(): void $import
     */
    protected function keepingRunHistory(callable $import): void
    {
        $rows = DB::table('backup_runs')->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)
            ->all();

        try {
            $import();
        } finally {
            DB::transaction(function () use ($rows): void {
                DB::table('backup_runs')->delete();

                foreach (array_chunk($rows, 200) as $chunk) {
                    DB::table('backup_runs')->insert($chunk);
                }
            });
        }
    }

    /**
     * Run the dump through the `mysql` command-line client with shell-escaped
     * credentials, host, port and database name.
     *
     * @param array<string, mixed> $config
     *
     * @throws RuntimeException if the client exits non-zero.
     */
    protected function importViaMysqlClient(string $sqlPath, array $config): void
    {
        $host = (string) ($config['host'] ?? '127.0.0.1');
        $port = (string) ($config['port'] ?? '3306');
        $database = (string) ($config['database'] ?? '');
        $username = (string) ($config['username'] ?? '');
        $password = (string) ($config['password'] ?? '');

        $binary = (new ExecutableFinder)->find('mysql', 'mysql');

        // Argument ARRAY (no shell): host/port/user/db are discrete argv entries
        // and can never be interpreted as shell syntax — there is no command
        // string to inject into. The dump is streamed via stdin; the password
        // goes through MYSQL_PWD so it never appears on the command line / `ps`.
        $command = [
            $binary,
            (string) $this->clientSandboxOption(),
            '--host=' . $host,
            '--port=' . $port,
            '--user=' . $username,
            $database,
        ];

        // Streamed from the file: the dump is never held in PHP's memory.
        $sql = fopen($sqlPath, 'rb');

        if ($sql === false) {
            throw new RuntimeException('Could not read the extracted SQL dump for import.');
        }

        $process = new Process(
            $command,
            null,
            $password !== '' ? ['MYSQL_PWD' => $password] : null,
            $sql,
            3600.0
        );

        try {
            $process->run();
        } finally {
            fclose($sql);
        }

        if (! $process->isSuccessful()) {
            throw new RuntimeException(
                'mysql client import failed (exit code ' . $process->getExitCode() . '): '
                . trim($process->getErrorOutput())
            );
        }
    }

    /**
     * The client option that stops the `mysql` client from running its own
     * commands that reach outside the database (`\!` shell, `\.` source,
     * tee), or null when the installed client has none. Only MariaDB's
     * `--sandbox` (10.5.25+) covers all three.
     */
    protected function clientSandboxOption(): ?string
    {
        $binary = (new ExecutableFinder)->find('mysql');

        if ($binary === null) {
            return null;
        }

        $help = new Process([$binary, '--help'], null, null, null, 15.0);
        $help->run();

        return self::sandboxOptionFromHelp($help->getOutput());
    }

    /**
     * Whether a `mysql` client binary is available on the PATH.
     */
    protected function mysqlClientAvailable(): bool
    {
        return (new ExecutableFinder)->find('mysql') !== null;
    }
}
