<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Finder\Finder;

/**
 * Filament 5.12 renamed the session keys of a table's state: what was
 * "tables.<md5 of the component class>_columns" is now
 * "filament.tables.<sha256 of the class>.columns". user_table_preferences keeps
 * that key (without the last segment) to put a user's saved column layout back
 * into the session, so every layout saved before the update would no longer be
 * found and the user would see the default columns again.
 *
 * The hashes cannot be reversed, but they are of class names: hashing every
 * class under app/ both ways maps each old key to its new one. A key with a
 * table identifier (none in this app) or of a class that no longer exists stays
 * as it is and is simply never read again, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_table_preferences', function (Blueprint $t): void {
            // "filament.tables." plus one or two sha256 hashes: up to 146.
            $t->string('table_key', 191)->change();
        });

        $map = [];
        foreach ((new Finder)->files()->in(app_path())->name('*.php') as $file) {
            $class = 'App\\' . str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            $map['tables.' . md5($class)] = 'filament.tables.' . hash('sha256', $class);
        }

        DB::table('user_table_preferences')
            ->whereIn('table_key', array_keys($map))
            ->orderBy('id')
            ->get(['id', 'user_id', 'table_key'])
            ->each(function (object $row) use ($map): void {
                $newKey = $map[$row->table_key];

                $taken = DB::table('user_table_preferences')
                    ->where('user_id', $row->user_id)
                    ->where('table_key', $newKey)
                    ->exists();

                // A layout already saved under the new key is the more recent one.
                if ($taken) {
                    DB::table('user_table_preferences')->where('id', $row->id)->delete();

                    return;
                }

                DB::table('user_table_preferences')->where('id', $row->id)->update(['table_key' => $newKey]);
            });
    }

    public function down(): void
    {
        // The new keys stay: Filament before 5.12 would not read them, and
        // shortening the column could cut them.
    }
};
