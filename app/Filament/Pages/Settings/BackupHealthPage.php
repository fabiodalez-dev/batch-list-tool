<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Filament\Concerns\ExplainsPage;
use App\Filament\Resources\BackupDestinationResource;
use App\Jobs\RestoreFromBackupCenter;
use App\Jobs\RunBackupFromBackupCenter;
use App\Models\BackupRun;
use App\Settings\BackupSettings;
use App\Support\DisplayDate;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * RFQ §3.1.8 — Backup Center (health, archives, on-demand runs & history).
 *
 * Provides:
 *   - A read-only health summary (last backup file info, DB connectivity,
 *     backup disk free/used space with an ok/warning/danger threshold).
 *   - A list of every `.zip` archive across all configured destination disks
 *     (listBackups()), each with a gated Download link and a confirmed Delete
 *     Livewire action — both guarded against directory traversal.
 *   - On-demand "Run backup now" / "Run DB-only" / "Run files-only" header
 *     actions that record a "running" BackupRun row and queue the
 *     spatie/laravel-backup `backup:run` command that completes it.
 *   - A run-history table (last ~15 BackupRun rows).
 *   - A form to persist the retention settings from BackupSettings
 *     (keep_daily / keep_weekly / keep_monthly).
 *
 * Gated to super_admin / admin; viewers receive a 403 on mount.
 *
 * @property-read Schema $form
 */
class BackupHealthPage extends Page
{
    use ExplainsPage;

    /**
     * Form state, bound to the Filament schema via statePath('data').
     *
     * @var array<string, mixed>
     */
    public array $data = [];

    /**
     * Read-only health summary built in mount() and refreshed after each
     * action so the Blade view can display it without extra queries.
     *
     * @var array<string, mixed>
     */
    public array $health = [];

    protected string $view = 'filament.pages.settings.backup-health';

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 60;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static ?string $navigationLabel = 'Backup & Health';

    protected static ?string $title = 'Backup & health';

    protected static ?string $slug = 'settings/backup-health';

