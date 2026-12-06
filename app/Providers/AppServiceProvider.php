<?php

namespace App\Providers;

use App\Models\BackupDestination;
use App\Models\Document;
use App\Models\User;
use App\Observers\BackupDestinationObserver;
use App\Observers\DocumentObserver;
use App\Policies\AuditPolicy;
use App\Settings\AuditSettings;
use App\Settings\BackupSettings;
use App\Support\BackupDestinations;
use App\Support\BackupRetention;
use App\Support\RoleLabels;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\DetachBulkAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\FileUpload;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Telescope\TelescopeServiceProvider;
use OwenIt\Auditing\Models\Audit;
use Spatie\Backup\Config\Config as BackupConfig;
use Spatie\Backup\Notifications\Notifications\BackupHasFailedNotification;
use Spatie\Backup\Notifications\Notifications\BackupWasSuccessfulNotification;
use Spatie\Backup\Notifications\Notifications\CleanupHasFailedNotification;
use Spatie\Backup\Notifications\Notifications\CleanupWasSuccessfulNotification;
use Spatie\Backup\Notifications\Notifications\HealthyBackupWasFoundNotification;
use Spatie\Backup\Notifications\Notifications\UnhealthyBackupWasFoundNotification;
use Spatie\Health\Checks\Checks\BackupsCheck;
use Spatie\Health\Checks\Checks\DatabaseCheck;
use Spatie\Health\Checks\Checks\ScheduleCheck;
use Spatie\Health\Checks\Checks\UsedDiskSpaceCheck;
use Spatie\Health\Facades\Health;
use Spatie\Permission\Models\Role;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Rows per page offered by every table, and the only values the
     * Preferences page lets a user choose.
     *
     * @var list<int>
     */
    public const array TABLE_PAGE_SIZES = [10, 25, 50, 100];

    /**
     * Guard so the pre-migrate safety backup runs at most once per process,
     * even if MigrationsStarted fires for several migration batches.
     */
    protected static bool $preMigrateBackupAttempted = false;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Telescope is a require-dev package; only register its provider
        // when the class is actually autoloadable (i.e. NOT in production
        // where `composer install --no-dev` ships without Telescope).
        if ($this->app->environment('local') && class_exists(TelescopeServiceProvider::class)) {
            $this->app->register(\App\Providers\TelescopeServiceProvider::class);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Document::observe(DocumentObserver::class);

        $this->protectBuiltInRoles();

        // Security baseline §5: at least 12 characters with upper case, lower
        // case and a digit. Password::default() is what Fortify, Filament's
        // profile and reset pages and the user form all validate against, so
        // the policy lives here once. It applies when a password is set, never
        // to existing ones.
        Password::defaults(fn () => Password::min(12)->mixedCase()->numbers());

        // A relation read in a loop without being eager-loaded is one query per
        // row: on a 26,000-document list that is the difference between one
        // query and thousands. Outside production it throws, so the suite and
        // local use catch it the day it is written; in production a missed
        // case still works — slower — rather than breaking a page.
        Model::preventLazyLoading(! $this->app->isProduction());

        // Apply each user's preferred_page_size as the default pagination page
        // option for every Filament table. The closure runs at table-render time
        // (after the request is bootstrapped), so auth() is available.
        // Wrapped defensively: a null/invalid value must never break a page.
        // Filament loads every selected record into memory at once unless told
        // to chunk. Selecting "all" on 7,000 boxes or ~26,000 documents and
        // pressing Delete hydrated every model in a single request on a shared
        // host. Chunked, the selection streams through a LazyCollection.
        //
        // Only the built-in actions: their callbacks accept a LazyCollection.
        // Our own bulk actions call modelKeys() or type-hint Collection, and a
        // blanket BulkAction::configureUsing() would break them with a
        // TypeError on the first click.
        // A FileUpload's state is client-controlled: without this, Filament
        // signs a temporary URL (or deletes, or saves) for ANY path a user
        // writes into it, including backup archives and other repositories'
        // attachments under storage/app/private (security audit 2026-12-02,
        // high). With it, a string path is honoured only when it is the
        // record's own stored value or a component allows it explicitly.
        // SpatieMediaLibraryFileUpload turns it off again in its own setUp(),
        // which runs after this: its state is media UUIDs, not paths.
        FileUpload::configureUsing(fn (FileUpload $upload) => $upload->preventFilePathTampering());

        foreach ([DeleteBulkAction::class, RestoreBulkAction::class, ForceDeleteBulkAction::class, DetachBulkAction::class] as $bulkAction) {
            $bulkAction::configureUsing(fn (BulkAction $action) => $action->chunkSelectedRecords(250));
        }

        Table::configureUsing(function (Table $table): void {
            // One set of page sizes everywhere, equal to the choices on the
            // Preferences page. Filament's own default is [5, 10, 25, 50], so a
            // user who picked 100 got 100 rows with no "100" in the menu, and
            // the reports offered [25, 50, 100, 'all'], so a user who picked 10
            // could not get back to it. No 'all': with the client's ~26,000
            // documents, one click rendered the whole table in a single PHP
            // request on a shared host. Everything is still one export away.
            $table->paginationPageOptions(self::TABLE_PAGE_SIZES);

            try {
                $size = auth()->user()?->preferred_page_size;
                if ($size && is_int($size) && $size > 0) {
                    $table->defaultPaginationPageOption($size);
                }
            } catch (\Throwable) {
                // Never let a missing preference crash a page.
            }

            // Bug #5 — Filament v5.6.5: the column-manager "Apply" button (dropdown
            // variant) runs `applyTableColumnManager` but never closes the panel,
            // so the dropdown stays open after Apply. The modal variant already
            // appends `close()`; mirror that here for the dropdown path.
            $table->columnManagerApplyAction(
                fn (Action $action): Action => $action
                    ->alpineClickHandler('applyTableColumnManager(); close()')
            );

            // Bug #14 — the client prefers filters laid out side by side (wrapped)
            // rather than stacked one under the other. Default every table's filter
            // form to 2 columns; resources that set their own filtersFormColumns()
            // (e.g. DocumentResource → 3) still win, since table() runs after this.
            $table->filtersFormColumns(2);

            // Client 2026-10-28: "Authorities Filter hidden when few entries
            // shown — if all filters are like the documents one I think it's
            // less clunky." Filament's dropdown hangs off the table and was
            // cut off under a short list; every table now opens its filters
            // in the side panel the Documents and Boxes lists use.
            $table->filtersLayout(FiltersLayout::Modal)
                ->filtersTriggerAction(fn (Action $action): Action => $action->slideOver());
        });

        // The audit listeners for login, logout, failed logins, lockouts and
        // password resets (LogAuthenticationEvent) and the backup history
        // (RecordBackupRun) are registered by Laravel's listener discovery, from
        // the event type of each handle* method — like LogImpersonation and
        // LogTwoFactorChange. They used to be registered here as well, so every
        // one of them ran twice: two "login" rows per sign-in in the audit trail,
        // two rows per backup run.

        $this->configureBackupNotifications();

        // The retention saved on the Backup & Health page (BackupSettings) is
        // what backup:clean must apply. spatie injects its Config object into
        // the cleanup command and strategy, so the stored values are folded in
        // whenever that object is built; config/backup.php stays the fallback.
        $this->app->extend(
            BackupConfig::class,
            static fn (BackupConfig $config): BackupConfig => BackupRetention::withStoredRetention($config),
        );

        // Mirror AuditSettings::enabled at runtime so that toggling the Audit
        // settings page actually stops new audit rows being written.
        //
        // owen-it/laravel-auditing only checks config('audit.enabled') at model
        // boot (to decide whether to register the observer). After boot, the
        // runtime on/off switch is Audit::$auditingGloballyDisabled. We set
        // both so that:
        //   - Fresh boots with auditing off never register the observer.
        //   - Long-running processes (Octane, queue workers) honour the setting
        //     without needing a restart.
        //
        // Wrapped in a defensive try/catch: during early boot or fresh installs
        // the settings table may not yet exist. In that case we leave both
        // values at their defaults rather than crashing the entire request.
        try {
            $auditEnabled = app(AuditSettings::class)->enabled;
            config(['audit.enabled' => $auditEnabled]);
            Audit::$auditingGloballyDisabled = ! $auditEnabled;
        } catch (\Throwable) {
            // Settings table unavailable (migration not yet run, test isolation,
            // etc.) — fall back to the defaults in config/audit.php.
        }

        // Laravel Pulse dashboard access: restrict /pulse to super_admin and admin
        // roles only. Pulse's PulseServiceProvider checks Gate::check('viewPulse')
        // on its dashboard route.
        Gate::define('viewPulse', fn (?User $user): bool => $user instanceof User && $user->hasAnyRole(['super_admin', 'admin']));

        // The Audit model lives in the vendor namespace, so policy discovery
        // never finds App\Policies\AuditPolicy: bind it explicitly, or the
        // view_any_audit / view_audit permissions gate nothing.
        Gate::policy(Audit::class, AuditPolicy::class);

        $this->registerHealthChecks();

        // DB safeguard (Task 8): take an automatic DB-only safety backup the
        // moment a real (non-sqlite) migration run begins, so any destructive
        // schema change (migrate:fresh / migrate:refresh / migrate:rollback,
        // or even a plain migrate) is recoverable. The test suite runs against
        // SQLite :memory:, so this never fires in CI.
        Event::listen(MigrationsStarted::class, function (): void {
            $this->runPreMigrateSafetyBackup();
        });

        // Register user-defined backup destinations (DB-backed) as runtime
        // filesystem disks and wire them into spatie/laravel-backup's disk list.
        // Self-guards on the backup_destinations table, so it is safe to call
        // here even on a fresh install before migrations have run.
        BackupDestinations::register();

        // Single-default invariant for backup destinations. Registered here
        // (re-runs on every app refresh, including per-test rebuilds) rather
        // than in the model's booted() closure, which would bind to a stale
        // event dispatcher across tests.
        BackupDestination::observe(BackupDestinationObserver::class);
    }

    /**
     * Decide whether a pre-migrate safety backup should run.
     *
     * Pure decision logic (no side effects) so it can be unit-tested directly.
     * Returns false when:
     *   - the explicit escape hatch BACKUP_SKIP_PRE_MIGRATE is truthy, or
     *   - we are running the automated test suite (tests use SQLite :memory:
     *     and must never trigger spatie/laravel-backup), or
     *   - the default DB connection driver is sqlite (local/dev throwaway DB —
     *     nothing worth snapshotting, and spatie can't mysqldump it anyway).
     *
     * Returns true for every real driver (mysql, mariadb, pgsql, …) so any
     * destructive migration on a connection holding real data is preceded by
     * a recoverable snapshot.
     */
    public static function shouldRunPreMigrateBackup(?string $driver, bool $runningTests, bool $skipFlag): bool
    {
        if ($skipFlag) {
            return false;
        }

        if ($runningTests) {
            return false;
        }

        return $driver !== null && $driver !== 'sqlite';
    }

    /**
     * Wire spatie/laravel-backup mail notifications from BackupSettings.
     *
     * Sets the recipient list (config('backup.notifications.mail.to')) from the
     * admin-configured BackupSettings::notify_emails. Honours the per-event
     * toggles notify_on_success / notify_on_failure by adjusting the per-event
     * notification channel map (config('backup.notifications.notifications')):
     * a disabled event gets its channels cleared so spatie sends nothing for it.
     *
     * Wrapped defensively: on a fresh install (settings table not yet migrated)
     * we leave the config/backup.php defaults untouched rather than crash boot.
     */
    protected function configureBackupNotifications(): void
    {
        try {
            $settings = app(BackupSettings::class);

            $recipients = array_values(array_filter(
                $settings->notify_emails,
                static fn ($email): bool => is_string($email) && $email !== '',
            ));

            // An empty list in the settings (the default) keeps the address
            // config/backup.php reads from MAIL_BACKUP_RECIPIENT: overwriting it
            // with [] left every backup failure without a recipient.
            if ($recipients !== []) {
                config(['backup.notifications.mail.to' => $recipients]);
            }

            // Per-event toggles: clear the channel list for any event the admin
            // has switched off so spatie skips sending that notification.
            $map = (array) config('backup.notifications.notifications', []);

            $successNotifications = [
                BackupWasSuccessfulNotification::class,
                CleanupWasSuccessfulNotification::class,
                HealthyBackupWasFoundNotification::class,
            ];
            $failureNotifications = [
                BackupHasFailedNotification::class,
                CleanupHasFailedNotification::class,
                UnhealthyBackupWasFoundNotification::class,
            ];

            if (! $settings->notify_on_success) {
                foreach ($successNotifications as $notification) {
                    if (array_key_exists($notification, $map)) {
                        $map[$notification] = [];
                    }
                }
            }

            if (! $settings->notify_on_failure) {
                foreach ($failureNotifications as $notification) {
                    if (array_key_exists($notification, $map)) {
                        $map[$notification] = [];
                    }
                }
            }

            config(['backup.notifications.notifications' => $map]);
        } catch (\Throwable) {
            // Settings table unavailable (fresh install / test isolation) —
            // fall back to the config/backup.php defaults.
        }
    }

    /**
     * Take a DB-only safety backup before migrations proceed on a real DB.
     *
     * Wrapped defensively: a fresh install may not have a usable
     * spatie/laravel-backup setup yet (no schema, no config), and a backup
     * failure must never block the very first `migrate` of a new deployment.
     * We log loudly and continue instead.
     */
    protected function runPreMigrateSafetyBackup(): void
    {
        if (self::$preMigrateBackupAttempted) {
            return;
        }
        self::$preMigrateBackupAttempted = true;

        $driver = DB::connection()->getDriverName();
        $skipFlag = (bool) config('backup.skip_pre_migrate', false);

        if (! self::shouldRunPreMigrateBackup($driver, $this->app->runningUnitTests(), $skipFlag)) {
            return;
        }

        try {
            Log::info('Pre-migrate safety backup: taking DB-only snapshot before migrations run.', [
                'driver' => $driver,
            ]);
            // Local only, like the pre-restore snapshot: a deploy must not wait
            // on (or fail because of) a remote destination.
            $exitCode = Artisan::call('backup:run', ['--only-db' => true, '--only-to-disk' => 'local']);

            if ($exitCode !== 0) {
                Log::warning('Pre-migrate safety backup failed; continuing with migrations.', [
                    'driver' => $driver,
                    'exit_code' => $exitCode,
                    'output' => Str::limit(trim(Artisan::output()), 500),
                ]);
            }
        } catch (\Throwable $throwable) {
            // Do NOT block migrations on a backup failure (e.g. first-time
            // setup before spatie is usable). Log clearly so it is visible.
            Log::warning('Pre-migrate safety backup failed; continuing with migrations.', [
                'driver' => $driver,
                'error' => $throwable->getMessage(),
            ]);
        }
    }

    protected function registerHealthChecks(): void
    {
        // The local-disk path where spatie/laravel-backup stores its zip archives.
        // `config('backup.backup.name')` resolves to APP_NAME by default, and the
        // 'local' filesystem disk roots at storage/app/private — so backups land
        // under storage/app/private/<APP_NAME>/.
        $backupName = (string) config('backup.backup.name', 'laravel-backup');
        $backupPath = storage_path('app/private/' . $backupName);

        Health::checks([
            DatabaseCheck::new(),
            UsedDiskSpaceCheck::new()
                ->warnWhenUsedSpaceIsAbovePercentage(80)
                ->failWhenUsedSpaceIsAbovePercentage(95),
            ScheduleCheck::new(),
            // locatedAt() takes a glob, not a folder: given the bare folder,
            // the check globbed the folder itself, treated it as a file and
            // threw "does not exist" every five minutes since June.
            BackupsCheck::new()
                ->locatedAt($backupPath . '/*.zip')
                ->youngestBackShouldHaveBeenMadeBefore(now()->subDays(2)),
        ]);
    }

    /**
     * Register the application health checks exposed via /health.
     *
     * Four standard checks for NAF IT monitoring / uptime probes (RFQ-2026-06 §3.4.1):
     *   - Database connectivity
     *   - Used disk space (warn 80%, fail 95%)
     *   - Laravel schedule running (verifies `schedule:run` cron is firing)
     *   - Recent backup present (younger than 2 days) under the local-disk
     *     spatie/laravel-backup destination
     */
    /**
     * The four application roles are referenced by name in code (the Shield
     * super_admin bypass, canAccessPanel(), the repository scopes, the user
     * form), so their names are fixed. Whoever holds update_role could
     * otherwise rename super_admin away and their own role to super_admin
     * in the role editor (security audit 2026-11-13). Roles made in the role
     * editor can still be renamed and deleted.
     */
    private function protectBuiltInRoles(): void
    {
        $builtIn = array_keys(RoleLabels::MAP);

        Role::updating(function (Role $role) use ($builtIn): void {
            if (! $role->isDirty('name')) {
                return;
            }

            if (in_array($role->getOriginal('name'), $builtIn, true) || in_array($role->name, $builtIn, true)) {
                throw ValidationException::withMessages([
                    'data.name' => __('The built-in roles (:roles) cannot be renamed, and no role can take one of their names.', ['roles' => implode(', ', $builtIn)]),
                ]);
            }
        });

        Role::deleting(function (Role $role) use ($builtIn): void {
            if (in_array($role->name, $builtIn, true)) {
                throw ValidationException::withMessages([
                    'name' => __('The built-in role :role cannot be deleted.', ['role' => $role->name]),
                ]);
            }
        });
    }
}
