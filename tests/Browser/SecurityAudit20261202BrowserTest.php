<?php

declare(strict_types=1);

use App\Models\User;
use App\Settings\BrandingSettings;
use Illuminate\Support\Facades\Storage;

/*
 * Security audit run-2, 2026-12-02: the fixes, driven through the real panel.
 * Tamper protection on every FileUpload must not break the branding save
 * (its form is filled with the current logo path); field gating must not break
 * an editor's save; the user bulk delete must skip a super_admin and the
 * acting admin. A genuine RAS upload is covered by the Livewire tests: this
 * harness's server does not complete Livewire file uploads.
 */

beforeEach(function () {
    bl_seedShieldPermissions();
});

it('still saves the branding page with the current logo left in place', function () {
    Storage::disk('public')->put('branding/audit-logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
    $settings = app(BrandingSettings::class);
    $settings->logo_path = 'branding/audit-logo.png';
    $settings->save();

    bl_login(bl_actor('super_admin'))->navigate('/admin/settings/branding')->wait(2)
        ->fill('input[id$=".brand_name"]', 'Audit Brand')
        ->click('button:has-text("Save changes") >> nth=0')->wait(3)
        ->assertDontSee('tampered');

    expect(app(BrandingSettings::class)->refresh()->brand_name)->toBe('Audit Brand')
        ->and(app(BrandingSettings::class)->refresh()->logo_path)->toBe('branding/audit-logo.png');

    Storage::disk('public')->delete('branding/audit-logo.png');
});

it('lets an editor save a series while the fields they may not write stay as they were', function () {
    $series = qf_series('AUD');
    $series->forceFill(['is_wills_series' => true, 'is_active' => true])->save();

    bl_login(bl_actor('editor'))->navigate("/admin/series/{$series->id}/edit")->wait(2)
        ->fill('input[id$=".title"]', 'Renamed by editor')
        ->click('Save changes')->wait(3)
        ->assertSee('Saved');

    $series->refresh();
    expect($series->title)->toBe('Renamed by editor')
        ->and($series->is_wills_series)->toBeTrue()
        ->and($series->is_active)->toBeTrue();
});

it('skips a super_admin and the acting admin in a user bulk delete', function () {
    $super = bl_actor('super_admin');
    $admin = bl_actor('admin');
    $editor = bl_actor('editor');

    bl_login($admin)->navigate('/admin/users')->wait(2)
        ->click('thead input.fi-ta-page-checkbox, thead input[type="checkbox"]')->wait(1)
        ->click('Bulk actions')->wait(1)
        ->click('Delete selected')->wait(1)
        ->click('.fi-modal-window button[type="submit"]')->wait(3);

    expect(User::query()->find($super->id))->not->toBeNull()
        ->and(User::query()->find($admin->id))->not->toBeNull()
        ->and(User::query()->find($editor->id))->toBeNull();
});