    // ─── access ─────────────────────────────────────────────────────────────

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasAnyRole(['super_admin', 'admin']);
    }

    public static function shouldRegisterNavigation(): bool
    {
        if (auth()->guest()) {
            return true; // CLI / Shield discovery
        }

        return static::canAccess();
    }

    // ─── lifecycle ──────────────────────────────────────────────────────────

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $settings = app(BackupSettings::class);

        $this->form->fill([
            'keep_daily' => $settings->keep_daily,
            'keep_weekly' => $settings->keep_weekly,
            'keep_monthly' => $settings->keep_monthly,
            'notify_emails' => array_values($settings->notify_emails),
            'notify_on_failure' => $settings->notify_on_failure,
            'notify_on_success' => $settings->notify_on_success,
        ]);

        $this->health = $this->buildHealthSummary();
    }

    // ─── schema ─────────────────────────────────────────────────────────────

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->schema([
                Section::make('Retention policy')
                    ->description('How many daily, weekly and monthly backups to keep on each destination disk.')
                    ->columns(['default' => 1, 'sm' => 3])
                    ->schema([
                        TextInput::make('keep_daily')
                            ->label('Keep daily backups')
                            ->integer()
                            ->minValue(1)
                            ->required()
                            ->suffix('days'),

                        TextInput::make('keep_weekly')
                            ->label('Keep weekly backups')
                            ->integer()
                            ->minValue(1)
                            ->required()
                            ->suffix('weeks'),

                        TextInput::make('keep_monthly')
                            ->label('Keep monthly backups')
                            ->integer()
                            ->minValue(1)
                            ->required()
                            ->suffix('months'),
                    ]),

                Section::make('Notifications')
                    ->description('Who is emailed about backups. A failed backup, a failed cleanup or a stale backup is never silent when at least one address is set here or in MAIL_BACKUP_RECIPIENT.')
                    ->columns(['default' => 1, 'sm' => 2])
                    ->schema([
                        TagsInput::make('notify_emails')
                            ->label('Email addresses')
                            ->placeholder('name@example.org')
                            ->helperText('Press Enter after each address. Empty: the address set in MAIL_BACKUP_RECIPIENT on the server.')
                            ->nestedRecursiveRules(['email'])
                            ->columnSpanFull(),

                        Toggle::make('notify_on_failure')
                            ->label('Email when a backup or cleanup fails, or no recent backup is found'),

                        Toggle::make('notify_on_success')
                            ->label('Email after every successful backup'),
                    ]),
            ]);
    }

    // ─── persistence ────────────────────────────────────────────────────────

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        $state = $this->form->getState();

        $settings = app(BackupSettings::class);
        $settings->keep_daily = (int) $state['keep_daily'];
        $settings->keep_weekly = (int) $state['keep_weekly'];
        $settings->keep_monthly = (int) $state['keep_monthly'];
        $settings->notify_emails = array_values(array_unique(array_map('trim', (array) ($state['notify_emails'] ?? []))));
        $settings->notify_on_failure = (bool) ($state['notify_on_failure'] ?? true);
        $settings->notify_on_success = (bool) ($state['notify_on_success'] ?? false);
        $settings->save();

        Notification::make()
            ->title('Backup settings saved')
            ->body('The retention policy applies from the next cleanup run, the notification settings from the next backup.')
            ->success()
            ->send();
    }

    // ─── backups list (per-disk archive listing) ──────────────────────────────

    /**
     * List every `.zip` backup archive across all configured destination disks.
     *
     * Each entry is a flat array the Blade view (and the restore action) can
     * render directly, plus the raw `disk` + `path` used to build Download /
     * Delete / Restore actions.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listBackups(): array
    {
        /** @var array<int, string> $disks */
        $disks = (array) config('backup.backup.destination.disks', ['local']);
        $appName = (string) config('backup.backup.name', config('app.name', 'laravel-backup'));

        $rows = [];

        foreach ($disks as $diskName) {
            try {
                $disk = Storage::disk($diskName);

                foreach ($disk->allFiles($appName) as $file) {
                    if (! str_ends_with(strtolower($file), '.zip')) {
                        continue;
                    }

                    $size = $disk->size($file);
                    $modified = $disk->lastModified($file);

                    $rows[] = [
                        'filename' => basename($file),
                        'disk' => $diskName,
                        'path' => $file,
                        'size' => $this->formatBytes($size),
                        'size_bytes' => $size,
                        'date' => Carbon::createFromTimestamp($modified)->format(DisplayDate::DATE_TIME),
                        'timestamp' => $modified,
                    ];
                }
            } catch (\Throwable) {
                // Skip a disk that cannot be read; the health card surfaces the error.
                continue;
            }
        }

        // Most recent first.
        usort($rows, fn (array $a, array $b) => $b['timestamp'] <=> $a['timestamp']);

        return $rows;
    }

    /**
     * Recent backup runs for the history table.
     *
     * @return Collection<int, BackupRun>
     */
    public function recentRuns(): Collection
    {
        return BackupRun::recent()->limit(15)->get();
    }

    /**
     * Delete a single `.zip` backup archive (Livewire action, confirmed in UI).
     *
     * Applies the same path-traversal guard as the download controller:
     * disk allow-list, `.zip`-only, and a basename rebuild under the backup
     * directory so a crafted path can never escape it.
     */
    public function deleteBackup(string $disk, string $path): void
    {
        abort_unless(static::canAccess(), 403);

        /** @var array<int, string> $disks */
        $disks = (array) config('backup.backup.destination.disks', ['local']);

        abort_unless(in_array($disk, $disks, true), 403, 'Invalid backup disk.');
        abort_unless(str_ends_with(strtolower($path), '.zip'), 403, 'Only .zip backups can be deleted.');
        abort_if(
            str_contains($path, '..') || str_starts_with($path, '/') || str_starts_with($path, '\\'),
            403,
            'Invalid backup path.'
        );

        $appName = (string) config('backup.backup.name', config('app.name', 'laravel-backup'));
        $safePath = trim($appName, '/') . '/' . basename($path);

        $storage = Storage::disk($disk);

        if ($storage->exists($safePath)) {
            $storage->delete($safePath);

            Notification::make()
                ->title('Backup deleted')
                ->body(basename($safePath) . ' was removed from ' . $disk . '.')
                ->success()
                ->send();
        } else {
            Notification::make()
                ->title('Backup not found')
                ->body('The selected backup no longer exists.')
                ->warning()
                ->send();
        }

        $this->health = $this->buildHealthSummary();
    }

    // ─── restore (super_admin ONLY) ──────────────────────────────────────────

    /**
     * The name of the database the application is currently connected to.
     * Used both as the value the operator must re-type to confirm a restore
     * and as the server-side comparison target.
     */
    public static function currentDatabaseName(): string
    {
        $connection = (string) config('database.default');

        return (string) config('database.connections.' . $connection . '.database', '');
    }

    /**
     * Restore row action for the backups list. super_admin ONLY — both via
     * UI visibility AND a server-side re-check inside the handler.
     */
    public function getRestoreAction(): Action
    {
        return Action::make('restore')
            ->label('Restore')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('danger')
            // UI visibility: super_admin ONLY (NOT admin).
            ->visible(fn () => (bool) auth()->user()?->hasRole('super_admin'))
            ->modalHeading('Restore database from this backup')
            ->modalDescription('This OVERWRITES the live database with the contents of the selected backup. A fresh DB safety snapshot is taken automatically before anything is overwritten. This cannot be undone.')
            ->modalSubmitActionLabel('Yes, overwrite the database')
            ->form([
                Checkbox::make('understand')
                    ->label('I understand this will OVERWRITE the live database')
                    ->accepted()
                    ->required(),

                TextInput::make('confirm_database')
                    ->label('Type the current database name to confirm')
                    ->helperText('Current database: ' . static::currentDatabaseName())
                    ->required()
                    ->autocomplete(false),
            ])
            ->action(fn (array $arguments, array $data) => $this->restoreFromBackup($arguments, $data));
    }

    /**
     * Handle a confirmed restore request.
     *
     * Defence in depth:
     *   1. server-side super_admin re-check (abort 403) — not just UI visibility;
     *   2. the typed database name must EXACTLY match the live DB name;
     *   3. the backup path is validated against traversal / disk allow-list.
     *
     * @param array<string, mixed> $arguments Row context (disk, path).
     * @param array<string, mixed> $data Submitted modal form data.
     */
    public function restoreFromBackup(array $arguments, array $data): void
    {
        // (1) Server-side guard — super_admin ONLY, regardless of UI visibility.
        abort_unless((bool) auth()->user()?->hasRole('super_admin'), 403);

        // (2) Typed-name confirmation must match the live DB name exactly.
        $typed = (string) ($data['confirm_database'] ?? '');
        $expected = static::currentDatabaseName();

        if ($typed !== $expected) {
            throw ValidationException::withMessages([
                'confirm_database' => 'The typed name does not match the current database name. Restore aborted.',
            ]);
        }

        $disk = (string) ($arguments['disk'] ?? '');
        $path = (string) ($arguments['path'] ?? '');

        // (3) Path / disk safety (same inline guard as deleteBackup()).
        /** @var array<int, string> $disks */
        $disks = config('backup.backup.destination.disks', ['local']);
        abort_unless(in_array($disk, $disks, true), 403, 'Invalid backup disk.');
        abort_unless(str_ends_with(strtolower($path), '.zip'), 403, 'Only .zip backups can be restored.');
        abort_if(
            str_contains($path, '..') || str_starts_with($path, '/') || str_starts_with($path, '\\'),
            403,
            'Invalid backup path.'
        );

        // Pass the disk + relative path (NOT a local filesystem path): the
        // restore service streams the archive off whatever disk it lives on
        // (local/ftp/sftp/s3) into a local temp file, so restoring from a
        // remote destination works too. It runs on the queue: a production
        // restore takes minutes and far more memory than a web request has.
        RestoreFromBackupCenter::dispatch($disk, $path, auth()->id());

        Notification::make()
            ->title('Restore started')
            ->body('The database is being restored from ' . basename($path) . ' in the background. It takes a few minutes; the result will appear in the notifications (bell icon). Avoid editing records until then: changes made meanwhile are overwritten.')
            ->warning()
            ->persistent()
            ->send();

        $this->health = $this->buildHealthSummary();
    }

    /**
     * What makes the backups worth having beyond "a zip exists": each item is
     * one that, missing, loses data or hides a failure without anyone noticing.
     *
     * @return list<array{ok: bool, label: string, message: string}>
     */
    public function checkSafeguards(): array
    {
        /** @var array<int, string> $disks */
        $disks = (array) config('backup.backup.destination.disks', ['local']);
        $offsite = array_values(array_filter($disks, fn (string $disk): bool => ($disk !== 'local')
            && ! in_array((string) config("filesystems.disks.{$disk}.driver"), ['local'], true)));

        $recipients = array_values(array_filter((array) config('backup.notifications.mail.to')));
        $mailer = (string) config('mail.default');
        $mailWorks = $recipients !== [] && ! in_array($mailer, ['log', 'array'], true);

        return [
            [
                'ok' => filled(config('backup.backup.password')),
                'label' => 'Archives encrypted',
                'message' => filled(config('backup.backup.password'))
                    ? 'Every file in the archive is encrypted (AES-256).'
                    : 'No backup password is set (BACKUP_ARCHIVE_PASSWORD): the archives hold the database and the .env in clear.',
            ],
            [
                'ok' => $offsite !== [],
                'label' => 'Copy off this server',
                'message' => $offsite !== []
                    ? 'Also copied to: ' . implode(', ', $offsite) . '.'
                    : 'Archives are kept only on this server: if the server or its disk is lost, the backups go with it. Add a destination on another machine.',
            ],
            [
                'ok' => $mailWorks,
                'label' => 'Failure emails',
                'message' => match (true) {
                    $recipients === [] => 'No recipient: a failed backup would be noticed only on this page. Add an address under Notifications.',
                    ! $mailWorks => "Recipients are set, but the mailer is \"{$mailer}\": no email leaves the server. Set the SMTP settings in .env.",
                    default => 'Sent to ' . implode(', ', $recipients) . '.',
                },
            ],
        ];
    }

    // ─── actions ────────────────────────────────────────────────────────────

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            // Discoverability: the host/port/credentials of FTP/SFTP/S3 backup
            // targets are configured in the separate "Backup destinations"
            // resource, not on this page. Link straight to it.
            Action::make('configureDestinations')
                ->label('Configure destinations')
                ->icon('heroicon-o-cloud-arrow-up')
                ->color('gray')
                ->url(fn (): string => BackupDestinationResource::getUrl())
                ->visible(fn (): bool => static::canAccess()
                    && BackupDestinationResource::canAccess()),

            Action::make('runBackup')
                ->label('Run backup now')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('primary')
                ->requiresConfirmation()
                ->modalHeading('Run backup now?')
                ->modalDescription('This will queue a full backup (files + database). The backup runs in the background — you can navigate away safely.')
                ->modalSubmitActionLabel('Yes, run backup')
                ->visible(fn () => static::canAccess())
                ->action(fn () => $this->queueBackup('full')),

            Action::make('runDbBackup')
                ->label('Run DB-only')
                ->icon('heroicon-o-circle-stack')
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading('Run database-only backup?')
                ->modalDescription('This will queue a backup of the database only (no files). It runs in the background.')
                ->modalSubmitActionLabel('Yes, back up the database')
                ->visible(fn () => static::canAccess())
                ->action(fn () => $this->queueBackup('db', ['--only-db' => true])),

            Action::make('runFilesBackup')
                ->label('Run files-only')
                ->icon('heroicon-o-document-duplicate')
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading('Run files-only backup?')
                ->modalDescription('This will queue a backup of the application files only (no database). It runs in the background.')
                ->modalSubmitActionLabel('Yes, back up the files')
                ->visible(fn () => static::canAccess())
                ->action(fn () => $this->queueBackup('files', ['--only-files' => true])),

            Action::make('save')
                ->label('Save settings')
                ->icon('heroicon-o-check')
                ->color('gray')
                ->action(fn () => $this->save()),
        ];
    }

    /**
     * Record a "running" BackupRun row and queue the backup that completes it.
     *
     * RunBackupFromBackupCenter runs backup:run and writes the outcome (status,
     * finish time, size, message) onto this same row.
     *
     * @param 'full'|'db'|'files' $type
     * @param array<string, mixed> $parameters
     */
    protected function queueBackup(string $type, array $parameters = []): void
    {
        abort_unless(static::canAccess(), 403);

        /** @var array<int, string> $disks */
        $disks = (array) config('backup.backup.destination.disks', ['local']);

        $run = BackupRun::create([
            'type' => $type,
            'destination_disk' => $disks[0] ?? 'local',
            'status' => 'running',
            'started_at' => now(),
            'triggered_by_user_id' => Auth::id(),
            'message' => 'Queued from Backup Center',
        ]);

        RunBackupFromBackupCenter::dispatch($run->id, $parameters);

        $label = match ($type) {
            'db' => 'Database backup queued',
            'files' => 'Files backup queued',
            default => 'Backup queued',
        };

        Notification::make()
            ->title($label)
            ->body('The backup has been dispatched to the queue. Its line in the run history shows Running until it finishes, then Success or Failed.')
            ->success()
            ->send();

        $this->health = $this->buildHealthSummary();
    }

    // ─── health summary ─────────────────────────────────────────────────────

    /**
     * Build a read-only health snapshot for the Blade view.
     * All I/O is wrapped in try/catch so a missing backup directory or an
     * unavailable DB never breaks the page render.
     *
     * @return array<string, mixed>
     */
    protected function buildHealthSummary(): array
    {
        return [
            'db' => $this->checkDbConnection(),
            'backup' => $this->checkLatestBackup(),
            'disk' => $this->checkDiskFreeSpace(),
            'safeguards' => $this->checkSafeguards(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkDbConnection(): array
    {
        try {
            DB::connection()->getPdo();

            return ['ok' => true, 'message' => 'Connected'];
        } catch (\Throwable $throwable) {
            return ['ok' => false, 'message' => $throwable->getMessage()];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function checkLatestBackup(): array
    {
        try {
            /** @var array<int, string> $disks */
            $disks = config('backup.backup.destination.disks', ['local']);
            $diskName = $disks[0] ?? 'local';

            $appName = config('backup.backup.name', config('app.name', 'laravel-backup'));
            $disk = Storage::disk($diskName);

            $files = collect($disk->allFiles($appName))
                ->filter(fn (string $f) => str_ends_with($f, '.zip'))
                ->sort()
                ->values();

            if ($files->isEmpty()) {
                return ['ok' => false, 'message' => 'No backups found', 'file' => null, 'date' => null, 'size' => null];
            }

            $latest = $files->last();
            $lastModified = $disk->lastModified($latest);
            $size = $disk->size($latest);
            // The nightly run is at 02:30: older than a day and a few hours
            // means at least one night was missed.
            $fresh = $lastModified >= now()->subHours(26)->getTimestamp();

            return [
                'ok' => $fresh,
                'message' => $fresh ? 'Backup found' : 'The latest backup is more than a day old: the nightly backup did not run or failed.',
                'file' => basename((string) $latest),
                'date' => Carbon::createFromTimestamp($lastModified)->format(DisplayDate::DATE_TIME),
                'size' => $this->formatBytes($size),
            ];
        } catch (\Throwable) {
            return ['ok' => false, 'message' => 'Could not read backup disk', 'file' => null, 'date' => null, 'size' => null];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function checkDiskFreeSpace(): array
    {
        try {
            $storagePath = storage_path();
            $free = disk_free_space($storagePath);
            $total = disk_total_space($storagePath);

            if ($free === false || $total === false) {
                return ['ok' => false, 'message' => 'Could not determine disk space'];
            }

            $percentUsed = $total > 0 ? round((1 - $free / $total) * 100, 1) : 0.0;

            // Threshold: ok < 75 %, warning 75–90 %, danger > 90 %.
            $status = match (true) {
                $percentUsed > 90 => 'danger',
                $percentUsed >= 75 => 'warning',
                default => 'ok',
            };

            return [
                'ok' => true,
                'free' => $this->formatBytes((int) $free),
                'total' => $this->formatBytes((int) $total),
                'percent_used' => $percentUsed,
                'status' => $status,
            ];
        } catch (\Throwable) {
            return ['ok' => false, 'message' => 'Could not determine disk space'];
        }
    }

    private function formatBytes(int $bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $b = (float) $bytes;

        while ($b >= 1024 && $i < count($units) - 1) {
            $b /= 1024;
            $i++;
        }

        return round($b, $precision) . ' ' . $units[$i];
    }
}
