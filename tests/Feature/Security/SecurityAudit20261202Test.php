<?php

declare(strict_types=1);

use App\Actions\Backup\RestoreDatabase;
use App\Filament\Pages\Reports\RasReconciliationReport;
use App\Filament\Pages\Settings\BrandingPage;
use App\Filament\Resources\SeriesResource\Pages\EditSeries;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Listeners\RecordBackupRun;
use App\Models\BackupRun;
use App\Models\User;
use App\Settings\BrandingSettings;
use Filament\Forms\Components\FileUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

use function Pest\Livewire\livewire;

use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Events\BackupZipWasCreated;

/*
 * Security audit run-2, 2026-12-02: regressions for the high finding and the
 * four medium ones. Each test reproduces the audit's attack and asserts it no
 * longer works, next to a control that the legitimate path still does.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    bl_seedShieldPermissions();
});

// ─── High: FileUpload signed any client-set path on the local disk ──────────

it('does not hand out URLs for paths an editor writes into the RAS upload state', function () {
    Storage::fake('local');
    Storage::disk('local')->put('NAF/2026-12-01-02-30-00.zip', 'DUMMY-BACKUP');
    Storage::disk('local')->put('media/99/foreign.pdf', 'FOREIGN-ATTACHMENT');
    $this->actingAs(bl_actor('editor', qf_repo('A')));

    $page = livewire(RasReconciliationReport::class)->mountAction('upload');
    $schema = $page->instance()->getSchema($page->instance()->getMountedActionSchemaName());
    $upload = collect($schema->getFlatComponents())->first(fn ($c) => $c instanceof FileUpload);

    $returned = null;
    $page->set('mountedActions.0.data.file', [
        'k1' => 'NAF/2026-12-01-02-30-00.zip',
        'k2' => 'media/99/foreign.pdf',
    ])
        ->call('callSchemaComponentMethod', $upload->getKey(), 'getUploadedFiles')
        ->assertReturned(function ($data) use (&$returned) {
            $returned = $data;

            return true;
        });

    expect($returned)->toBe(['k1' => null, 'k2' => null]);
});

it('does not serve the private local disk over /storage', function () {
    expect(config('filesystems.disks.local.serve'))->toBeFalse()
        ->and(Route::has('storage.local'))->toBeFalse();
});

it('still saves the branding page when the current logo is left as it is', function () {
    Storage::fake('public');
    Storage::disk('public')->put('branding/logo.png', 'PNG');
    $settings = app(BrandingSettings::class);
    $settings->logo_path = 'branding/logo.png';
    $settings->save();
    $this->actingAs(bl_actor('super_admin'));

    livewire(BrandingPage::class)
        ->set('data.brand_name', 'Renamed')
        ->call('save')
        ->assertHasNoErrors();

    expect(app(BrandingSettings::class)->brand_name)->toBe('Renamed')
        ->and(app(BrandingSettings::class)->logo_path)->toBe('branding/logo.png');
});

// ─── Medium: a disabled field's posted value was saved anyway ───────────────

it('ignores a value an editor posts for a field the matrix lets them read but not write', function () {
    $series = qf_series();
    $series->forceFill(['is_wills_series' => false, 'is_active' => true])->save();
    $this->actingAs(bl_actor('editor'));

    livewire(EditSeries::class, ['record' => $series->getRouteKey()])
        ->assertFormFieldIsDisabled('is_wills_series')
        ->set('data.is_wills_series', true)
        ->set('data.is_active', false)
        ->call('save')
        ->assertHasNoFormErrors();

    $series->refresh();
    expect($series->is_wills_series)->toBeFalse()
        ->and($series->is_active)->toBeTrue();
});

it('still saves those fields for an admin, who may write them', function () {
    $series = qf_series();
    $series->forceFill(['is_wills_series' => false, 'is_active' => true])->save();
    $this->actingAs(bl_actor('admin'));

    livewire(EditSeries::class, ['record' => $series->getRouteKey()])
        ->set('data.is_wills_series', true)
        ->set('data.is_active', false)
        ->call('save')
        ->assertHasNoFormErrors();

    $series->refresh();
    expect($series->is_wills_series)->toBeTrue()
        ->and($series->is_active)->toBeFalse();
});

// ─── Medium: user bulk delete skipped UserPolicy::delete ───────────────────

it('does not let an admin bulk-delete a super_admin or themselves', function () {
    $super = bl_actor('super_admin');
    $admin = bl_actor('admin');
    $editor = bl_actor('editor');
    $this->actingAs($admin);

    livewire(ListUsers::class)->callTableBulkAction('delete', [$super, $admin, $editor]);

    expect(User::query()->find($super->id))->not->toBeNull()
        ->and(User::query()->find($admin->id))->not->toBeNull()
        ->and(User::query()->find($editor->id))->toBeNull();
});

// ─── Medium: restore ran an archive nobody here produced ───────────────────

function audit1202_restoreProbe(): RestoreDatabase
{
    return new class extends RestoreDatabase
    {
        public ?string $imported = null;

        protected function safetySnapshot(): void {}

        protected function importDump(string $sqlPath): void
        {
            $this->imported = file_get_contents($sqlPath);
        }
    };
}

function audit1202_archive(string $disk, string $path, ?string $password = null): string
{
    Storage::disk($disk)->makeDirectory(dirname($path));
    $zip = new ZipArchive;
    $zip->open(Storage::disk($disk)->path($path), ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('db-dumps/mysql-app.sql', "INSERT INTO model_has_roles VALUES (1);\n");
    if ($password !== null) {
        $zip->setEncryptionName('db-dumps/mysql-app.sql', ZipArchive::EM_AES_256, $password);
    }
    $zip->close();

    return Storage::disk($disk)->path($path);
}

it('refuses to restore an archive no backup run of this installation produced', function () {
    Storage::fake('nightly_mirror');
    audit1202_archive('nightly_mirror', 'laravel-backup/2099-01-01-01-00-00.zip');

    $restore = audit1202_restoreProbe();

    expect(fn () => $restore->restore('nightly_mirror', 'laravel-backup/2099-01-01-01-00-00.zip', null))
        ->toThrow(RuntimeException::class, 'not produced by a backup of this installation');
    expect($restore->imported)->toBeNull();
});

it('records the archive fingerprint on a backup run and restores that archive', function () {
    Storage::fake('local');
    $local = audit1202_archive('local', 'Logistics Tool/2026-12-02-02-30-00.zip');

    $listener = new RecordBackupRun;
    $listener->handleBackupZipWasCreated(new BackupZipWasCreated($local));
    $listener->handleBackupWasSuccessful(new BackupWasSuccessful('local', 'Logistics Tool'));

    expect(BackupRun::query()->where('type', 'backup')->value('archive_sha256'))
        ->toBe(hash_file('sha256', $local));

    $restore = audit1202_restoreProbe();
    $run = $restore->restore('local', 'Logistics Tool/2026-12-02-02-30-00.zip', null);

    expect($run->status)->toBe('success')
        ->and($restore->imported)->toContain('INSERT INTO model_has_roles');
});

it('refuses a plain dump when a backup password is configured', function () {
    config(['backup.backup.password' => 'Correct-Horse-2026']);
    Storage::fake('local');
    $local = audit1202_archive('local', 'Logistics Tool/plain.zip');
    BackupRun::create(['type' => 'backup', 'status' => 'success', 'archive_sha256' => hash_file('sha256', $local)]);

    $restore = audit1202_restoreProbe();

    expect(fn () => $restore->restore('local', 'Logistics Tool/plain.zip', null))
        ->toThrow(RuntimeException::class, 'not encrypted');
    expect($restore->imported)->toBeNull();
});

// ─── Medium: an old session outlived a password change outside the panel ───

it('ends a session on the plain-auth routes once the password has changed', function () {
    $appName = (string) config('backup.backup.name', config('app.name', 'laravel-backup'));
    Storage::fake('local');
    Storage::disk('local')->put(trim($appName, '/') . '/2026-01-01-02-30-05.zip', 'PK-dummy');

    /** @var User $user */
    $user = User::factory()->create(['email' => 'adm@example.test']);
    $user->assignRole('super_admin');

    $this->post('/login', ['email' => 'adm@example.test', 'password' => 'password']);
    $this->assertAuthenticatedAs($user);
    $this->get('/admin/backups/download?disk=local&path=2026-01-01-02-30-05.zip')->assertSuccessful();

    // The same write the "Reset password" action makes, out of band.
    $user->forceFill(['password' => Hash::make(Str::password(16)), 'must_change_password' => true])->save();
    // A real next request loads the user afresh; the test app keeps the guard.
    $this->app['auth']->forgetGuards();

    $this->get('/admin/backups/download?disk=local&path=2026-01-01-02-30-05.zip')
        ->assertRedirect('/admin/login');
    $this->assertGuest();
});
