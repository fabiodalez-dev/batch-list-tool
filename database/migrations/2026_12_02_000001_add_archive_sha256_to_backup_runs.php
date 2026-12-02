<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The SHA-256 of the archive a backup run produced, taken from the local zip
 * spatie built. A restore accepts only an archive whose hash is recorded here,
 * so an archive planted on a destination someone else controls is refused
 * (security audit 2026-12-02).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_runs', function (Blueprint $table) {
            $table->char('archive_sha256', 64)->nullable()->after('size_bytes')->index();
        });
    }

    public function down(): void
    {
        Schema::table('backup_runs', function (Blueprint $table) {
            $table->dropIndex(['archive_sha256']);
            $table->dropColumn('archive_sha256');
        });
    }
};
