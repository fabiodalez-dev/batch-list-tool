<?php

declare(strict_types=1);

use App\Filament\Imports\SeriesImporter;
use App\Filament\Pages\ImportWizard;
use App\Models\Series;
use App\Models\User;
use App\Support\BulkImport\ImportRehearsal;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use OwenIt\Auditing\Models\Audit;
use Spatie\Permission\Models\Role;

/** The wizard's check runs the real importer and undoes it (RFQ §3.1.3). */
uses(RefreshDatabase::class);

const IRH_MAP = ['code' => 'Code', 'title' => 'Title', 'parent_code' => 'Parent'];

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    $this->user = User::factory()->create(['is_active' => true]);
    $this->user->assignRole('super_admin');
    $this->actingAs($this->user);
});

/** @param list<array{0:string, 1:string, 2?:string}> $rows */
function irh_rows(array $rows): array
{
    return array_map(static fn (array $r): array => ['Code' => $r[0], 'Title' => $r[1], 'Parent' => $r[2] ?? ''], $rows);
}

function irh_check(array $rows, array $options = ['skip_duplicates' => true], float $seconds = 20.0): array
{
    return ImportWizard::checkRows(SeriesImporter::class, irh_rows($rows), IRH_MAP, $options, test()->user, $seconds);
}

/** Everything the check could have left behind. */
function irh_counts(): array
{
    return [Series::withTrashed()->count(), Audit::query()->count(), Import::query()->count(), DB::transactionLevel()];
}

test('it reports a missing parent and leaves nothing behind', function (): void {
    $before = irh_counts();

    $r = irh_check([['ZA', 'Good'], ['ZB', 'Child of nobody', 'NOPE']]);

    expect($r['valid'])->toBe(1)
        ->and($r['invalid'])->toBe(1)
        ->and($r['errors'][0]['row'])->toBe(3)
        ->and($r['errors'][0]['message'])->toContain('NOPE')
        ->and($r['partial'])->toBeFalse()
        ->and(irh_counts())->toBe($before);
});

test('a row may refer to a record created by an earlier row of the sheet', function (): void {
    expect(irh_check([['ZA', 'Parent'], ['ZB', 'Child', 'ZA']])['invalid'])->toBe(0);
});

test('it counts rows already in the archive apart from rows repeated in the sheet', function (array $options): void {
    Series::create(['code' => 'ZA', 'title' => 'Already here', 'is_active' => true]);

    $r = irh_check([['ZA', 'Changed'], ['ZB', 'New'], ['ZB', 'New again']], $options);

    expect($r['invalid'])->toBe(0)
        ->and($r['existing'])->toBe(1)
        ->and($r['repeated'])->toBe(1)
        ->and(Series::where('code', 'ZA')->value('title'))->toBe('Already here')
        ->and(Series::where('code', 'ZB')->exists())->toBeFalse();
})->with([
    'skipping existing rows' => [['skip_duplicates' => true]],
    'updating existing rows' => [['skip_duplicates' => false]],
]);

test('it says when the time ran out instead of passing the rest as checked', function (): void {
    $r = irh_check([['ZA', 'x'], ['ZB', 'y', 'NOPE']], seconds: 0.0);

    expect($r['partial'])->toBeTrue()->and($r['checked'])->toBe(0)->and($r['total'])->toBe(2);
});

test('an importer that closes one transaction too many still cannot save anything', function (): void {
    $before = irh_counts();
    Series::created(static function (Series $s): void {
        if ($s->code === 'ZA') {
            DB::rollBack();
        }
    });

    try {
        irh_check([['ZA', 'x'], ['ZB', 'y'], ['ZC', 'z']]);
    } finally {
        Series::flushEventListeners();
        Series::clearBootedModels();
    }

    expect(irh_counts())->toBe($before);
});

test('the check stops when the database has dropped the transaction', function (): void {
    $rehearsal = new ImportRehearsal(SeriesImporter::class, IRH_MAP, [], $this->user, 0.0);
    $problem = $rehearsal->run(fn (ImportRehearsal $r): ?string => $r->problemWith(irh_rows([['ZA', 'x']])[0]));

    expect($problem)->toBeNull()->and($rehearsal->stopped)->toBeTrue();
});

test('Run validation in the wizard shows the refused row under its own sheet number, children listed before parents', function (): void {
    Series::create(['code' => 'ZX', 'title' => 'Already here', 'is_active' => true]);
    $before = irh_counts();
    $csv = "Code,Title,Parent\nZB,Child,ZA\nZQ,Orphan,NOPE\nZA,Parent,\nZX,Existing,\n";

    $page = Livewire::test(ImportWizard::class)
        ->set('data.import_type', 'series')
        ->set('data.file', UploadedFile::fake()->createWithContent('series.csv', $csv))
        ->set('data.column_map', IRH_MAP)
        ->call('runPreflight');

    $r = $page->instance()->preflightResult;
    expect($r['total'])->toBe(4)
        ->and($r['invalid'])->toBe(1)
        ->and($r['errors'][0]['row'])->toBe(3)
        ->and($r['existing'])->toBe(1)
        ->and(irh_counts())->toBe($before);
    $html = (new ReflectionMethod(ImportWizard::class, 'renderPreflightResult'))->invoke($page->instance());
    expect($html)->toContain('NOPE')->toContain('Rows already in the archive: 1.');
});
