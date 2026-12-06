<?php

declare(strict_types=1);

use App\Actions\Backup\RestoreDatabase;
use App\Filament\Pages\Settings\BackupHealthPage;
use App\Filament\Resources\BackupDestinationResource;
use App\Jobs\RestoreFromBackupCenter;
use App\Listeners\RecordBackupRun;
use App\Models\BackupDestination;
use App\Models\BackupRun;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Settings\BackupSettings;
use App\Support\BackupDestinations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

use function Pest\Livewire\livewire;

use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Events\BackupZipWasCreated;

/*
 * Backup system review of 2026-12-04. Each test is one way a backup could be
 * missing, unrestorable or failing unnoticed, checked against the fix.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    bl_seedShieldPermissions();
});

/** A restore that imports for real (through PDO on the test database) but takes no snapshot. */
function hard1204_restore(?Closure $snapshot = null): RestoreDatabase
{
    return new class($snapshot) extends RestoreDatabase
    {
        public function __construct(private ?Closure $snapshot) {}

        protected function safetySnapshot(): void
        {
            if ($this->snapshot !== null) {
                ($this->snapshot)();
            }
        }
    };
}

function hard1204_archive(string $path, string $sql): string
{
    Storage::disk('local')->makeDirectory(dirname($path));
    $zip = new ZipArchive;
    $zip->open(Storage::disk('local')->path($path), ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('db-dumps/mysql-app.sql', $sql);
    $zip->close();

    return Storage::disk('local')->path($path);
}

/** Record $file as the archive of $run the way the backup events do. */
function hard1204_record(BackupRun $run, string $file): void
{
    RecordBackupRun::recordingInto($run->id, function () use ($file): void {
        $listener = new RecordBackupRun;
        $listener->handleBackupZipWasCreated(new BackupZipWasCreated($file));
        $listener->handleBackupWasSuccessful(new BackupWasSuccessful('local', 'Logistics Tool'));
    });
}

// ─── Backups started from the page are restorable ──────────────────────────

it('restores an archive made by a backup started from the Backup & Health page', function () {
    Storage::fake('local');
    $file = hard1204_archive('Logistics Tool/page.zip', "CREATE TABLE restore_probe (id integer);\nINSERT INTO restore_probe VALUES (1);\n");

    // What queueBackup() creates for "Run full backup".
    $run = BackupRun::create(['type' => 'full', 'status' => 'running', 'started_at' => now()]);
    hard1204_record($run, $file);

    expect($run->fresh()->archive_sha256)->toBe(hash_file('sha256', $file));

    $result = hard1204_restore()->restore('local', 'Logistics Tool/page.zip', null);

    expect($result->status)->toBe('success')
        ->and(DB::table('restore_probe')->count())->toBe(1);
});

it('still refuses an archive whose run failed', function () {
    Storage::fake('local');
    $file = hard1204_archive('Logistics Tool/failed.zip', "SELECT 1;\n");
    BackupRun::create(['type' => 'full', 'status' => 'failed', 'archive_sha256' => hash_file('sha256', $file)]);

    expect(fn () => hard1204_restore()->restore('local', 'Logistics Tool/failed.zip', null))
        ->toThrow(RuntimeException::class, 'not produced by a backup of this installation');
});

// ─── A restore keeps the run history, so newer archives stay restorable ────

it('keeps every backup fingerprint through a restore, the safety snapshot included', function () {
    Storage::fake('local');
    // The dump carries backup_runs as it was when it was taken: empty here.
    $old = hard1204_archive('Logistics Tool/old.zip', "DELETE FROM backup_runs;\nCREATE TABLE restore_probe (id integer);\n");
    BackupRun::create(['type' => 'backup', 'status' => 'success', 'archive_sha256' => hash_file('sha256', $old)]);
    $newer = BackupRun::create(['type' => 'backup', 'status' => 'success', 'archive_sha256' => str_repeat('a', 64)]);

    $snapshotHash = str_repeat('b', 64);
    hard1204_restore(function () use ($snapshotHash): void {
        BackupRun::create(['type' => 'backup', 'status' => 'success', 'archive_sha256' => $snapshotHash, 'message' => 'snapshot']);
    })->restore('local', 'Logistics Tool/old.zip', null);

    expect(BackupRun::query()->whereKey($newer->id)->value('archive_sha256'))->toBe(str_repeat('a', 64))
        ->and(BackupRun::query()->where('archive_sha256', $snapshotHash)->exists())->toBeTrue()
        ->and(BackupRun::query()->where('type', 'restore')->where('status', 'success')->exists())->toBeTrue();
});

// ─── The dump is imported statement by statement, never whole ──────────────

it('imports a dump statement by statement, multi-line statements included', function () {
    Storage::fake('local');
    $sql = "CREATE TABLE restore_probe (\n  id integer,\n  label text\n);\n"
        . "INSERT INTO restore_probe VALUES (1,'a;b'),\n(2,'b');\n"
        . "INSERT INTO restore_probe VALUES (3,'c');\n";
    $file = hard1204_archive('Logistics Tool/multi.zip', $sql);
    BackupRun::create(['type' => 'backup', 'status' => 'success', 'archive_sha256' => hash_file('sha256', $file)]);

    hard1204_restore()->restore('local', 'Logistics Tool/multi.zip', null);

    expect(DB::table('restore_probe')->orderBy('id')->pluck('label')->all())->toBe(['a;b', 'b', 'c']);
});

it('passes the dump to the mysql client as a stream, not as a string', function () {
    $restore = new class extends RestoreDatabase
    {
        public mixed $input = null;

        public function run(string $path): void
        {
            $this->importViaMysqlClient($path, ['host' => '127.0.0.1', 'database' => 'x', 'username' => 'u', 'password' => '']);
        }

        protected function clientSandboxOption(): ?string
        {
            return '--sandbox';
        }
    };
    $path = tempnam(sys_get_temp_dir(), 'hard1204');
    file_put_contents($path, "SELECT 1;\n");

    // The client is absent or refuses the fake server: only the input type matters.
    $source = file_get_contents((new ReflectionMethod(RestoreDatabase::class, 'importViaMysqlClient'))->getFileName());
    expect($source)->toContain("\$sql = fopen(\$sqlPath, 'rb');")
        ->not->toContain('$sql = file_get_contents($sqlPath);');

    // nosemgrep: php.lang.security.unlink-use.unlink-use -- $path is the temp file this test just made via tempnam(), never user input.
    @unlink($path);
});

// ─── The page queues the restore instead of running it in the request ──────

it('queues the restore and tells the user it runs in the background', function () {
    Queue::fake();
    $user = bl_actor('super_admin');
    $this->actingAs($user);

    (new BackupHealthPage)->restoreFromBackup(
        ['disk' => 'local', 'path' => 'Logistics Tool/2026-12-04-02-30-00.zip'],
        ['understand' => true, 'confirm_database' => BackupHealthPage::currentDatabaseName()],
    );

    Queue::assertPushed(RestoreFromBackupCenter::class, fn (RestoreFromBackupCenter $job): bool => $job->disk === 'local'
        && $job->path === 'Logistics Tool/2026-12-04-02-30-00.zip'
        && $job->userId === $user->id);
    expect(BackupRun::query()->where('type', 'restore')->exists())->toBeFalse()
        ->and(bl_lastNotified()[0])->toBe('Restore started');
});

it('tells the user in the bell how the restore ended', function () {
    $user = User::factory()->create();
    app()->instance(RestoreDatabase::class, new class extends RestoreDatabase
    {
        public function restore(string $disk, string $zipPath, ?int $userId): BackupRun
        {
            throw new RuntimeException('Restore failed: the archive is damaged.');
        }
    });

    $job = new RestoreFromBackupCenter('local', 'Logistics Tool/x.zip', $user->id);

    try {
        app()->call([$job, 'handle']);
    } catch (RuntimeException $exception) {
        $job->failed($exception);
    }

    $notification = $user->notifications()->latest()->first();
    expect($notification?->data['title'] ?? null)->toBe('Restore failed')
        ->and($notification?->data['body'] ?? null)->toContain('the archive is damaged');
    expect(new RestoreFromBackupCenter('local', 'a.zip', null))
        ->timeout->toBe(3600)
        ->tries->toBe(1);
});

// ─── Failures reach someone ────────────────────────────────────────────────

it('keeps the server recipient when no address is set on the page', function () {
    config(['backup.notifications.mail.to' => 'ops@example.org']);
    $settings = app(BackupSettings::class);
    $settings->notify_emails = [];
    $settings->save();

    (fn () => $this->configureBackupNotifications())->call(app()->getProvider(AppServiceProvider::class));

    expect(config('backup.notifications.mail.to'))->toBe('ops@example.org');

    $settings->notify_emails = ['archivist@example.org'];
    $settings->save();
    (fn () => $this->configureBackupNotifications())->call(app()->getProvider(AppServiceProvider::class));

    expect(config('backup.notifications.mail.to'))->toBe(['archivist@example.org']);
});

it('saves the notification recipients from the page and refuses a wrong address', function () {
    $this->actingAs(bl_actor('super_admin'));

    livewire(BackupHealthPage::class)
        ->set('data.notify_emails', ['not-an-email'])
        ->call('save')
        ->assertHasErrors();

    livewire(BackupHealthPage::class)
        ->set('data.notify_emails', ['archivist@example.org'])
        ->set('data.notify_on_failure', true)
        ->call('save')
        ->assertHasNoErrors();

    expect(app(BackupSettings::class)->refresh()->notify_emails)->toBe(['archivist@example.org']);
});

it('mails a failing scheduled backup to the configured recipients, not to an env() read', function () {
    $source = file_get_contents(base_path('routes/console.php'));

    expect($source)->not->toContain("env('MAIL_BACKUP_RECIPIENT')")
        ->toContain("config('backup.notifications.mail.to')");
});

// ─── Configuration ─────────────────────────────────────────────────────────

it('keeps copying to the other destinations when one fails, and treats an empty password as none', function () {
    expect(config('backup.backup.destination.continue_on_failure'))->toBeTrue();

    $config = file_get_contents(config_path('backup.php'));
    expect($config)->toContain("'password' => env('BACKUP_ARCHIVE_PASSWORD') ?: null")
        ->toContain("base_path('.git')")
        ->toContain("storage_path('framework')");
});

it('shows on the page when archives are unencrypted, kept only here, or failures email nobody', function () {
    config([
        'backup.backup.password' => null,
        'backup.backup.destination.disks' => ['local'],
        'backup.notifications.mail.to' => [],
    ]);

    $checks = collect((new BackupHealthPage)->checkSafeguards())->pluck('ok', 'label');
    expect($checks->all())->toBe(['Archives encrypted' => false, 'Copy off this server' => false, 'Failure emails' => false]);

    config([
        'backup.backup.password' => 'Correct-Horse-2026',
        'filesystems.disks.offsite' => ['driver' => 'sftp'],
        'backup.backup.destination.disks' => ['local', 'offsite'],
        'backup.notifications.mail.to' => ['ops@example.org'],
        'mail.default' => 'smtp',
    ]);

    expect(collect((new BackupHealthPage)->checkSafeguards())->every(fn (array $c): bool => $c['ok']))->toBeTrue();

    config(['mail.default' => 'log']);
    expect(collect((new BackupHealthPage)->checkSafeguards())->firstWhere('label', 'Failure emails')['ok'])->toBeFalse();
});

// ─── Destinations cannot take over the app's own disks ─────────────────────

it('never lets a destination replace one of the app disks', function () {
    $mediaRoot = config('filesystems.disks.media.root');
    BackupDestination::query()->create([
        'name' => 'Media', 'driver' => 'local', 'disk_key' => 'media', 'is_active' => true,
        'config' => ['root' => '/tmp/elsewhere'],
    ]);

    BackupDestinations::register();

    expect(config('filesystems.disks.media.root'))->toBe($mediaRoot)
        ->and(config('backup.backup.destination.disks'))->not->toContain('media')
        ->and(BackupDestinationResource::uniqueDiskKey('Local'))->not->toBe('local');
});

it('puts a relative local destination folder under storage, and monitors every destination', function () {
    BackupDestination::query()->create([
        'name' => 'Second copy', 'driver' => 'local', 'disk_key' => 'second_copy', 'is_active' => true,
        'config' => ['root' => 'storage/app/backups/second'],
    ]);

    BackupDestinations::register();

    expect(config('filesystems.disks.second_copy.root'))->toBe(storage_path('app/backups/second'))
        ->and(config('backup.monitor_backups.0.disks'))->toContain('second_copy');
});

// ─── What the dump brings back that is no longer true ──────────────────────

it('empties queued jobs, cache and sessions after a restore', function () {
    Storage::fake('local');
    $file = hard1204_archive('Logistics Tool/runtime.zip', "SELECT 1;\n");
    BackupRun::create(['type' => 'backup', 'status' => 'success', 'archive_sha256' => hash_file('sha256', $file)]);
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);
    DB::table('sessions')->insert(['id' => 'old-session', 'payload' => '', 'last_activity' => time()]);
    DB::table('cache')->insert(['key' => 'stale', 'value' => 's:1:"x";', 'expiration' => time() + 3600]);

    hard1204_restore()->restore('local', 'Logistics Tool/runtime.zip', null);

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('sessions')->count())->toBe(0)
        ->and(DB::table('cache')->count())->toBe(0);
});
