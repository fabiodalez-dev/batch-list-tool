<?php

declare(strict_types=1);

use App\Settings\BackupSettings;

/*
 * Backup system review of 2026-12-04, in the real panel: the page shows what is
 * missing (encryption, an off-server copy, failure emails) and saves who gets
 * the backup emails.
 */

beforeEach(function () {
    bl_seedShieldPermissions();
});

it('shows the safeguards and saves the backup email recipients', function () {
    config([
        'backup.backup.password' => null,
        'backup.backup.destination.disks' => ['local'],
    ]);

    $page = bl_login(bl_actor('super_admin'))->navigate('/admin/settings/backup-health')->wait(2);

    $page->assertSee('Safeguards')
        ->assertSee('Archives encrypted')
        ->assertSee('Copy off this server')
        ->assertSee('Archives are kept only on this server')
        ->assertSee('Failure emails')
        ->assertSee('Notifications');

    $page->type('input[id$=".notify_emails"]', 'archivist@example.org')
        ->keys('input[id$=".notify_emails"]', 'Enter')
        ->click('button:has-text("Save") >> nth=0')->wait(3)
        ->assertSee('Backup settings saved');

    expect(app(BackupSettings::class)->refresh()->notify_emails)->toBe(['archivist@example.org']);
});
