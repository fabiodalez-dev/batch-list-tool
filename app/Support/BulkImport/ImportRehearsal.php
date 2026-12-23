<?php

declare(strict_types=1);

namespace App\Support\BulkImport;

use App\Exceptions\RowAlreadyExistsException;
use App\Models\Lookup\CustodyStatusType;
use App\Models\User;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Monolog\Handler\NullHandler;

/**
 * Runs rows through the REAL importer inside a transaction that is always
 * rolled back, so the wizard can say before the import what the import itself
 * would refuse: an unknown series, a forbidden batch, a value already taken
 * (RFQ §3.1.3). Using the importer, and not a copy of its rules, is what keeps
 * the check and the import from disagreeing.
 *
 * Rows see the ones before them, as in the import. The check stops after a
 * time budget, because it runs in a web request and holds its row locks until
 * the end; {@see self::$checked} says how far it got.
 */
final class ImportRehearsal
{
    public int $checked = 0;

    /** Rows whose record was already in the archive. */
    public int $existing = 0;

    /** Rows that name the same record as an earlier row of the file. */
    public int $repeated = 0;

    public bool $stopped = false;

    private Importer $importer;

    private Import $import;

    private int $baseLevel = 0;

    private float $deadline = 0.0;

    /** @var array<string, true> */
    private array $seen = [];

    /** @var array<string, string> */
    private readonly array $columnMap;

    /**
     * @param class-string<Importer> $importerClass
     * @param array<string, string|null> $columnMap
     * @param array<string, mixed> $options
     */
    public function __construct(
        private readonly string $importerClass,
        array $columnMap,
        private readonly array $options,
        private readonly User $user,
        private readonly float $seconds = 20.0,
    ) {
        $this->columnMap = array_filter($columnMap, static fn (?string $v): bool => $v !== null && $v !== '');
    }

    /**
     * @template T
     *
     * @param callable(self): T $callback
     * @return T
     */
    public function run(callable $callback): mixed
    {
        $connection = DB::connection();
        $outside = $connection->transactionLevel();
        $importLog = config('logging.channels.import');

        // The import log must not list rows that were never saved.
        config(['logging.channels.import' => ['driver' => 'monolog', 'handler' => NullHandler::class]]);
        Log::forgetChannel('import');
        $this->flushMemos();

        // Without autocommit a write made after the server itself ended the
        // transaction (deadlock) still waits for a COMMIT that never comes.
        $guarded = $outside === 0 && in_array($connection->getDriverName(), ['mysql', 'mariadb'], true);
        if ($guarded) {
            $connection->getPdo()->exec('SET autocommit = 0');
        }

        // Two levels: an importer that closes one savepoint too many still
        // finds the outer transaction open, so nothing can be committed.
        $connection->beginTransaction();
        $connection->beginTransaction();
        $this->baseLevel = $connection->transactionLevel();
        $this->deadline = microtime(true) + $this->seconds;

        try {
            $this->import = new Import;
            $this->import->user()->associate($this->user);
            $this->import->forceFill([
                'file_name' => 'validation',
                'file_path' => 'validation',
                'importer' => $this->importerClass,
                'total_rows' => 0,
            ])->save();
            $this->newImporter();

            return $callback($this);
        } finally {
            $connection->rollBack($outside);
            if ($guarded) {
                $connection->getPdo()->exec('ROLLBACK');
                $connection->getPdo()->exec('SET autocommit = 1');
            }
            $this->flushMemos();
            config(['logging.channels.import' => $importLog]);
            Log::forgetChannel('import');
        }
    }

    /**
     * Why the import would refuse this row, or null when it would take it (or
     * when the check has already stopped).
     *
     * @param array<string, mixed> $row keyed by spreadsheet header
     */
    public function problemWith(array $row): ?string
    {
        if ($this->stopped) {
            return null;
        }

        $connection = DB::connection();
        // A deadlock ends the transaction on the server while Laravel still
        // counts it as open: carrying on would write for real.
        if (microtime(true) >= $this->deadline || ! $connection->getPdo()->inTransaction()) {
            $this->stopped = true;

            return null;
        }

        $this->checked++;

        try {
            ($this->importer)($row);
            $record = $this->importer->getRecord();
            if ($record instanceof Model) {
                // With "skip existing" on, a match that did not throw is a
                // deleted record being restored: the import does take it.
                $this->remember($record, ! $record->wasRecentlyCreated && ! ($this->options['skip_duplicates'] ?? false));
            }

            return null;
        } catch (RowAlreadyExistsException $e) {
            $this->remember($e->record, true);
            $this->newImporter();

            return null;
        } catch (\Throwable $e) {
            // A failed row may leave state behind in the importer (an open
            // savepoint it would close on the next row): start from a new one.
            $this->newImporter();

            return match (true) {
                $e instanceof ValidationException => collect($e->errors())->flatten()->implode(' '),
                $e instanceof RowImportFailedException => $e->getMessage(),
                method_exists($this->importerClass, 'humaniseImportError') => $this->importerClass::humaniseImportError($e),
                default => $e->getMessage(),
            };
        } finally {
            $this->restoreLevel();
        }
    }

    private function newImporter(): void
    {
        $this->importer = $this->import->getImporter($this->columnMap, $this->options);
    }

    private function restoreLevel(): void
    {
        $connection = DB::connection();
        if (! $connection->getPdo()->inTransaction()) {
            $this->stopped = true;

            return;
        }
        if ($connection->transactionLevel() > $this->baseLevel) {
            $connection->rollBack($this->baseLevel);
        }
        while ($connection->transactionLevel() < $this->baseLevel) {
            $connection->beginTransaction();
        }
    }

    private function flushMemos(): void
    {
        // Ids seen during the check belong to records that no longer exist.
        EntityResolver::flushMemo();
        CustodyStatusType::flushMemo();
    }

    private function remember(Model $record, bool $existed): void
    {
        $key = $record::class . ':' . $record->getKey();
        if (isset($this->seen[$key])) {
            $this->repeated++;
        } elseif ($existed) {
            $this->existing++;
        }
        $this->seen[$key] = true;
    }
}
