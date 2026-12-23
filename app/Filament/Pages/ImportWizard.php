<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Concerns\ExplainsPage;
use App\Filament\Imports\AccessionRowImporter;
use App\Filament\Imports\AuthorityImporter;
use App\Filament\Imports\BatchImporter;
use App\Filament\Imports\BoxImporter;
use App\Filament\Imports\DocumentImporter;
use App\Filament\Imports\DocumentTypeImporter;
use App\Filament\Imports\LocationImporter;
use App\Filament\Imports\SeriesImporter;
use App\Filament\Imports\VolumeImporter;
use App\Jobs\ImportCsvSlice;
use App\Models\ImportProfile;
use App\Models\User;
use App\Support\ActiveRepository;
use App\Support\BulkImport\ImportRehearsal;
use App\Support\BulkImport\SpreadsheetHeaders;
use App\Support\BulkImport\TemplateGenerator;
use App\Support\BulkImport\XlsxStream;
use App\Support\ColumnLabels\ColumnLabels;
use App\Support\Reports\ReportRenderer;
use Filament\Actions\Action as FilamentAction;
use Filament\Actions\Imports\Events\ImportCompleted;
use Filament\Actions\Imports\Events\ImportStarted;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Jobs\ImportCsv;
use Filament\Actions\Imports\Models\Import;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Bus\PendingBatch;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL as UrlFacade;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Csv;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * RFQ §3.1.3 (Bulk Import v2) — multi-step guided import.
 *
 * Real Filament 5 Wizard with five sequential Steps:
 *
 *   1. What are you importing?
 *   2. Download the template
 *   3. Upload your filled file
 *   4. Preview
 *   5. Confirm and import
 *
 * The per-Resource Import buttons link here (retired their own modal on
 * each List page; this Wizard is the primary guided path for operators
 * onboarding a fresh tenant or running a bulk re-import.
 *
 * Why a Page (not a Resource):
 *
 *   - It's a workflow, not a model. There is no `import_wizard` table.
 *   - Filament Pages let us host a Wizard schema directly while still
 *     getting navigation registration + Shield permission discovery.
 *
 * Dispatch model: at submit we replicate the import-action's batch
 * dispatch (the same code path Filament's built-in `ImportAction`
 * uses), targeting whichever {@see Importer} class matches the
 * wizard's `import_type`. For .xlsx files we convert to a temporary
 * CSV first so the stock {@see ImportCsv} job can read it row-by-row.
 * This was originally to stay off a second, package-provided streaming
 * path; that path was retired on 2026-09-17 and this is the only one.
 *
 * @property-read Schema $form
 */
class ImportWizard extends Page
{
    use ExplainsPage;

    /**
     * Map of `import_type` keys → the Importer class that handles them.
     *
     * @var array<string, class-string<Importer>>
     */
    public const IMPORTERS = [
        'series' => SeriesImporter::class,
        'authorities' => AuthorityImporter::class,
        'locations' => LocationImporter::class,
        'batches' => BatchImporter::class,
        'boxes' => BoxImporter::class,
        // Client 2026-08-18 (#17): Document Types must be importable in bulk
        // (there are many) and BEFORE documents — the documents sheet links to
        // them (document_type_id). Ordered before 'documents' so the wizard
        // dropdown presents it as the earlier step.
        'documentTypes' => DocumentTypeImporter::class,
        'documents' => DocumentImporter::class,
        // Client 2026-09-17: Volumes had an importer and a template but no
        // wizard entry, so the only way in was the per-page button — the very
        // path being retired. Placed after documents because a volume row is
        // matched to its document by identifier.
        'volumes' => VolumeImporter::class,
        'accessions' => AccessionRowImporter::class,
    ];

    /**
     * Map of `import_type` → the entity key the {@see TemplateGenerator}
     * uses (singular, matches the per-Resource header action).
     *
     * @var array<string, string>
     */
    public const TEMPLATE_KEYS = [
        'series' => 'series',
        'authorities' => 'authority',
        'locations' => 'location',
        'batches' => 'batch',
        'boxes' => 'box',
        'documentTypes' => 'documentType',
        'documents' => 'document',
        'volumes' => 'volume',
        'accessions' => 'accession',
    ];

    /**
     * Synonyms table for {@see guessColumnMap()}. Maps lowercase Excel
     * header strings the operator might use → one or more Importer field
     * names. The matcher cascades: exact-name → SYNONYMS → fuzzy
     * Levenshtein. Keys are normalized lowercase / trimmed; values are
     * the importer column names (snake_case) that the synonym resolves to.
     *
     * Most entries are derived from the three sample spreadsheets in
     * `/samples/` and the legacy column names operators have been spotted
     * pasting in (e.g. "Creator Name", "Name of Inputter", "MS code"). The
     * operator can extend this per-profile via `ImportProfile::synonyms`.
     *
     * @var array<string, array<int, string>>
     */
    public const SYNONYMS = [
        // ── Authority / Creator ────────────────────────────────────────
        'creator name' => ['given_names', 'name'],
        'creator first name' => ['given_names'],
        'first name' => ['given_names'],
        'given name' => ['given_names'],
        'given names' => ['given_names'],
        'creator surname' => ['surname'],
        'last name' => ['surname'],
        'family name' => ['surname'],
        // "Authority Name" is the given name — 'authority surname' below covers
        // the surname. Listing both meant one sheet column filled two fields.
        'authority name' => ['given_names'],
        'authority surname' => ['surname'],
        'name of inputter' => ['inputter', 'created_by'],
        'inputter' => ['inputter', 'created_by'],
        'identifier' => ['identifier', 'code'],
        'authority identifier' => ['identifier'],
        'r-code' => ['identifier'],
        'r code' => ['identifier'],
        'alternative identifier' => ['alternative_identifier'],
        'alt identifier' => ['alternative_identifier'],
        'ms' => ['alternative_identifier'],
        'ms code' => ['alternative_identifier'],
        'type of entity' => ['entity_type'],
        'entity type' => ['entity_type'],
        'practice dates' => ['practice_dates_active'],
        'private practice dates active' => ['practice_dates_active'],
        'dates active' => ['practice_dates_active'],
        'maiden surname' => ['maiden_surname'],
        'maiden name' => ['maiden_surname'],
        'name suffix' => ['name_suffix'],
        'suffix' => ['name_suffix'],
        'ntg dates' => ['ntg_dates_active'],
        'ntg dates active' => ['ntg_dates_active'],

        // ── Document ──────────────────────────────────────────────────
        'batch number' => ['batch_id', 'batch', 'batch_number'],
        'batch no' => ['batch_id', 'batch_number'],
        'batch' => ['batch_id', 'batch_number'],
        'box number' => ['box_id', 'box', 'box_number'],
        'box no' => ['box_id', 'box_number'],
        'box' => ['box_id', 'box_number'],
        'document type' => ['document_type', 'type'],
        'doc type' => ['document_type'],
        'volume' => ['volume_number', 'volume'],
        'volume label' => ['volume_number'],
        'volume number' => ['volume_number'],
        'date of creation' => ['dates'],
        'creation date' => ['dates'],
        'date range' => ['dates'],
        'dates' => ['dates'],
        'catalogue identifier' => ['catalogue_identifier'],
        'catalogue id' => ['catalogue_identifier'],
        'deeds' => ['deeds'],
        'practice' => ['practice'],
        'barcode' => ['barcode'],
        'barcode (in)' => ['barcode'],
        'barcode status' => ['barcode_status'],
        'status' => ['barcode_status'],

        // ── Series ────────────────────────────────────────────────────
        'series code' => ['code'],
        'series identifier' => ['code'],
        'code' => ['code'],
        'series name' => ['title'],
        'series title' => ['title'],
        'title' => ['title'],
        'standard title in english (plural)' => ['title'],
        'standard title' => ['title'],
        'description' => ['description'],
        'legacy label' => ['description'],
        'title and code' => ['description'],
        'is wills series' => ['is_wills_series'],
        'wills' => ['is_wills_series'],
        'is active' => ['is_active'],
        'active' => ['is_active'],

        // ── Batch ─────────────────────────────────────────────────────
        'batch type' => ['type', 'batch_type'],
        'main collection' => ['type'],
        'notary accession' => ['type'],
        'accession' => ['accession_id', 'accession'],

        // ── Box ───────────────────────────────────────────────────────
        'box type' => ['box_type', 'type'],
        'box status' => ['box_type', 'type'],   // NAf Feedback 1 column name
        'ras box' => ['box_number'],
        'in situ box' => ['box_number'],

        // ── Accession (bottom-up sheet) ───────────────────────────────
        'accession number' => ['accession_number', 'accession'],
        'accession title' => ['accession_title'],
        'accession type' => ['accession_type', 'type'],
        // 'box no' already covered in Document section above → ['box_id', 'box_number']
        'box barcode' => ['box_barcode', 'barcode'],
        'volume no' => ['volume_number'],         // NAf Feedback 1 column name
        'note' => ['notes'],                     // NAf Feedback 1 column name (singular)
        'part number' => ['part_number'],
        // Wave F — DECISION F2: new document fields.
        'no of acts' => ['number_of_acts'],
        'no. of acts' => ['number_of_acts'],
        'number of acts' => ['number_of_acts'],
        'acts' => ['number_of_acts'],
        'pages/folios' => ['pages_folios'],
        'pages / folios' => ['pages_folios'],
        'folios' => ['pages_folios'],
    ];

    /**
     * Hard cap on the number of individual row errors the preflight collects
     * for display. The invalid-row COUNT is always exact; only the per-error
     * detail list is truncated so a 3 000-row file with thousands of failures
     * doesn't blow up the Livewire payload.
     */
    public const PREFLIGHT_MAX_ERRORS = 200;

    /**
     * Render the cached preflight result as an HTML summary + error table.
     */
    /**
     * Columns whose absence changes what the import BUILDS, not just what it
     * stores — and which therefore cannot be left to pass unremarked.
     *
     * Client 2026-09-16: a Series sheet saved before the Parent column existed
     * imported 19 of 19 rows with zero failures and built no hierarchy at all,
     * because the column simply was not there to map. Every signal the operator
     * had said success. An unmapped optional column is normally none of the
     * wizard's business; one that silently disables a feature the operator came
     * here to use is.
     *
     * @var array<class-string, array<string, string>>
     */
    protected const STRUCTURAL_COLUMNS = [
        SeriesImporter::class => [
            'parent_code' => 'No "Parent" column is mapped, so no parent-child relationships will be created — series already linked keep their parent, and the rest stay top-level. If your spreadsheet has no Parent column, download the template again: it gained one on 14 September.',
        ],
        // Locations are worse than series, not merely flatter. resolveRecord()
        // matches on (repository_id, parent_id, name), so with parent_name
        // unmapped it looks for parent_id NULL and never finds an existing
        // nested row. Measured, not assumed: a nested "Shelf" re-imported
        // without the column leaves the original intact and INSERTS a second
        // copy at the root, import reporting success; when the location
        // carries a code, the unique index rejects the row instead.
        //
        // Boxes are deliberately absent from this list. An IN_SITU or NRA box
        // with no parent RAS box FAILS the row with an explicit message, so the
        // operator already hears about it — a warning here would be noise.
        LocationImporter::class => [
            'parent_name' => 'No "Parent" column is mapped, so every location will be created at the top level instead of inside its room or shelf. Worse, a location that already exists inside a parent will not be recognised: you will get a second copy of it at the top level, or the row will fail if it has a code. Map the Parent column before importing into an existing hierarchy.',
        ],
    ];

    /**
     * Short "what goes in this column" hint, shown next to each column on the
     * Download-template step so the operator fills the sheet correctly.
     *
     * KEYED BY ENTITY AND FIELD, never by header. The header is whatever the
     * repository currently calls the column, so keying by header meant a rename
     * silently dropped the explanation — and it dropped it from exactly the
     * columns that needed one, since those are the ones people rename. The same
     * reasoning already applies to TemplateGenerator::ENUM_COLUMNS.
     *
     * @var array<string, array<string, string>>
     */
    private const array HINTS = [
        'box' => [
            'box_type' => 'A code from the Box Types lookup (RAS, IN_SITU, NRA, MAV, STVC out of the box). Add a new type under Box Types to import it. Blank for the Unknown / NULL catch-alls.',
            'box_number' => "This box's own number.",
            'parent_barcode' => 'For IN_SITU / NRA boxes: the parent RAS box\'s NUMBER (e.g. "1") or its barcode. Leave blank for RAS boxes.',
            'provenance_unknown' => 'Yes for an IN_SITU / NRA box that genuinely has NO parent RAS box; blank/No keeps the parent required. Ignored for RAS boxes.',
            'barcode' => 'The physical barcode. Optional — leave blank if the box never had one or the trail was lost.',
            'barcode_status' => 'IN, OUT or PERM_OUT. Blank defaults to IN. "Perm Out" / "PERM-OUT" are accepted.',
            'is_legacy' => 'yes for a legacy box, otherwise leave blank.',
            'tracking_note' => 'Movement / stock-take tracking, kept separate from the general note. Optional.',
            'seal_number' => 'The physical seal id, if any.',
            'current_box_type' => 'The physical container: RAS Box, Big Brown Box, Small Brown Box, Standard Blue Box, … (distinct from the box type).',
            'destroyed' => 'Yes (or a date) to mark the box already destroyed; blank otherwise.',
            'batch_number' => 'The batch number (must already exist). Usually numeric; "Unknown" / "NULL" are allowed.',
            'notes' => 'Free text — any extra notes.',
        ],
        'batch' => [
            'batch_number' => 'The batch number. Usually numeric; "Unknown" / "NULL" are allowed.',
            'description' => 'Free text.',
            'type' => 'A controlled code from the Batch Types lookup.',
            'is_active' => 'yes / no. Blank means active.',
            'repository_code' => 'The repository code (e.g. "NRA"). Blank = your default / a global record.',
        ],
        'location' => [
            'name' => 'The location name.',
            'parent_name' => 'The parent location\'s name — import parents first. Blank for a top-level location.',
            'code' => 'Optional identifier — auto-generated if left blank.',
            'sort_order' => 'Optional display order (a number).',
            'type' => 'A controlled code: room, museum, repository, work_area, shelf, showcase, conservation, temp_holding or other.',
            'is_active' => 'yes / no. Blank means active.',
            'notes' => 'Free text — any extra notes.',
            'repository_code' => 'The repository code (e.g. "NRA"). Blank = your default / a global record.',
        ],
        'series' => [
            'code' => "The record's code / identifier.",
            'title' => 'The title.',
            'level_of_description' => 'ISAD level (usually "Series" or "SubSeries"). A label only — use the parent column to attach the row to another series.',
            'parent_code' => 'The Identifier of the series this one sits under (e.g. REG sits under R). Blank for a top-level series. The parent may appear anywhere in this sheet or already exist.',
            'date_of_creation' => 'A date or year range, e.g. "1607-1629". Informational.',
            'name_of_inputter' => 'Who catalogued the record. Informational (the system also records who ran the import).',
            'repository_code' => 'The repository code (e.g. "NRA").',
        ],
        'authority' => [
            'alternative_identifier' => 'The code this archive cites the creator by. Required, and unique.',
            'identifier' => 'The NAM code, where the archive holds one. Optional.',
            'entity_type' => 'A value of the Entity Types page, e.g. Notary, Interventor or Person. Blank means Person.',
            'practice_dates_active' => 'A year range, e.g. "1607-1629".',
            'ntg_dates_active' => 'A year range for Notary-to-Government service, e.g. "1882-1893".',
            'name_suffix' => 'e.g. "Senior", "Junior". Kept apart from the given name.',
            'maiden_surname' => "The creator's maiden surname, if any.",
            'surname' => "The creator's surname.",
            'given_names' => "The creator's given name(s).",
            'date_of_creation' => 'A date or year range. Informational.',
            'notes' => 'Free text — any extra notes.',
        ],
        'volume' => [
            'document_identifier' => 'The identifier of the document this volume belongs to. It must already exist.',
            'volume_number' => "The volume's number.",
            'dates_start' => 'Start of the volume\'s date range.',
            'dates_end' => 'End of the volume\'s date range.',
            'notes' => 'Free text — any extra notes.',
        ],
        'documentType' => [
            'identifier' => 'Short code in the form DT00001 — this is what links documents to the type.',
            'name' => 'The type name.',
            'description' => 'Free text.',
            'is_active' => 'yes / no. Blank means active.',
        ],
    ];

    /**
     * Build the `columnMap` array Filament's import jobs expect:
     * keys are Importer column names, values are the matching Excel
     * header strings (or null if not present).
     *
     * Cascading match strategy (per Importer field):
     *   1. exact name / label / `->guess()` alias (case-insensitive, trimmed);
     *   2. {@see SYNONYMS} table lookup;
     *   3. Levenshtein distance ≤ 3 fuzzy match against the field name.
     *
     * @param class-string<Importer> $importerClass
     * @param array<int, string> $excelHeaders
     * @param array<string, array<int, string>> $extraSynonyms per-profile aliases
     * @return array<string, string|null>
     */
    /**
     * Headers a given column must never claim, however well they match.
     *
     * A column's own field name is matched first and cannot be outranked, which
     * is usually exactly right — and occasionally exactly wrong. The documents
     * sheet is the case: its legacy "Identifier" column holds the AUTHORITY's
     * R-code, not the document's own identifier, and DocumentImporter has a
     * field literally called `identifier`. The comment above that column has
     * said so since F-004 and asked for "Identifier" to be kept out of its guess
     * list — but a field name is not a guess, so the mis-mapping happened
     * anyway: every legacy import filed the creator's code as the document's own
     * and left the creator unlinked.
     *
     * Keyed by importer, then field, with LOWERCASED headers.
     *
     * @var array<class-string, array<string, list<string>>>
     */
    private const array NEVER_CLAIMS = [
        DocumentImporter::class => [
            // F-004: this header belongs to authority_identifier.
            'identifier' => ['identifier'],
        ],
    ];

    /**
     * Wizard state — a single flat array of every step's fields.
     * Filament's Wizard component stitches the steps' state paths
     * together under this root, so `data.import_type`, `data.file`
     * etc are addressable from both the schema definition and the
     * submit handler.
     *
     * @var array<string, mixed>
     */
    public ?array $data = [];

    /**
     * Optional `?profile=N` query-string parameter — preloads a saved
     * {@see ImportProfile} into the wizard state so the operator's
     * column_map is already populated when they reach Step 4.
     */
    #[Url(as: 'profile')]
    public ?string $profileQuery = null;

    /**
     * ID of the most recent import dispatched by THIS wizard instance.
     * Powers the "Download failed rows" header action — null until the
     * first import in the session runs.
     *
     * `#[Locked]` is defence-in-depth: downloadFailedRows() already enforces
     * an ownership check against `Import.user_id`, but locking the property
     * prevents a tampered Livewire payload from even reaching that check
     * with a foreign id.
     */
    #[Locked]
    public ?int $lastImportId = null;

    /**
     * Result of the most recent Step-5 preflight, or null if not run yet for
     * the current file. Shape:
     *   ['total'=>int, 'valid'=>int, 'invalid'=>int,
     *    'errors'=>list<array{row:int, field:string, message:string}>,
     *    'truncated'=>bool].
     *
     * `#[Locked]` because the wizard's submit gate trusts it — a tampered
     * Livewire payload must not be able to fake a clean preflight to bypass
     * the "nothing valid to import" Halt.
     *
     * @var array{total:int, valid:int, invalid:int, errors:list<array{row:int, field:string, message:string}>, truncated:bool, checked?:int, partial?:bool, existing?:int, repeated?:int}|null
     */
    #[Locked]
    public ?array $preflightResult = null;

    protected string $view = 'filament.pages.import-wizard';

    protected static string|\UnitEnum|null $navigationGroup = 'Importation';

    protected static ?int $navigationSort = 10;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrow-up-tray';

    protected static ?string $navigationLabel = 'Import Wizard';

    protected static ?string $title = 'Import Wizard';

    protected static ?string $slug = 'import-wizard';

    /**
     * Admin / super_admin only — the wizard runs imports that affect
     * every tenant, so we keep it off-limits for editors and viewers.
     * Shield auto-discovers this Page for permission generation.
     */
    public static function canAccess(): bool
    {
        $user = auth()->user();
        if ($user === null) {
            return false;
        }

        return $user->hasAnyRole(['super_admin', 'admin']);
    }

    public static function shouldRegisterNavigation(): bool
    {
        // CLI / queue discovery has no authenticated user; keep
        // registration on by default so artisan introspection works.
        if (auth()->guest()) {
            return true;
        }

        return static::canAccess();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $initial = [
            'overwrite_existing' => false,
        ];

        // ?type=boxes — arrive with the entity already chosen. The Import
        // buttons on the resource pages link here rather than carrying their
        // own upload modal, so the operator lands on step 1 with their record
        // type selected instead of picking it again.
        //
        // Validated against IMPORTERS rather than trusted: an unknown or
        // malformed value simply leaves the radio empty, which is the same
        // state as arriving with no parameter at all.
        $requestedType = request()->query('type');
        if (is_string($requestedType) && array_key_exists($requestedType, self::IMPORTERS)) {
            $initial['import_type'] = $requestedType;
        }

        // ?profile=N — preload a saved mapping. We only honour profiles the
        // current user can actually see (owner OR shared in their tenant).
        // A profile carries its own type, so it wins over ?type= when both
        // are given: the mapping would be meaningless against another entity.
        $profile = $this->resolveProfileFromQuery();
        if ($profile instanceof ImportProfile) {
            $initial['starting_profile_id'] = (string) $profile->getKey();
            $initial['import_type'] = $profile->import_type;
            $initial['column_map'] = is_array($profile->column_map) ? $profile->column_map : [];
        }

        $this->form->fill($initial);
    }

    /* ──────────────────────────────────────────────────────────────── */
    /* Schema — the Wizard itself */
    /* ──────────────────────────────────────────────────────────────── */

    /**
     * Default schema name resolved by Filament's `InteractsWithSchemas`
     * trait. Mounting a Page via `Livewire::test()` reads `$this->form`
     * which dispatches to this method.
     */
    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Wizard::make([
                    $this->stepWhat(),
                    $this->stepDownloadTemplate(),
                    $this->stepUpload(),
                    $this->stepPreview(),
                    $this->stepValidate(),
                    $this->stepConfirm(),
                ])
                    // The submit button must SUBMIT the surrounding
                    // <form wire:submit="startImport"> (see the page blade), not
                    // carry its own ->action(). A wizard submitAction WITH an
                    // ->action() closure is rendered as wire:click="mountAction()"
                    // which (a) preventDefault()s the native submit so the form's
                    // wire:submit never fires, and (b) can't resolve a wizard
                    // submitAction as a mountable page action — so clicking it ran
                    // NOTHING and every wizard import silently no-op'd. Rendering it
                    // as a plain type="submit" button lets wire:submit="startImport"
                    // invoke the page method directly (proven to dispatch the batch).
                    ->submitAction(
                        FilamentAction::make('startImport')
                            ->label('Start import')
                            ->color('primary')
                            ->icon('heroicon-o-arrow-up-tray')
                            ->submit('startImport')
                    )
                    ->skippable(false),
            ]);
    }

    /* ──────────────────────────────────────────────────────────────── */
    /* Submit: dispatch the importer */
    /* ──────────────────────────────────────────────────────────────── */

    /**
     * Wizard submit handler. Replicates the dispatch loop of Filament's
     * native `ImportAction` (with .xlsx → CSV transcoding when needed)
     * so the operator's rows go through the same job batch the per-Resource
     * action uses.
     */
    public function startImport(): void
    {
        abort_unless(static::canAccess(), 403);

        // Read the uploaded file from the RAW form state — the same source
        // runPreflight() uses and which is proven to work in the real multi-step
        // wizard. In a Filament wizard, $this->form->getState() (the VALIDATED
        // state) does NOT reliably surface the live TemporaryUploadedFile from an
        // earlier step for this FileUpload — even with storeFiles(false) — so the
        // `instanceof TemporaryUploadedFile` check used to fail and every real
        // submit was silently rejected with "No file uploaded". getRawState()
        // returns the file the operator actually uploaded. We capture + read it
        // FIRST, then call getState() only to validate the rest (the required
        // "confirm" checkbox).
        $rawState = $this->form->getRawState();

        $type = (string) ($rawState['import_type'] ?? '');
        if (! array_key_exists($type, self::IMPORTERS)) {
            $this->notifyDanger('Pick a type in step 1 first.');

            return;
        }

        /** @var TemporaryUploadedFile|array<TemporaryUploadedFile>|null $file */
        $file = $rawState['file'] ?? null;
        if (is_array($file)) {
            $file = reset($file) ?: null;
        }
        if (! $file instanceof TemporaryUploadedFile) {
            $this->notifyDanger('No file uploaded — go back to step 3.');

            return;
        }

        // Materialise the CSV from the live temp file now, before getState()
        // below can move/expire it.
        try {
            $csvPath = $this->materialiseCsv($file, (int) ($rawState['sheet'] ?? 0));
        } catch (\Throwable $throwable) {
            $this->notifyDanger('Could not read the file: ' . $throwable->getMessage());

            return;
        }

        // Validate the rest of the form (enforces the required "confirm"
        // checkbox on the final step); its 'file' value is ignored.
        try {
            $state = $this->form->getState();
        } catch (Halt) {
            return;
        }

        /** @var class-string<Importer> $importerClass */
        $importerClass = self::IMPORTERS[$type];

        // Rows are read from the CSV a chunk at a time by the queued jobs
        // (dispatchImportBatchFromCsv()); only Series, whose rows are reordered
        // parents-first across the whole sheet, are read here in full. Their
        // sheets are small.
        $wholeSheet = $importerClass === SeriesImporter::class;

        try {
            $headers = self::csvHeaderKeys($csvPath);
            $rows = $wholeSheet ? iterator_to_array(self::csvRows($csvPath, $headers), false) : [];
            $hasRows = $wholeSheet ? $rows !== [] : self::csvRows($csvPath, $headers)->valid();
        } catch (\Throwable $throwable) {
            $this->notifyDanger('Could not parse the file rows: ' . $throwable->getMessage());

            return;
        }

        // Guard against a header-only / fully-empty file. Dispatching with
        // zero rows wastes a queue batch and makes the finally() severity
        // chain mislabel the result (0 failed === 0 total → danger branch).
        if (! $hasRows) {
            $this->notifyDanger(
                'The file contains no data rows — check that it has at least one row beyond the header.'
            );

            return;
        }

        // Prefer the operator's edited column_map from form state; fall
        // back to a fresh auto-guess if nothing was set (e.g. file was
        // uploaded after Step 4 was last rendered).
        $columnMap = $state['column_map'] ?? null;
        if (! is_array($columnMap) || $columnMap === []) {
            $columnMap = self::wizardColumnMap($importerClass, $headers);
        }
        /** @var array<string, string|null> $columnMap */
        $missing = self::findMissingRequiredColumns($importerClass, $columnMap);
        if ($missing !== []) {
            $this->notifyDanger(
                'Missing required columns: ' . implode(', ', $missing) . '.'
            );

            return;
        }

        // Defensive diagnostic: record any spreadsheet column the importer does
        // not consume, so a differently-shaped future file surfaces a clear
        // "this column was ignored" line in the import log instead of silently
        // dropping data. Does not block the import (extra columns are allowed).
        self::logUnrecognisedHeaders($importerClass, $headers, $columnMap, 'wizard');

        $options = [
            'skip_duplicates' => ! (bool) ($state['overwrite_existing'] ?? false),
            // The repository selected in the top bar when the import was
            // started. The import runs in a queued job with no session,
            // so without it a box with no batch only had the user's
            // default repository to go by — none, for "All repositories".
            'repository_id' => app(ActiveRepository::class)->id(),
        ];

        try {
            if ($wholeSheet) {
                $importId = $this->dispatchImportBatch(
                    importerClass: $importerClass,
                    fileName: $file->getClientOriginalName(),
                    filePath: $csvPath,
                    rows: $rows,
                    columnMap: $columnMap,
                    options: $options,
                );
                $rowCount = count($rows);
            } else {
                [$importId, $rowCount] = $this->dispatchImportBatchFromCsv(
                    importerClass: $importerClass,
                    fileName: $file->getClientOriginalName(),
                    csvPath: $csvPath,
                    columnMap: $columnMap,
                    options: $options,
                );
            }
        } catch (\Throwable $throwable) {
            $this->notifyDanger('Import dispatch failed: ' . $throwable->getMessage());

            return;
        }

        // Persist the mapping as a reusable profile if the operator asked
        // for it — and stamp `last_used_at` / `use_count` on a profile we
        // started FROM, so the dropdown sort surfaces recent picks first.
        $savedProfile = $this->maybeSaveProfile($state, $type, $columnMap);
        $this->maybeMarkStartingProfileUsed($state, $savedProfile);

        Notification::make()
            ->title('Import started')
            ->body(sprintf('Queued %d rows of %s. When it finishes, a notification appears under the bell icon in the top bar, with a link to the failed rows if there are any.', $rowCount, $type))
            ->success()
            ->send();

        // Reset the wizard to step 1 by clearing state — we intentionally do
        // not redirect to a Filament Imports resource URL because that route
        // may not be registered in this panel, and accepting any user-shaped
        // URL here would be an open-redirect risk.
        $this->data = [];
        $this->form->fill(['overwrite_existing' => false]);

        // Surface the Import ID on the page so the "Download failed rows"
        // header action becomes visible once the batch has produced any
        // failure records. The action polls the model on click; we don't
        // need to know failure count synchronously at dispatch time.
        $this->lastImportId = (int) $importId;
    }

    /* ──────────────────────────────────────────────────────────────── */
    /* RFQ §3.1.3 — "downloadable CSV error report" header action */
    /* ──────────────────────────────────────────────────────────────── */

    /**
     * The importer's columns this wizard does not offer (see
     * {@see DocumentImporter::WIZARD_HIDDEN_COLUMNS}).
     *
     * @param class-string<Importer> $importerClass
     * @return list<string>
     */
    public static function wizardHiddenColumns(string $importerClass): array
    {
        return defined($importerClass . '::WIZARD_HIDDEN_COLUMNS') ? constant($importerClass . '::WIZARD_HIDDEN_COLUMNS') : [];
    }

    /**
     * {@see guessColumnMap()} without the columns the wizard does not offer, so
     * a sheet that still has, say, a "Seal Number" column does not import it.
     *
     * @param class-string<Importer> $importerClass
     * @param array<int, string> $excelHeaders
     * @return array<string, string|null>
     */
    public static function wizardColumnMap(string $importerClass, array $excelHeaders): array
    {
        return array_diff_key(
            self::guessColumnMap($importerClass, $excelHeaders),
            array_flip(self::wizardHiddenColumns($importerClass)),
        );
    }

    /**
     * Stream `failed_import_rows` for the wizard's most recent batch as a
     * UTF-8 CSV with the original row data + the validation error message.
     *
     * Security: gated on `static::canAccess()` and on the Import row's
     * `user_id` matching the current user — operators cannot probe other
     * users' failed-row sets by guessing IDs. Streamed (not buffered) so
     * a 50 000-row failure dump doesn't sit in memory.
     */
    public function downloadFailedRows(): StreamedResponse
    {
        abort_unless(static::canAccess(), 403);
        abort_if($this->lastImportId === null, 404, 'No recent import to download failures for.');

        /** @var Import|null $import */
        $import = Import::query()->find($this->lastImportId);
        abort_if($import === null, 404, 'Import not found.');

        $user = auth()->user();
        abort_if($user === null || (int) $import->user_id !== (int) $user->getKey(), 403);

        $filename = sprintf('failed_import_rows_%d_%s.csv', $this->lastImportId, now()->format('Ymd_His'));

        return response()->streamDownload(function () use ($import): void {
            $out = fopen('php://output', 'wb');
            // UTF-8 BOM for Excel compatibility on Windows / Maltese accents.
            fwrite($out, "\xEF\xBB\xBF");

            // CSV formula injection defence (OWASP CWE-1236): cells beginning
            // with =/+/-/@ are interpreted as formulas by Excel/LibreOffice/
            // Sheets. Prefix a single quote so the cell stays literal text.
            // We also guard against leading TAB/CR/LF which Excel treats as
            // field-start tricks — checked against the RAW string (NOT the
            // trimmed one) because ltrim() strips them before we'd see them.
            $sanitizeForCsv = static function (string $value): string {
                if ($value === '') {
                    return $value;
                }
                $firstRaw = $value[0];
                if (in_array($firstRaw, ["\t", "\r", "\n"], true)) {
                    return "'" . $value;
                }
                $trimmed = ltrim($value);
                $firstTrimmed = $trimmed[0] ?? '';
                if (in_array($firstTrimmed, ['=', '+', '-', '@'], true)) {
                    return "'" . $value;
                }

                return $value;
            };

            $first = true;
            $import->failedRows()->chunk(500, function ($rows) use ($out, &$first, $sanitizeForCsv): void {
                foreach ($rows as $row) {
                    $rawData = $row->getAttribute('data');
                    $data = is_array($rawData) ? $rawData : (array) json_decode((string) $rawData, true);
                    // Bug #22 (hardening) — the reserved absolute-row key is an
                    // internal identity aid injected before dispatch, not operator
                    // data; keep it out of the failed-rows export.
                    unset($data[DocumentImporter::SOURCE_ROW_KEY]);
                    if ($first) {
                        // Headers (operator-supplied column names from the
                        // uploaded xlsx) ALSO need the sanitiser — a
                        // malicious header like '=cmd|...' would otherwise
                        // execute when the export is opened.
                        fputcsv(
                            $out,
                            array_merge(
                                array_map(
                                    static fn ($k): string => $sanitizeForCsv((string) $k),
                                    array_keys($data),
                                ),
                                ['_validation_error'],
                            ),
                            escape: '\\'
                        );
                        $first = false;
                    }
                    fputcsv(
                        $out,
                        array_merge(
                            array_map(
                                static fn ($v): string => $sanitizeForCsv(
                                    is_scalar($v) ? (string) $v : (string) json_encode($v),
                                ),
                                $data,
                            ),
                            [$sanitizeForCsv((string) $row->getAttribute('validation_error'))],
                        ),
                        escape: '\\'
                    );
                }
            });

            if ($first) {
                // No failed rows yet — emit a single header row so the file is well-formed.
                fputcsv($out, ['_no_failed_rows'], escape: '\\');
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function guessColumnMap(string $importerClass, array $excelHeaders, array $extraSynonyms = []): array
    {
        $lowerExcel = [];
        foreach ($excelHeaders as $h) {
            $lowerExcel[mb_strtolower(trim($h))] = $h;
        }

        // Each column guesses on its own, and more than one can land on the same
        // header — the guess lists, the synonyms table and the fuzzy tier all
        // overlap. Left unarbitrated that is a silent mis-fill: on the documents
        // sheet the DOCUMENT's own `identifier` claims "Authority Identifier"
        // through the shared synonyms table, so every document would be filed
        // under its creator's code.
        //
        // So the claims are collected with the tier that produced them and the
        // strongest one wins the header: an exact match beats a synonym, a
        // synonym beats a resemblance. A column that loses is left unmapped,
        // which is the honest answer — that header belongs to another column,
        // and the operator can still map it by hand on the preview step.
        $map = [];
        $claims = [];

        foreach ($importerClass::getColumns() as $column) {
            $name = $column->getName();

            // Hide the headers this column is not allowed to claim, so it looks
            // for its next best match instead of winning one that is not its own.
            $available = $lowerExcel;
            foreach (self::NEVER_CLAIMS[$importerClass][$name] ?? [] as $banned) {
                unset($available[$banned]);
            }

            [$header, $tier] = self::guessSingleColumnWithTier($column, $available, $extraSynonyms);
            $map[$name] = $header;

            if ($header === null) {
                continue;
            }

            // Ties keep the first column declared, so the outcome does not
            // depend on array ordering changing underfoot.
            if (! isset($claims[$header]) || $tier < $claims[$header]['tier']) {
                $claims[$header] = ['tier' => $tier, 'field' => $name];
            }
        }

        foreach ($map as $name => $header) {
            if ($header !== null && $claims[$header]['field'] !== $name) {
                $map[$name] = null;
            }
        }

        return $map;
    }

    /**
     * @param class-string<Importer> $importerClass
     * @param array<string, string|null> $columnMap
     * @return array<int, string>
     */
    public static function findMissingRequiredColumns(string $importerClass, array $columnMap): array
    {
        $missing = [];
        foreach ($importerClass::getColumns() as $column) {
            if (! $column->isMappingRequired()) {
                continue;
            }
            if (blank($columnMap[$column->getName()] ?? null)) {
                $missing[] = (string) ($column->getLabel() ?? $column->getName());
            }
        }

        return $missing;
    }

    /**
     * Log (to the dedicated `import` channel) any spreadsheet header the importer
     * will NOT consume — the columns whose data silently never reaches the model.
     *
     * Purely diagnostic and non-blocking: extra columns are always permitted, but
     * a differently-shaped future sample (a renamed or added column the guesser
     * does not know) then leaves a clear "ignored column" trail in
     * storage/logs/import-*.log instead of dropping data unnoticed.
     *
     * @param array<int, string> $headers
     * @param array<string, string|null> $columnMap column name => matched header
     */
    public static function logUnrecognisedHeaders(string $importerClass, array $headers, array $columnMap, string $context): void
    {
        $ignored = self::unrecognisedHeaders($headers, $columnMap);

        if ($ignored === []) {
            return;
        }

        Log::channel('import')->warning(
            'Import: spreadsheet columns not recognised by the importer — their data was NOT imported.',
            [
                'context' => $context,
                'importer' => $importerClass,
                'ignored_columns' => $ignored,
            ],
        );
    }

    /**
     * The spreadsheet headers no importer field consumes — the columns whose
     * data silently never reaches the model.
     *
     * Shared by the log trail and the mapping step's on-screen warning so the
     * two can never disagree about what is being dropped.
     *
     * Blank headers are excluded: a trailing empty column in the sheet is not a
     * column the operator forgot to map, and listing it would be noise.
     *
     * @param array<int, string|null> $headers
     * @param array<string, string|null> $columnMap column name => matched header
     * @return array<int, string>
     */
    public static function unrecognisedHeaders(array $headers, array $columnMap): array
    {
        $claimed = array_filter(array_values($columnMap), static fn ($h): bool => $h !== null && $h !== '');
        $present = array_filter(
            $headers,
            static fn ($h): bool => $h !== null && trim((string) $h) !== '',
        );

        return array_values(array_diff($present, $claimed));
    }

    /**
     * The mapping step's warning about columns the importer will not consume.
     *
     * Empty string when there is nothing to say, so the placeholder collapses
     * rather than showing an empty box on the common case.
     *
     * @param array<int, string|null> $headers
     * @param array<string, string|null> $columnMap
     */
    public static function renderIgnoredColumns(array $headers, array $columnMap): string
    {
        $ignored = self::unrecognisedHeaders($headers, $columnMap);

        if ($ignored === []) {
            return '';
        }

        return '<p class="text-sm font-medium text-warning-600">'
            . 'These columns of your file are <strong>not</strong> being imported: <code>'
            . e(implode(', ', $ignored))
            . '</code>. That is fine for columns you keep for your own reference. '
            . 'If one of them should end up in the archive, map it above.</p>';
    }

    /**
     * The hints for one entity, keyed by the header that entity's template
     * currently carries — so a renamed column keeps its explanation.
     *
     * @return array<string, string> header => hint
     */
    public static function columnHintsFor(string $entity): array
    {
        $hints = [];

        foreach (self::HINTS[$entity] ?? [] as $field => $hint) {
            $hints[ColumnLabels::get($entity, $field)] = $hint;
        }

        return $hints;
    }

    /**
     * Every hint across every entity, keyed by current header.
     *
     * Headers are not unique across templates ("Notes" appears on several), so
     * this collapses them; it is fine for the callers that only ask "is there a
     * hint for this header", but the template step uses columnHintsFor() so each
     * template gets its own entity's wording.
     *
     * @return array<string, string> header => hint
     */
    public static function columnHints(): array
    {
        $hints = [];

        foreach (array_keys(self::HINTS) as $entity) {
            $hints = [...$hints, ...self::columnHintsFor($entity)];
        }

        return $hints;
    }

    /* ──────────────────────────────────────────────────────────────── */
    /* Compat shims for legacy callers (tests, blade includes) */
    /* ──────────────────────────────────────────────────────────────── */
    #[\Deprecated(message: <<<'TXT'
    Use {@see TemplateGenerator::download()} directly. Kept
     for the few blade snippets that still call `$page->downloadTemplate`.
    TXT)]
    public function downloadTemplate(string $entity): StreamedResponse
    {
        abort_unless(static::canAccess(), 403);

        return TemplateGenerator::download($entity);
    }

    /**
     * Used only by tests / external callers wanting a quick "where would
     * this importer's UI live" URL.
     *
     * @param class-string $resource
     */
    public static function importerUrl(string $resource): string
    {
        if (! class_exists($resource)) {
            return '#';
        }
        if (! method_exists($resource, 'getUrl')) {
            return '#';
        }

        /** @phpstan-ignore-next-line */
        return $resource::getUrl('index');
    }

    /**
     * Re-parse the uploaded file in full and validate every row against the
     * importer's column rules, storing the summary in {@see $preflightResult}.
     */
    public function runPreflight(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->preflightResult = null;

        // Read the CURRENT wizard state WITHOUT validating the whole form.
        // getState() would validate every step's fields — including the
        // required "confirm" checkbox on the final Confirm step, which is still
        // empty while the operator is on the Validate step — so it threw a Halt
        // that this method silently swallowed, making the "Run validation"
        // button appear dead and blocking the wizard. getRawState() reads the
        // state the operator has entered so far without triggering validation.
        $state = $this->form->getRawState();

        $type = (string) ($state['import_type'] ?? '');
        if (! array_key_exists($type, self::IMPORTERS)) {
            $this->notifyDanger('Pick a type in step 1 first.');

            return;
        }

        /** @var TemporaryUploadedFile|array<TemporaryUploadedFile>|null $file */
        $file = $state['file'] ?? null;
        if (is_array($file)) {
            $file = reset($file) ?: null;
        }
        if (! $file instanceof TemporaryUploadedFile) {
            $this->notifyDanger('No file uploaded — go back to step 3.');

            return;
        }

        try {
            $csvPath = $this->materialiseCsv($file, (int) ($state['sheet'] ?? 0));
            $headers = self::csvHeaderKeys($csvPath);
        } catch (\Throwable $throwable) {
            $this->notifyDanger('Could not read the file: ' . $throwable->getMessage());

            return;
        }

        /** @var class-string<Importer> $importerClass */
        $importerClass = self::IMPORTERS[$type];

        $columnMap = $state['column_map'] ?? null;
        if (! is_array($columnMap) || $columnMap === []) {
            $columnMap = self::wizardColumnMap($importerClass, $headers);
        }
        /** @var array<string, string|null> $columnMap */
        // Rows streamed from the CSV: a big sheet held in memory in full is what
        // made the wizard fail (client 2026-10-12). Series are the exception,
        // as in startImport(): parents first, across the whole (small) sheet.
        $rows = self::csvRows($csvPath, $headers);
        if ($importerClass === SeriesImporter::class) {
            $rows = self::seriesRowsInImportOrder($rows, $columnMap);
        }

        /** @var User $user */
        $user = auth()->user();
        $this->preflightResult = self::checkRows($importerClass, $rows, $columnMap, [
            'skip_duplicates' => ! (bool) ($state['overwrite_existing'] ?? false),
            'repository_id' => app(ActiveRepository::class)->id(),
        ], $user);

        $r = $this->preflightResult;

        // An empty sheet is not a pass. Without this branch the notification
        // read "Validation complete — 0 of 0 rows pass. 0 would fail." in
        // green, which is exactly how a clean file looks: the operator has no
        // way to tell the blank template from a filled-in one.
        if ($r['total'] === 0) {
            Notification::make()
                ->title('No data rows found')
                ->body('The header row was read, but there is nothing under it. Check that you uploaded the filled-in sheet rather than the blank template, and that the right sheet is selected in step 3.')
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Validation complete')
            ->body(sprintf('%d of %d rows pass. %d would fail.', $r['valid'], $r['total'], $r['invalid']))
            ->color($r['invalid'] === 0 ? 'success' : 'warning')
            ->send();
    }

    /**
     * Check rows for format AND against the archive: each row that passes the
     * column rules is also run through the importer itself, and undone.
     *
     * @param class-string<Importer> $importerClass
     * @param iterable<int, array<string, string>> $rows
     * @param array<string, string|null> $columnMap
     * @param array<string, mixed> $options the options the import will get
     * @return array{total:int, valid:int, invalid:int, errors:list<array{row:int, field:string, message:string}>, truncated:bool, checked:int, partial:bool, existing:int, repeated:int}
     */
    public static function checkRows(string $importerClass, iterable $rows, array $columnMap, array $options, User $user, float $seconds = 20.0): array
    {
        $rehearsal = new ImportRehearsal($importerClass, $columnMap, $options, $user, $seconds);
        $result = $rehearsal->run(fn (): array => self::validateRows($importerClass, $rows, $columnMap, $rehearsal));

        return [
            ...$result,
            'checked' => $rehearsal->checked,
            'partial' => $rehearsal->stopped,
            'existing' => $rehearsal->existing,
            'repeated' => $rehearsal->repeated,
        ];
    }

    /**
     * Validate every mapped row against the importer's per-column data rules.
     * Pure + static so it is trivially unit-testable without a Livewire mount.
     *
     * @param class-string<Importer> $importerClass
     * @param iterable<int, array<string, string>> $rows CSV rows keyed by Excel header (a generator for big sheets)
     * @param array<string, string|null> $columnMap importerField → Excel header
     * @return array{total:int, valid:int, invalid:int, errors:list<array{row:int, field:string, message:string}>, truncated:bool}
     */
    public static function validateRows(string $importerClass, iterable $rows, array $columnMap, ?ImportRehearsal $rehearsal = null): array
    {
        // Collect the scalar / Rule-object data rules per importer field,
        // dropping Closure rules (relationship-existence checks) that need a
        // bound Importer/record context we don't have at preflight time.
        $rulesByField = [];
        $labels = [];
        $columnsByField = [];
        foreach ($importerClass::getColumns() as $column) {
            $name = $column->getName();
            $labels[$name] = (string) ($column->getLabel() ?? $name);
            $columnsByField[$name] = $column;

            try {
                $rules = $column->getDataValidationRules();
            } catch (\Throwable) {
                continue;
            }
            $scalar = array_values(array_filter(
                $rules,
                static fn ($rule): bool => is_string($rule) || is_array($rule) || $rule instanceof ValidationRule,
            ));
            if ($scalar !== []) {
                $rulesByField[$name] = $scalar;
            }
        }

        // Reverse the column map so we can project each Excel-keyed row onto
        // the importer field names the rules are keyed by.
        $headerToField = [];
        foreach ($columnMap as $field => $header) {
            if (filled($header)) {
                $headerToField[(string) $header] = (string) $field;
            }
        }

        $total = 0;
        $invalid = 0;
        $errors = [];
        $truncated = false;

        foreach ($rows as $index => $row) {
            $total++;
            $mapped = [];
            foreach ($row as $header => $value) {
                $field = $headerToField[(string) $header] ?? null;
                if ($field === null) {
                    continue;
                }
                // Apply the column's cast (castStateUsing / boolean / array
                // separator) BEFORE validating, exactly as the real importer
                // does — otherwise the preflight validates the raw cell and
                // reports FALSE errors for values the import would normalise
                // into the valid set (e.g. "Notary" → INSTITUTION for an
                // in:PERSON,INSTITUTION rule). Some casts need a bound importer
                // context and may throw here; fall back to the raw value.
                $cast = $value;
                if (isset($columnsByField[$field])) {
                    try {
                        $cast = $columnsByField[$field]->castState($value);
                    } catch (\Throwable) {
                        $cast = $value;
                    }
                }
                $mapped[$field] = $cast;
            }

            $validator = Validator::make($mapped, $rulesByField, [], $labels);
            $problems = $validator->errors()->messages();
            if ($problems === []) {
                if ($importerClass === DocumentImporter::class) {
                    $row[DocumentImporter::SOURCE_ROW_KEY] = (string) $index;
                }
                $refusal = $rehearsal?->problemWith($row);
                if ($refusal === null) {
                    continue;
                }
                $problems = ['Archive check' => [$refusal]];
            }

            $invalid++;
            if ($truncated) {
                continue;
            }
            // +2: spreadsheet row number (1-based + header row).
            $rowNumber = $index + 2;
            foreach ($problems as $field => $messages) {
                foreach ((array) $messages as $message) {
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => $labels[$field] ?? (string) $field,
                        'message' => (string) $message,
                    ];
                    if (count($errors) >= self::PREFLIGHT_MAX_ERRORS) {
                        $truncated = true;
                        break 2;
                    }
                }
            }
        }

        return [
            'total' => $total,
            'valid' => $total - $invalid,
            'invalid' => $invalid,
            'errors' => $errors,
            'truncated' => $truncated,
        ];
    }

    /**
     * The header row, de-duplicated (see readCsvForImport()).
     *
     * @return array<int, string>
     */
    public static function csvHeaderKeys(string $csvAbsPath): array
    {
        $h = self::openCsv($csvAbsPath);

        try {
            $first = self::nextCsvRecord($h) ?? [];
        } finally {
            fclose($h);
        }

        $rawHeaders = array_map(static fn ($v): string => (string) ($v ?? ''), $first);

        return array_map(static fn ($k): string => (string) $k, SpreadsheetHeaders::dedupe($rawHeaders));
    }

    /**
     * The data rows one at a time, keyed by $headers. With $byteOffset the
     * read starts there (a chunk start from csvChunks()) instead of after the
     * header row.
     *
     * @param array<int, string> $headers
     * @return \Generator<int, array<string, string>>
     */
    public static function csvRows(string $csvAbsPath, array $headers, ?int $byteOffset = null): \Generator
    {
        $h = self::openCsv($csvAbsPath);

        try {
            if ($byteOffset !== null) {
                fseek($h, $byteOffset);
            } else {
                self::nextCsvRecord($h); // header
            }
            while (($record = self::nextCsvRecord($h)) !== null) {
                $row = [];
                foreach ($headers as $i => $key) {
                    // Undo the formula guard our own exports add, so an exported
                    // sheet re-imports with its values unchanged.
                    $row[$key] = ReportRenderer::restoreCsvCell((string) ($record[$i] ?? ''));
                }
                yield $row;
            }
        } finally {
            fclose($h);
        }
    }

    /**
     * Count the data rows and note where every chunk of $size rows starts,
     * without keeping any row in memory.
     *
     * @return array{0:int, 1:list<array{offset:int, first:int, length:int}>}
     */
    public static function csvChunks(string $csvAbsPath, int $size): array
    {
        $h = self::openCsv($csvAbsPath);
        $chunks = [];
        $count = 0;

        try {
            self::nextCsvRecord($h); // header
            while (true) {
                $offset = (int) ftell($h);
                if (self::nextCsvRecord($h) === null) {
                    break;
                }
                if ($count % $size === 0) {
                    $chunks[] = ['offset' => $offset, 'first' => $count, 'length' => $size];
                }
                $count++;
            }
        } finally {
            fclose($h);
        }

        if ($chunks !== []) {
            $last = array_key_last($chunks);
            $chunks[$last]['length'] = $count - $chunks[$last]['first'];
        }

        return [$count, $chunks];
    }

    /**
     * @return array<int, FilamentAction>
     */
    protected function getHeaderActions(): array
    {
        return [
            FilamentAction::make('downloadFailedRows')
                ->label('Download failed rows (CSV)')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('warning')
                ->visible(fn (): bool => $this->lastImportId !== null)
                ->action(fn () => $this->downloadFailedRows()),
        ];
    }

    /**
     * Resolve `?profile=N` (or `$starting_profile_id`) into an actual
     * {@see ImportProfile} the current user is allowed to see. Returns
     * null if the id is missing, malformed, soft-deleted, or out of the
     * user's repository.
     */
    protected function resolveProfileFromQuery(): ?ImportProfile
    {
        $raw = $this->profileQuery;
        if ($raw === null || $raw === '' || ! ctype_digit((string) $raw)) {
            return null;
        }

        /** @var User|null $user */
        $user = auth()->user();
        if ($user === null) {
            return null;
        }

        return ImportProfile::query()
            ->accessibleBy($user)
            ->whereKey((int) $raw)
            ->first();
    }

    /**
     * Persist the operator's column_map as a reusable {@see ImportProfile}
     * if they ticked "Save as profile" on step 5. Returns the saved profile
     * (or null if nothing was saved) so callers can correlate it with
     * `starting_profile_id` for markUsed bookkeeping.
     *
     * @param array<string, mixed> $state
     * @param array<string, string|null> $columnMap
     */
    protected function maybeSaveProfile(array $state, string $type, array $columnMap): ?ImportProfile
    {
        if (! ($state['save_as_profile'] ?? false)) {
            return null;
        }
        $name = trim((string) ($state['save_as_profile_name'] ?? ''));
        if ($name === '') {
            return null;
        }
        $user = auth()->user();
        if ($user === null) {
            return null;
        }

        /** @var User $user */
        try {
            $profile = ImportProfile::query()->create([
                'user_id' => (int) $user->getKey(),
                'repository_id' => $user->default_repository_id,
                'name' => mb_substr($name, 0, 191),
                'description' => null,
                'import_type' => $type,
                'column_map' => $columnMap,
                'synonyms' => null,
                'is_shared' => (bool) ($state['save_as_profile_shared'] ?? false),
            ]);
        } catch (\Throwable $throwable) {
            Notification::make()
                ->title('Could not save profile')
                ->body($throwable->getMessage())
                ->warning()
                ->send();

            return null;
        }

        Notification::make()
            ->title('Profile saved')
            ->body(sprintf('"%s" is available next time you import %s.', $profile->name, $type))
            ->success()
            ->send();

        return $profile;
    }

    /**
     * If the operator started from a saved profile, bump its `last_used_at`
     * + `use_count` so the dropdown in Step 1 sorts the most-recent picks
     * to the top.
     *
     * @param array<string, mixed> $state
     */
    protected function maybeMarkStartingProfileUsed(array $state, ?ImportProfile $newProfile): void
    {
        $startingId = $state['starting_profile_id'] ?? null;
        if ($startingId === null || $startingId === '' || ! ctype_digit((string) $startingId)) {
            return;
        }
        // Don't double-count: if we just created a NEW profile, we already
        // initialized its use_count at 0 and it's not the same record.
        $startingProfile = ImportProfile::query()->find((int) $startingId);
        if ($startingProfile === null) {
            return;
        }
        if ($newProfile instanceof ImportProfile && (int) $newProfile->getKey() === (int) $startingProfile->getKey()) {
            return;
        }
        $startingProfile->markUsed();
    }

    /* ──── Step 1: what are you importing? ───────────────────────── */

    protected function stepWhat(): Step
    {
        return Step::make('What are you importing?')
            ->description('Pick the entity. Import what the rows point to first: Subseries → Authorities → Locations → Batches → Boxes → Documents. A document row needs its Subseries, Authority and NRA Location code to exist already; a missing batch is created.')
            ->icon('heroicon-o-queue-list')
            ->schema([
                Radio::make('import_type')
                    ->label('Type of records')
                    ->options([
                        'accessions' => 'New Accession (bottom-up: one row = one Document, auto-creates Authority / Accession / Batch / Box)',
                        'series' => 'Subseries (record types: R / REG / RWL / O)',
                        'authorities' => 'Authorities (notaries — 808 in production sample)',
                        'locations' => 'Locations (physical/logical hierarchy)',
                        'batches' => 'Batches (numbered groupings)',
                        'boxes' => 'Boxes (physical containers)',
                        'documentTypes' => 'Document Types (controlled vocabulary — import BEFORE documents)',
                        'documents' => 'Documents (the main entity — 3,113 rows in sample)',
                        'volumes' => 'Volumes (the physical volumes inside a document)',
                    ])
                    ->descriptions([
                        'accessions' => 'Primary path for new accessions and mass batch-list import. One row per document; every ancestor is resolved or created automatically. Depends on: Subseries (must already exist).',
                        'series' => 'Depends on: nothing — import this first.',
                        'authorities' => 'Depends on: nothing.',
                        'locations' => 'Depends on: a matching Location Type, and the repository code if the location belongs to one repository (left blank, the location is shared by every repository) — the "type" column must be one of the configured location types (built-in ones like room / shelf / showcase always work). Parents must be imported before their children (re-run after fixing order if parent not found).',
                        'batches' => 'Depends on: at least one Repository.',
                        'boxes' => 'Depends on: the Batches and the location codes named in the rows. Import the RAS parent boxes first, then the boxes inside them. In "parent_box_number" put the parent RAS box\'s NUMBER (e.g. "1") or its barcode — every IN_SITU / NRA box needs a RAS parent. "Location" is a location CODE (e.g. "SHELF-A3"), not the room name.',
                        'documentTypes' => 'Depends on: nothing. Import this BEFORE documents — the documents sheet links each row to a Document Type by its Identifier.',
                        'documents' => 'Depends on: Subseries + Authorities + the NRA Location codes used. Document Types are matched by identifier or name (an unknown one is kept as text); a missing batch is created, and the box is matched or created inside it.',
                        'volumes' => 'Depends on: Documents — each row is matched to its document by "Document Identifier", so import the documents first.',
                    ])
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (Set $set): void {
                        // Reset profile + map when the operator switches entity:
                        // a profile is type-specific, so the previous choice is
                        // no longer valid for the new type.
                        $set('starting_profile_id', null);
                        $set('column_map', []);
                        // A cached preflight is keyed to a (type, file, map)
                        // tuple; invalidate it when any of those change.
                        $this->preflightResult = null;
                    }),

                Select::make('starting_profile_id')
                    ->label('Start from a saved profile')
                    ->helperText('Optional — pick a previously-saved column mapping. Leave empty to use auto-guess.')
                    ->placeholder('— Start from scratch (use auto-guess) —')
                    ->options(fn (Get $get): array => self::profileOptionsFor((string) ($get('import_type') ?? '')))
                    ->visible(fn (Get $get): bool => filled($get('import_type')) && self::profileOptionsFor((string) $get('import_type')) !== [])
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(function ($state, Set $set): void {
                        if (! is_string($state) && ! is_int($state)) {
                            $set('column_map', []);

                            return;
                        }
                        if (! ctype_digit((string) $state)) {
                            $set('column_map', []);

                            return;
                        }
                        $user = auth()->user();
                        if ($user === null) {
                            return;
                        }
                        /** @var User $user */
                        $profile = ImportProfile::query()
                            ->accessibleBy($user)
                            ->whereKey((int) $state)
                            ->first();
                        if ($profile === null) {
                            return;
                        }
                        $set('import_type', $profile->import_type);
                        $set('column_map', is_array($profile->column_map) ? $profile->column_map : []);
                    }),
            ]);
    }

    /**
     * List the profiles the current user can see for a given import_type,
     * sorted by recency (last_used_at desc, then created_at desc). Returns
     * a [id => label] map ready to feed a Select.
     *
     * @return array<string, string>
     */
    protected static function profileOptionsFor(string $importType): array
    {
        if (! array_key_exists($importType, self::IMPORTERS)) {
            return [];
        }
        $user = auth()->user();
        if ($user === null) {
            return [];
        }

        /** @var User $user */
        return ImportProfile::query()
            ->accessibleBy($user)
            ->ofType($importType)
            ->orderByRaw('last_used_at IS NULL') // non-null first
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get(['id', 'name', 'use_count'])
            ->mapWithKeys(fn (ImportProfile $p): array => [
                (string) $p->getKey() => $p->use_count > 0
                    ? sprintf('%s (used %dx)', $p->name, $p->use_count)
                    : $p->name,
            ])
            ->all();
    }

    /* ──── Step 2: download the template ─────────────────────────── */

    protected function stepDownloadTemplate(): Step
    {
        return Step::make('Download the template')
            ->description('Get a blank Excel file with the exact column headers we expect.')
            ->icon('heroicon-o-arrow-down-tray')
            ->schema([
                Placeholder::make('template_info')
                    ->label('What this template contains')
                    ->content(function (Get $get): HtmlString {
                        $type = (string) ($get('import_type') ?? '');
                        if ($type === '' || ! array_key_exists($type, self::TEMPLATE_KEYS)) {
                            return new HtmlString('<em>Choose a type in step 1 first.</em>');
                        }
                        $entity = self::TEMPLATE_KEYS[$type];
                        $headers = TemplateGenerator::headersFor($entity);

                        $hints = self::columnHintsFor($entity);
                        $items = '';
                        foreach ($headers as $h) {
                            if ($h === '') {
                                $items .= '<li><em>(blank column)</em></li>';

                                continue;
                            }
                            $label = '<strong>' . e($h) . '</strong>';
                            $hint = isset($hints[$h]) ? ' — ' . e($hints[$h]) : '';
                            $items .= '<li>' . $label . $hint . '</li>';
                        }

                        return new HtmlString(
                            '<p class="text-sm">The template has '
                            . count($headers)
                            . ' columns — here is what goes in each:</p>'
                            . '<ul class="mt-2 list-disc pl-5 text-sm space-y-1">'
                            . $items
                            . '</ul>'
                        );
                    }),

                SchemaActions::make([
                    FilamentAction::make('download_template')
                        ->label('Download template')
                        ->icon('heroicon-o-arrow-down-tray')
                        ->color('gray')
                        ->visible(fn (Get $get): bool => filled($get('import_type')))
                        ->action(function (Get $get): ?StreamedResponse {
                            $type = (string) ($get('import_type') ?? '');
                            if (! array_key_exists($type, self::TEMPLATE_KEYS)) {
                                return null;
                            }

                            return TemplateGenerator::download(self::TEMPLATE_KEYS[$type]);
                        }),
                ]),
            ]);
    }

    /* ──── Step 3: upload your filled file ───────────────────────── */

    protected function stepUpload(): Step
    {
        return Step::make('Upload your filled file')
            ->description('Drop in the .xlsx or .csv file. Files up to 50 MB are accepted.')
            ->icon('heroicon-o-document-arrow-up')
            ->schema([
                FileUpload::make('file')
                    ->label('Spreadsheet file')
                    ->acceptedFileTypes([
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'application/vnd.ms-excel',
                        'text/csv',
                        'application/csv',
                        'text/plain',
                    ])
                    ->maxSize(50 * 1024)
                    // storeFiles(false): keep the upload as a raw
                    // TemporaryUploadedFile instead of persisting it. startImport()
                    // materialises its OWN CSV under imports/ (referenced by
                    // Import::file_path); letting Filament ALSO persist the raw
                    // upload would leave a second, unreferenced orphan copy on disk
                    // AND dehydrate the value to a string, breaking startImport().
                    ->storeFiles(false)
                    ->disk('local')
                    ->directory('imports')
                    ->visibility('private')
                    ->preserveFilenames()
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (Get $get, Set $set): void {
                        // A new/replaced file invalidates any cached preflight.
                        $this->preflightResult = null;
                        // When a file is uploaded (or replaced), seed the
                        // column_map from auto-guess UNLESS the operator
                        // already loaded one from a saved profile.
                        $existing = $get('column_map');
                        if (is_array($existing) && $existing !== []) {
                            return;
                        }
                        $type = (string) ($get('import_type') ?? '');
                        if (! array_key_exists($type, self::IMPORTERS)) {
                            return;
                        }
                        $info = $this->parseFilePreview($get('file'), (int) ($get('sheet') ?? 0));
                        if ($info === null) {
                            return;
                        }
                        $set('column_map', self::wizardColumnMap(self::IMPORTERS[$type], $info['headers']));
                    }),

                Select::make('sheet')
                    ->label('Sheet to import')
                    ->helperText('Detected multiple worksheets — pick the one with your data.')
                    ->options(function (Get $get): array {
                        $file = $get('file');
                        $sheets = self::detectSheetNames($file);
                        if (count($sheets) <= 1) {
                            return [];
                        }

                        return array_combine(
                            array_map(strval(...), array_keys($sheets)),
                            $sheets,
                        );
                    })
                    ->visible(fn (Get $get): bool => count(self::detectSheetNames($get('file'))) > 1)
                    ->live()
                    ->afterStateUpdated(function (Get $get, Set $set): void {
                        // Sheet change → re-guess unless a profile is in use.
                        $this->preflightResult = null;
                        $existing = $get('column_map');
                        if (is_array($existing) && $existing !== []) {
                            return;
                        }
                        $type = (string) ($get('import_type') ?? '');
                        if (! array_key_exists($type, self::IMPORTERS)) {
                            return;
                        }
                        $info = $this->parseFilePreview($get('file'), (int) ($get('sheet') ?? 0));
                        if ($info === null) {
                            return;
                        }
                        $set('column_map', self::wizardColumnMap(self::IMPORTERS[$type], $info['headers']));
                    }),
            ]);
    }

    /* ──── Step 4: preview ───────────────────────────────────────── */

    protected function stepPreview(): Step
    {
        return Step::make('Preview & map columns')
            ->description('Spot-check the first 10 rows and tune the column mapping if needed.')
            ->icon('heroicon-o-eye')
            ->schema([
                Placeholder::make('row_count')
                    ->label('Detected rows')
                    ->content(function (Get $get): HtmlString {
                        $info = $this->parseFilePreview(
                            $get('file'),
                            (int) ($get('sheet') ?? 0),
                        );
                        if ($info === null) {
                            return new HtmlString('<em>Upload a file in step 3 first.</em>');
                        }

                        return new HtmlString(sprintf(
                            'We detected <strong>%d</strong> data rows in <strong>%d</strong> columns.',
                            max(0, $info['totalRows']),
                            count($info['headers']),
                        ));
                    }),

                Placeholder::make('preview_table')
                    ->label('First 10 rows')
                    ->content(function (Get $get): HtmlString {
                        $info = $this->parseFilePreview(
                            $get('file'),
                            (int) ($get('sheet') ?? 0),
                        );
                        if ($info === null) {
                            return new HtmlString('<em>(no file yet)</em>');
                        }

                        return new HtmlString(self::renderPreviewTable($info['headers'], $info['rows']));
                    })
                    ->columnSpanFull(),

                // Editable column mapping. Each importer field gets its own
                // Select whose options are the detected Excel headers; the
                // default value comes from `column_map.<field>` which the
                // Step-3 file upload populates via guessColumnMap(). The
                // operator can override any cell to fix a wrong guess or
                // to skip a column entirely (--- skip --- option).
                Grid::make(1)
                    ->columnSpanFull()
                    ->schema(fn (Get $get): array => self::buildMappingEditor($get))
                    ->visible(function (Get $get): bool {
                        $type = (string) ($get('import_type') ?? '');
                        if (! array_key_exists($type, self::IMPORTERS)) {
                            return false;
                        }

                        return $this->parseFilePreview($get('file'), (int) ($get('sheet') ?? 0)) !== null;
                    }),

                Placeholder::make('missing_required_columns')
                    ->hiddenLabel()
                    ->content(function (Get $get): HtmlString {
                        $type = (string) ($get('import_type') ?? '');
                        if (! array_key_exists($type, self::IMPORTERS)) {
                            return new HtmlString('');
                        }
                        $columnMap = $get('column_map');
                        if (! is_array($columnMap)) {
                            $columnMap = [];
                        }
                        /** @var array<string, string|null> $columnMap */
                        $missing = self::findMissingRequiredColumns(self::IMPORTERS[$type], $columnMap);
                        if ($missing === []) {
                            return new HtmlString(
                                '<p class="text-sm font-medium text-success-600">'
                                . 'All required columns are mapped — you can continue.</p>'
                            );
                        }

                        return new HtmlString(
                            '<p class="text-sm font-medium text-danger-600">'
                            . 'Missing required columns: <code>'
                            . e(implode(', ', $missing))
                            . '</code>. Pick the right Excel header above before you continue.</p>'
                        );
                    })
                    ->columnSpanFull(),

                // Columns of the operator's file that no importer field claims.
                // Extra columns are allowed and never block the import, but
                // until now their data vanished without a word on screen — the
                // only trace was a line in storage/logs/import-*.log, which the
                // operator never reads. A client sheet headed "Barcode" instead
                // of "Barcode RAS 1" imported "successfully" and quietly lost
                // the whole barcode history (2026-09-29).
                Placeholder::make('ignored_columns')
                    ->hiddenLabel()
                    ->content(function (Get $get): HtmlString {
                        $type = (string) ($get('import_type') ?? '');
                        if (! array_key_exists($type, self::IMPORTERS)) {
                            return new HtmlString('');
                        }
                        $info = $this->parseFilePreview($get('file'), (int) ($get('sheet') ?? 0));
                        if ($info === null) {
                            return new HtmlString('');
                        }
                        $columnMap = $get('column_map');
                        if (! is_array($columnMap)) {
                            $columnMap = [];
                        }

                        /** @var array<string, string|null> $columnMap */
                        return new HtmlString(self::renderIgnoredColumns($info['headers'], $columnMap));
                    })
                    ->columnSpanFull(),
            ])
            ->afterValidation(function (Get $get): void {
                // Block "Next" while any required field is unmapped. We re-run
                // the same predicate the live placeholder shows so the wizard
                // step actually halts (a danger Notification is shown).
                $type = (string) ($get('import_type') ?? '');
                if (! array_key_exists($type, self::IMPORTERS)) {
                    return;
                }
                $columnMap = $get('column_map');
                if (! is_array($columnMap)) {
                    $columnMap = [];
                }
                /** @var array<string, string|null> $columnMap */
                $missing = self::findMissingRequiredColumns(self::IMPORTERS[$type], $columnMap);
                if ($missing === []) {
                    return;
                }
                Notification::make()
                    ->title('Missing required columns')
                    ->body('Map: ' . implode(', ', $missing) . ' before you continue.')
                    ->danger()
                    ->send();

                throw new Halt;
            });
    }

    /* ──── Step 5: validate every row (preflight) ────────────────── */

    /**
     * RFQ §3.1.3 (P1) — preflight. The operator validates EVERY row against
     * each importer column's data-validation rules and sees a full error
     * report BEFORE the import is dispatched, instead of discovering bad
     * rows only in the post-hoc "failed rows" CSV.
     *
     * Rows that pass the column rules (enum membership, formats, lengths,
     * required values) are then run through the importer itself and undone
     * ({@see ImportRehearsal}), which finds missing series, forbidden batches
     * and values already taken. On a sheet too long to finish in the time
     * allowed, the panel says how many rows got this second check.
     */
    protected function stepValidate(): Step
    {
        return Step::make('Validate rows')
            ->description('Dry-run every row against the import rules before anything is written.')
            ->icon('heroicon-o-shield-check')
            ->schema([
                Placeholder::make('preflight_intro')
                    ->hiddenLabel()
                    ->content(new HtmlString(
                        '<p class="text-sm">Run a validation pass over <strong>all</strong> rows. '
                        . 'Nothing is written to the database — this only reports which rows would '
                        . 'fail so you can fix the spreadsheet first.</p>'
                    )),

                SchemaActions::make([
                    FilamentAction::make('run_preflight')
                        ->label('Run validation')
                        ->icon('heroicon-o-play')
                        ->color('primary')
                        ->action(fn () => $this->runPreflight()),
                ]),

                Placeholder::make('preflight_result')
                    ->hiddenLabel()
                    ->content(fn (): HtmlString => new HtmlString($this->renderPreflightResult()))
                    ->columnSpanFull(),
            ])
            ->afterValidation(function (): void {
                // Gate "Next": require a preflight to have run, and block if
                // there is literally nothing valid to import. A partial pass
                // (some valid, some invalid) is allowed through — invalid rows
                // are skipped by the import job and land in the failed-rows CSV.
                if ($this->preflightResult === null) {
                    Notification::make()
                        ->title('Run the validation first')
                        ->body('Click "Run validation" so you can see which rows would fail before importing.')
                        ->warning()
                        ->send();

                    throw new Halt;
                }

                if (($this->preflightResult['total'] ?? 0) === 0) {
                    Notification::make()
                        ->title('Nothing to import')
                        ->body('This file has no data rows at all. Check that you uploaded the filled-in sheet rather than the blank template, and that the right sheet is selected in step 3.')
                        ->danger()
                        ->send();

                    throw new Halt;
                }

                if (($this->preflightResult['valid'] ?? 0) < 1) {
                    Notification::make()
                        ->title('Nothing to import')
                        ->body('Every row failed validation. Fix the highlighted errors and re-upload.')
                        ->danger()
                        ->send();

                    throw new Halt;
                }
            });
    }

    /**
     * Warn about structural columns the file does not carry. Rendered whether
     * or not rows fail, because the case this exists for is the one where every
     * row passes.
     */
    protected function renderStructuralWarnings(): string
    {
        // getRawState(), not getState(): the same reason runPreflight() gives —
        // validating the whole form here would trip over the Confirm step's
        // checkbox, which is still empty while the operator is on this step.
        $state = $this->form->getRawState();
        $importer = self::IMPORTERS[(string) ($state['import_type'] ?? '')] ?? null;

        $expected = is_string($importer) ? (self::STRUCTURAL_COLUMNS[$importer] ?? []) : [];
        if ($expected === []) {
            return '';
        }

        /** @var array<string, string|null> $map */
        $map = is_array($state['column_map'] ?? null) ? $state['column_map'] : [];

        $missing = [];
        foreach ($expected as $column => $message) {
            $mapped = $map[$column] ?? null;
            if ($mapped === null || $mapped === '') {
                $missing[] = $message;
            }
        }

        if ($missing === []) {
            return '';
        }

        $items = '';
        foreach ($missing as $m) {
            $items .= '<li>' . e($m) . '</li>';
        }

        return '<div class="mt-2 rounded-md bg-warning-50 p-3 text-xs text-warning-800 dark:bg-warning-900/30 dark:text-warning-200">'
            . '<p class="font-medium">Heads up before you import</p>'
            . '<ul class="mt-1 list-disc ps-4 space-y-1">' . $items . '</ul>'
            . '</div>';
    }

    protected function renderPreflightResult(): string
    {
        $r = $this->preflightResult;
        if ($r === null) {
            return '<em class="text-sm">Not run yet — click "Run validation" above.</em>';
        }

        // Zero rows is not a pass. The sheet is empty, or the wrong sheet of
        // the workbook was picked, and saying "you can continue" in green sends
        // the operator on to import nothing at all — reported from the field on
        // 2026-09-24, where "All 0 rows pass validation" read as success.
        if ($r['total'] === 0) {
            return '<p class="text-sm font-medium text-danger-600">'
                . 'No data rows found in this file.'
                . '</p>'
                . '<p class="mt-1 text-xs text-gray-600 dark:text-gray-400">'
                . 'The header row was read, but there is nothing under it. Check that you uploaded the filled-in sheet rather than the blank template, and that the right sheet is selected in step 3.'
                . '</p>';
        }

        if ($r['invalid'] === 0) {
            return '<p class="text-sm font-medium text-success-600">'
                . sprintf('All %d rows pass validation. You can continue.', $r['total'])
                . '</p>'
                . $this->renderArchiveNotes()
                . $this->renderStructuralWarnings();
        }

        $summary = '<p class="text-sm font-medium text-danger-600">'
            . sprintf('%d of %d rows would fail validation.', $r['invalid'], $r['total'])
            . '</p>'
            . '<p class="mt-1 text-xs text-gray-600 dark:text-gray-400">'
            . sprintf('%d rows are valid; invalid rows are skipped.', $r['valid'])
            . '</p>';

        $rowsHtml = '';
        foreach ($r['errors'] as $err) {
            $rowsHtml .= '<tr>'
                . '<td class="px-2 py-1 border-t border-gray-200 dark:border-gray-700 text-right tabular-nums">' . (int) $err['row'] . '</td>'
                . '<td class="px-2 py-1 border-t border-gray-200 dark:border-gray-700">' . e($err['field']) . '</td>'
                . '<td class="px-2 py-1 border-t border-gray-200 dark:border-gray-700">' . e($err['message']) . '</td>'
                . '</tr>';
        }

        $truncatedNote = $r['truncated']
            ? '<p class="mt-2 text-xs text-gray-500">Showing the first ' . self::PREFLIGHT_MAX_ERRORS . ' errors; more exist.</p>'
            : '';

        return $summary
            . '<div class="mt-3 overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">'
            . '<table class="min-w-full text-xs"><thead><tr>'
            . '<th class="px-2 py-1 text-left font-medium bg-gray-100 dark:bg-gray-800">Row</th>'
            . '<th class="px-2 py-1 text-left font-medium bg-gray-100 dark:bg-gray-800">Field</th>'
            . '<th class="px-2 py-1 text-left font-medium bg-gray-100 dark:bg-gray-800">Error</th>'
            . '</tr></thead><tbody>' . $rowsHtml . '</tbody></table></div>'
            . $truncatedNote
            . $this->renderArchiveNotes()
            . $this->renderStructuralWarnings();
    }

    /** What the check against the archive found besides refused rows. */
    protected function renderArchiveNotes(): string
    {
        $r = $this->preflightResult ?? [];
        $notes = [];
        if (($r['partial'] ?? false) === true) {
            $notes[] = sprintf('This is a long sheet: %d rows were checked against the records in the archive, and the rest only for their format. After the import, download the failed rows to see any that were refused.', $r['checked'] ?? 0);
        }
        if (($r['existing'] ?? 0) > 0) {
            $notes[] = sprintf('Rows already in the archive: %d. They are skipped, unless you choose in the last step to update existing records.', $r['existing']);
        }
        if (($r['repeated'] ?? 0) > 0) {
            $notes[] = sprintf('Rows that repeat a record from an earlier row of this sheet: %d. Only the first is imported, unless you choose in the last step to update existing records.', $r['repeated']);
        }

        return implode('', array_map(
            static fn (string $note): string => '<p class="mt-2 text-xs text-warning-700 dark:text-warning-400">' . e($note) . '</p>',
            $notes,
        ));
    }

    /**
     * Build the per-field Select rows for Step 4's mapping editor. Returns
     * an array of {@see Select} components, one per importer column,
     * scoped under the `column_map.<field>` state path.
     *
     * The Select options are ALL Excel headers detected in the uploaded
     * file (preserving original casing for display), plus a null "skip"
     * option. We use Filament's `placeholder` for the empty value rather
     * than a synthetic value because that survives the dehydrate /
     * rehydrate cycle without leaking a magic-string sentinel into the
     * persisted `column_map`.
     *
     * @return array<int, Component>
     */
    protected static function buildMappingEditor(Get $get): array
    {
        $type = (string) ($get('import_type') ?? '');
        if (! array_key_exists($type, self::IMPORTERS)) {
            return [];
        }
        $file = $get('file');
        $sheet = (int) ($get('sheet') ?? 0);
        $info = self::staticParseFilePreview($file, $sheet);
        if ($info === null) {
            return [];
        }

        /** @var class-string<Importer> $importerClass */
        $importerClass = self::IMPORTERS[$type];

        // Header → header map: the Select stores the original-cased header
        // string (which is what the import jobs use) — but using the
        // original as both key and value keeps the Select dropdown sane.
        $options = [];
        foreach ($info['headers'] as $h) {
            $original = (string) $h;
            if ($original === '') {
                continue;
            }
            $options[$original] = $original;
        }

        $rows = [];
        foreach ($importerClass::getColumns() as $column) {
            $fieldName = $column->getName();
            if (in_array($fieldName, self::wizardHiddenColumns($importerClass), true)) {
                continue;
            }
            $required = $column->isMappingRequired();
            $label = (string) ($column->getLabel() ?? $fieldName);

            $select = Select::make('column_map.' . $fieldName)
                ->label($label . ($required ? ' *' : ''))
                ->helperText(sprintf(
                    'Importer field: %s%s',
                    $fieldName,
                    $required ? ' — required' : '',
                ))
                ->options($options)
                ->placeholder('— (skip this column) —')
                ->searchable()
                ->live();

            $rows[] = $select->columnSpanFull();
        }

        return $rows;
    }

    /**
     * Static wrapper around {@see parseFilePreview()} so static
     * schema-builder closures can share the parser without binding `$this`.
     *
     * @return array{headers:array<int, string>, rows:array<int, array<int, mixed>>, totalRows:int}|null
     */
    protected static function staticParseFilePreview(mixed $file, int $sheet): ?array
    {
        if (is_array($file)) {
            $file = reset($file) ?: null;
        }
        if (! $file instanceof TemporaryUploadedFile) {
            return null;
        }
        $path = $file->getRealPath();
        if (! is_readable($path)) {
            return null;
        }

        // Client 2026-10-12: loading the whole workbook for a 10-row preview
        // took 648 MB on a 26,867-row sheet and killed the upload ("Error
        // while loading page"). An .xlsx is now read as a stream; the result
        // is cached per file and sheet because Livewire asks for it on every
        // round trip, and counting the rows of a big sheet takes seconds.
        $key = 'import-preview:' . md5($path . '|' . (int) @filesize($path) . '|' . (int) @filemtime($path) . '|' . $sheet);

        try {
            $info = Cache::remember($key, now()->addHour(), static function () use ($file, $path, $sheet): array {
                $ext = strtolower((string) $file->getClientOriginalExtension());
                if ($ext === 'xlsx') {
                    return XlsxStream::preview($path, $sheet);
                }

                return self::loadPreview($path, $sheet);
            });
            // The headers the import reads the rows by: a repeated header gets
            // " (2)", " (3)" there (csvHeaderKeys()). The column map was
            // guessed from the raw row, where the three "Disinfestation Date"
            // columns are one name, so the 2nd and 3rd were never mapped and
            // never imported (client 2026-10-19, NRA 202).
            $info['headers'] = array_map(static fn ($k): string => (string) $k, SpreadsheetHeaders::dedupe($info['headers']));

            return $info;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Preview through PhpSpreadsheet, for what OpenSpout does not read (.xls,
     * .csv). These files are small in practice; .xlsx goes through
     * {@see XlsxStream}.
     *
     * @return array{headers:array<int, string>, rows:array<int, array<int, mixed>>, totalRows:int}
     */
    protected static function loadPreview(string $path, int $sheet): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        $worksheet = $spreadsheet->getSheet($sheet);
        $highestRow = $worksheet->getHighestDataRow();
        $highestColumn = $worksheet->getHighestDataColumn();

        $headers = [];
        foreach ($worksheet->getRowIterator(1, 1) as $row) {
            $iter = $row->getCellIterator('A', $highestColumn);
            $iter->setIterateOnlyExistingCells(false);
            foreach ($iter as $cell) {
                $headers[] = (string) ($cell->getValue() ?? '');
            }
        }

        $rows = [];
        $maxPreview = 10;
        for ($r = 2; $r <= $highestRow && count($rows) < $maxPreview; $r++) {
            $dataRow = [];
            foreach ($worksheet->getRowIterator($r, $r) as $row) {
                $iter = $row->getCellIterator('A', $highestColumn);
                $iter->setIterateOnlyExistingCells(false);
                foreach ($iter as $cell) {
                    $dataRow[] = $cell->getValue();
                }
            }
            $rows[] = $dataRow;
        }

        return [
            'headers' => $headers,
            'rows' => $rows,
            'totalRows' => max(0, $highestRow - 1),
        ];
    }

    /* ──── Step 5: confirm and import ────────────────────────────── */

    protected function stepConfirm(): Step
    {
        return Step::make('Confirm and import')
            ->description('Final check. Hit "Start import" to dispatch the job batch.')
            ->icon('heroicon-o-check-badge')
            ->schema([
                Placeholder::make('summary')
                    ->label('Summary')
                    ->content(function (Get $get): HtmlString {
                        $type = (string) ($get('import_type') ?? '(none)');
                        $info = $this->parseFilePreview(
                            $get('file'),
                            (int) ($get('sheet') ?? 0),
                        );
                        $rowCount = $info['totalRows'] ?? 0;

                        return new HtmlString(sprintf(
                            'About to import <strong>%d</strong> rows of <strong>%s</strong>.',
                            $rowCount,
                            e($type),
                        ));
                    }),

                Checkbox::make('confirm')
                    ->label('I have reviewed the preview and I want to import these rows.')
                    ->required()
                    ->accepted(),

                // Client 2026-08-13 (Charlene): overwriting must be an explicit,
                // opt-in choice — a mass import never rewrites existing records,
                // but a deliberate correction / mass-update can. Default OFF: a
                // row that matches an existing record (by the importer's natural
                // key) is SKIPPED. Ticked: the existing record is UPDATED. This
                // is the inverse of the internal `skip_duplicates` option every
                // importer already honours, so it applies to boxes AND documents
                // (and every other entity) with no per-importer change.
                Checkbox::make('overwrite_existing')
                    ->label('Overwrite existing records (update rows that already exist instead of skipping them)')
                    ->helperText('Leave unticked for a normal import: rows that already exist are skipped, never rewritten. Tick only to deliberately update existing records from the file.')
                    ->default(false),

                Checkbox::make('save_as_profile')
                    ->label('Save this column mapping as a reusable profile')
                    ->helperText('Next time you import a spreadsheet with the same layout, pick the profile in step 1 to skip the column-by-column work.')
                    ->live(),

                TextInput::make('save_as_profile_name')
                    ->label('Profile name')
                    ->placeholder('e.g. NRA legacy Excel — Documents')
                    ->maxLength(191)
                    ->visible(fn (Get $get): bool => (bool) $get('save_as_profile'))
                    ->required(fn (Get $get): bool => (bool) $get('save_as_profile'))
                    ->columnSpanFull(),

                Checkbox::make('save_as_profile_shared')
                    ->label('Share this profile with the rest of my repository')
                    ->visible(fn (Get $get): bool => (bool) $get('save_as_profile')),
            ]);
    }

    /* ──────────────────────────────────────────────────────────────── */
    /* Helpers */
    /* ──────────────────────────────────────────────────────────────── */

    /**
     * Detect sheet names from an uploaded .xlsx. Returns `[]` for CSV
     * or when the file cannot be read.
     *
     * @return array<int, string>
     */
    protected static function detectSheetNames(mixed $file): array
    {
        if (is_array($file)) {
            $file = reset($file) ?: null;
        }
        if (! $file instanceof TemporaryUploadedFile) {
            return [];
        }
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if (! in_array($ext, ['xlsx', 'xls'], true)) {
            return [];
        }
        $path = $file->getRealPath();
        if (! is_readable($path)) {
            return [];
        }

        try {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            // `listWorksheetNames` is defined on every concrete PhpSpreadsheet
            // reader (Xlsx, Xls, Csv, …) even though it isn't on the IReader
            // interface contract. We dispatch via method_exists to keep
            // PHPStan happy without narrowing the union to one reader class.
            if (! method_exists($reader, 'listWorksheetNames')) {
                return [];
            }

            return (array) $reader->listWorksheetNames($path);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Parse the uploaded file into a (headers + first 10 rows + total row
     * count) preview tuple. Returns null when no file is present.
     *
     * @return array{headers:array<int, string>, rows:array<int, array<int, mixed>>, totalRows:int}|null
     */
    protected function parseFilePreview(mixed $file, int $sheet = 0): ?array
    {
        return self::staticParseFilePreview($file, $sheet);
    }

    /**
     * Render a small HTML table for the preview placeholder. Output is
     * passed through {@see HtmlString} so the Placeholder renders the
     * markup literally instead of escaping it.
     *
     * @param array<int, string> $headers
     * @param array<int, array<int, mixed>> $rows
     */
    protected static function renderPreviewTable(array $headers, array $rows): string
    {
        if ($headers === []) {
            return '<em>(no columns detected)</em>';
        }
        $thead = '';
        foreach ($headers as $h) {
            $thead .= '<th class="px-2 py-1 text-left font-medium bg-gray-100 dark:bg-gray-800">'
                . ($h === '' ? '&nbsp;' : e($h)) . '</th>';
        }
        $tbody = '';
        foreach ($rows as $row) {
            $tbody .= '<tr>';
            foreach (array_keys($headers) as $i) {
                /** @var mixed $cell */
                $cell = $row[$i] ?? '';
                $tbody .= '<td class="px-2 py-1 border-t border-gray-200 dark:border-gray-700">'
                    . e((string) ($cell ?? '')) . '</td>';
            }
            $tbody .= '</tr>';
        }

        return '<div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">'
            . '<table class="min-w-full text-xs"><thead><tr>' . $thead . '</tr></thead>'
            . '<tbody>' . $tbody . '</tbody></table></div>';
    }

    /**
     * Match a single importer column against the uploaded headers using
     * the three-tier cascade: exact → synonyms → fuzzy.
     *
     * @param array<string, string> $lowerExcel lowercase-trimmed-header → original-header
     * @param array<string, array<int, string>> $extraSynonyms per-profile additions to {@see SYNONYMS}
     */
    protected static function guessSingleColumn(
        ImportColumn $column,
        array $lowerExcel,
        array $extraSynonyms = [],
    ): ?string {
        return self::guessSingleColumnWithTier($column, $lowerExcel, $extraSynonyms)[0];
    }

    /**
     * The header this column claims, and HOW it claimed it.
     *
     * Tier 1 = the column's own name, label or an explicit guess. Tier 2 = the
     * shared synonyms table. Tier 3 = Levenshtein resemblance. The tier is what
     * lets guessColumnMap settle two columns reaching for the same header, so it
     * has to travel with the answer rather than being recomputed.
     *
     * @param array<string, string> $lowerExcel
     * @param array<string, list<string>> $extraSynonyms
     * @return array{0: ?string, 1: int}
     */
    protected static function guessSingleColumnWithTier(
        ImportColumn $column,
        array $lowerExcel,
        array $extraSynonyms = [],
    ): array {
        // Tier 1: exact candidates (name, label, ->guess() aliases).
        $candidates = [
            $column->getName(),
            $column->getLabel(),
            ...$column->getGuesses(),
        ];
        foreach ($candidates as $candidate) {
            if ($candidate === null || $candidate === '') {
                continue;
            }
            $needle = mb_strtolower(trim((string) $candidate));
            if (array_key_exists($needle, $lowerExcel)) {
                return [$lowerExcel[$needle], 1];
            }
        }

        // Tier 2: synonyms table — for each Excel header, look up its
        // synonyms map and if this column's name is among them, claim it.
        $fieldName = $column->getName();
        $synonyms = $extraSynonyms + self::SYNONYMS;
        foreach ($lowerExcel as $lowerHeader => $originalHeader) {
            $synonymTargets = $synonyms[$lowerHeader] ?? null;
            if (! is_array($synonymTargets)) {
                continue;
            }
            if (in_array($fieldName, $synonymTargets, true)) {
                return [$originalHeader, 2];
            }
        }

        // Tier 3: Levenshtein distance ≤ 3 against the field name. Very
        // short field names skew the threshold (a 4-char name + 3 typo
        // tolerance is gibberish), so we bias the cutoff by length.
        $bestHeader = null;
        $bestDistance = PHP_INT_MAX;
        $maxDistance = max(1, min(3, (int) floor(mb_strlen($fieldName) / 3)));
        $targetSlug = self::slugify($fieldName);
        foreach ($lowerExcel as $originalHeader) {
            $headerSlug = self::slugify($originalHeader);
            if ($headerSlug === '') {
                continue;
            }
            $distance = levenshtein($targetSlug, $headerSlug);
            if ($distance < $bestDistance && $distance <= $maxDistance) {
                $bestDistance = $distance;
                $bestHeader = $originalHeader;
            }
        }

        return [$bestHeader, $bestHeader === null ? PHP_INT_MAX : 3];
    }

    /**
     * Normalize a header for fuzzy comparison: lowercase, strip everything
     * non-alphanumeric, collapse. E.g. "Creator Name (en)" → "creatorname".
     */
    protected static function slugify(string $value): string
    {
        $lower = mb_strtolower(trim($value));

        return (string) preg_replace('/[^a-z0-9]+/i', '', $lower);
    }

    /**
     * Materialise the uploaded file as a CSV path on the local disk so the
     * stock {@see ImportCsv} job can consume it row-by-row.
     */
    protected function materialiseCsv(TemporaryUploadedFile $file, int $sheet): string
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory('imports');
        $base = 'imports/' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));

        $ext = strtolower((string) $file->getClientOriginalExtension());
        if (in_array($ext, ['xlsx', 'xls'], true)) {
            $csvAbs = $disk->path($base . '.csv');
            if ($ext === 'xlsx') {
                // Streamed: the whole-workbook load below needs hundreds of MB
                // on a large sheet (see staticParseFilePreview()).
                XlsxStream::toCsv($file->getRealPath(), $sheet, $csvAbs);

                return $csvAbs;
            }
            $reader = IOFactory::createReaderForFile($file->getRealPath());
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($file->getRealPath());
            $spreadsheet->setActiveSheetIndex($sheet);
            $writer = new Csv($spreadsheet);
            $writer->setSheetIndex($sheet);
            $writer->save($csvAbs);

            return $csvAbs;
        }

        // CSV / TXT — copy as-is, normalising the extension.
        $csvAbs = $disk->path($base . '.csv');
        copy($file->getRealPath(), $csvAbs);

        return $csvAbs;
    }

    /**
     * Read the materialised CSV into a header list plus header-keyed rows.
     *
     * Bug #4 — we deliberately do NOT use league/csv's header mode
     * (`setHeaderOffset(0)` + `getRecords()`), because it keys each record by
     * header name and so COLLAPSES the legacy batch-list's repeated columns
     * ("Barcode (IN)", "Status 1", "Disinfestation Date") — the later duplicate
     * silently overwrites the earlier, data-bearing one. Instead we read
     * positionally and re-key each row through {@see SpreadsheetHeaders::dedupe()},
     * so the first occurrence keeps its exact name (column-map guesses still
     * resolve to the data-bearing column) while later occurrences get a distinct
     * "` (n)`" suffix instead of clobbering it. This used to mirror a second
     * reader on the streaming path; that path was retired on 2026-09-17 and
     * this is now the only place sheets are read.
     *
     * @return array{0:array<int, string>, 1:array<int, array<string, string>>}
     */
    protected function readCsvForImport(string $csvAbsPath): array
    {
        $headers = self::csvHeaderKeys($csvAbsPath);

        return [$headers, iterator_to_array(self::csvRows($csvAbsPath, $headers), false)];
    }

    /**
     * @param class-string<Importer> $importerClass
     * @param array<int, array<string, string>> $rows
     * @param array<string, string|null> $columnMap
     * @param array<string, mixed> $options
     */
    protected function dispatchImportBatch(
        string $importerClass,
        string $fileName,
        string $filePath,
        array $rows,
        array $columnMap,
        array $options,
    ): int {
        $user = auth()->user();
        $totalRows = count($rows);

        $import = app(Import::class);
        if ($user !== null) {
            $import->user()->associate($user);
        }
        $import->file_name = $fileName;
        $import->file_path = $filePath;
        $import->importer = $importerClass;
        $import->total_rows = $totalRows;
        $import->save();

        // Clean column map: keep only the non-null entries — the
        // stock ImportCsv job expects string values, not nullables.
        $cleanColumnMap = array_filter(
            $columnMap,
            static fn ($v): bool => $v !== null && $v !== ''
        );

        $importer = $import->getImporter($cleanColumnMap, $options);

        $chunkSize = 100;

        // Bug #22 (hardening) — the DocumentImporter derives a deterministic auto
        // identifier for blank-identifier rows from the row's source position, but
        // its per-instance counter is chunk-LOCAL (a fresh importer per chunk), so
        // two distinct rows one chunk-size apart would collide and over-merge.
        // Thread the ABSOLUTE row offset (chunkIndex * chunkSize + localIndex)
        // under the reserved key the importer reads; it is not a mapped column, so
        // the stock ImportCsv job passes it straight through and remapData keeps it.
        if ($importerClass === DocumentImporter::class) {
            $rows = array_values($rows);
            foreach ($rows as $i => $row) {
                $row[DocumentImporter::SOURCE_ROW_KEY] = (string) $i;
                $rows[$i] = $row;
            }
        }

        // Client 2026-09-14 — Series rows carry a Parent identifier, and the
        // importer resolves it against series ALREADY in the database. A sheet
        // that lists REG before R would therefore fail on REG through no fault
        // of the operator. Reorder so parents come first; a row whose parent is
        // not in this sheet keeps its position and is resolved against the
        // database as before.
        if ($importerClass === SeriesImporter::class) {
            $rows = self::sortSeriesRowsParentsFirst($rows, $cleanColumnMap);
        }

        $chunks = array_chunk($rows, $chunkSize);

        $jobs = collect($chunks)->map(fn (array $chunk): object => app(ImportCsv::class, [
            'import' => $import,
            'rows' => base64_encode(serialize($chunk)),
            'columnMap' => $cleanColumnMap,
            'options' => $options,
        ]));

        return $this->dispatchJobs($import, $importer, $jobs->all(), $cleanColumnMap, $options);
    }

    /**
     * Start a wizard import straight from the CSV on disk, in chunks the
     * queued jobs read themselves ({@see ImportCsvSlice}): no row is held in
     * memory here, so a sheet of any size can be started from the web.
     *
     * @param class-string<Importer> $importerClass
     * @param array<string, string|null> $columnMap
     * @param array<string, mixed> $options
     * @return array{0:int, 1:int} import id, number of rows
     */
    protected function dispatchImportBatchFromCsv(
        string $importerClass,
        string $fileName,
        string $csvPath,
        array $columnMap,
        array $options,
    ): array {
        [$totalRows, $chunks] = self::csvChunks($csvPath, 100);

        $user = auth()->user();
        $import = app(Import::class);
        if ($user !== null) {
            $import->user()->associate($user);
        }
        $import->file_name = $fileName;
        $import->file_path = $csvPath;
        $import->importer = $importerClass;
        $import->total_rows = $totalRows;
        $import->save();

        $cleanColumnMap = array_filter(
            $columnMap,
            static fn ($v): bool => $v !== null && $v !== ''
        );
        $importer = $import->getImporter($cleanColumnMap, $options);

        $jobs = array_map(fn (array $c): ImportCsvSlice => new ImportCsvSlice(
            $import,
            $csvPath,
            $c['offset'],
            $c['first'],
            $c['length'],
            $cleanColumnMap,
            $options,
        ), $chunks);

        return [$this->dispatchJobs($import, $importer, $jobs, $cleanColumnMap, $options), $totalRows];
    }

    protected function notifyDanger(string $body): void
    {
        Notification::make()
            ->title('Import not started')
            ->body($body)
            ->danger()
            ->send();
    }

    /**
     * Order Series rows so a parent always precedes its children.
     *
     * The importer resolves "Parent" against series already persisted, so
     * within a single sheet the order of rows decides whether a child can find
     * its parent. Sorting here keeps that concern out of the importer, which
     * stays a pure per-row transform.
     *
     * Rows whose parent is not present in this sheet are emitted first: their
     * parent either already exists in the database (fine) or does not exist at
     * all (the importer fails that row with an explicit message, which is the
     * intended behaviour). A cycle inside the sheet cannot be ordered — those
     * rows are emitted last in their original order and the importer rejects
     * them, rather than looping here.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, string> $columnMap
     * @return array<int, array<string, mixed>>
     */
    protected static function sortSeriesRowsParentsFirst(array $rows, array $columnMap): array
    {
        $codeKey = $columnMap['code'] ?? null;
        $parentKey = $columnMap['parent_code'] ?? null;

        // Nothing to order when either column is unmapped — an older sheet
        // without a Parent column must behave exactly as it did before.
        if (! is_string($codeKey) || ! is_string($parentKey)) {
            return $rows;
        }

        $normalise = static function (mixed $value): string {
            $value = is_scalar($value) ? trim((string) $value) : '';
            // Mirror the importer: operators paste "R: Register Copies" into
            // identifier columns, and the part before the colon is the code.
            if (str_contains($value, ':')) {
                $value = trim((string) explode(':', $value, 2)[0]);
            }

            return mb_strtolower($value);
        };

        $rows = array_values($rows);
        $codesInSheet = [];
        foreach ($rows as $i => $row) {
            $code = $normalise($row[$codeKey] ?? '');
            if ($code !== '') {
                // First occurrence wins, matching the importer's own
                // first-match-by-code resolution.
                $codesInSheet[$code] ??= $i;
            }
        }

        $emitted = [];
        $ordered = [];
        $remaining = $rows;

        // Repeated passes rather than recursion: the sheet is a reference table
        // (tens of rows), and a flat loop cannot blow the stack on a deep tree.
        while ($remaining !== []) {
            $progressed = false;
            $stillPending = [];

            foreach ($remaining as $index => $row) {
                $parent = $normalise($row[$parentKey] ?? '');
                $parentInSheet = $parent !== '' && array_key_exists($parent, $codesInSheet);

                if (! $parentInSheet || array_key_exists($parent, $emitted)) {
                    $ordered[] = $row;
                    $code = $normalise($row[$codeKey] ?? '');
                    if ($code !== '') {
                        $emitted[$code] = true;
                    }
                    $progressed = true;

                    continue;
                }

                $stillPending[$index] = $row;
            }

            if (! $progressed) {
                // Every remaining row waits on another remaining row: a cycle,
                // or a self-reference. Emit them unchanged and let the importer
                // reject them with a message the operator can act on.
                foreach ($stillPending as $row) {
                    $ordered[] = $row;
                }

                break;
            }

            $remaining = $stillPending;
        }

        return $ordered;
    }

    /**
     * Series rows in the order the import takes them, each still under its
     * position in the sheet so that errors name the right row.
     *
     * @param iterable<int, array<string, string>> $rows
     * @param array<string, string|null> $columnMap
     * @return \Generator<int, array<string, mixed>>
     */
    private static function seriesRowsInImportOrder(iterable $rows, array $columnMap): \Generator
    {
        $numbered = [];
        foreach ($rows as $i => $row) {
            $numbered[] = [...$row, '__sheet_index' => $i];
        }
        $map = array_filter($columnMap, static fn (?string $v): bool => $v !== null && $v !== '');
        foreach (self::sortSeriesRowsParentsFirst($numbered, $map) as $row) {
            $i = $row['__sheet_index'];
            unset($row['__sheet_index']);
            yield $i => $row;
        }
    }

    /** @return resource */
    private static function openCsv(string $path)
    {
        $h = fopen($path, 'rb');
        if ($h === false) {
            throw new \RuntimeException("Cannot read {$path}");
        }
        // A UTF-8 byte-order mark would otherwise stick to the first header.
        if (fread($h, 3) !== "\xEF\xBB\xBF") {
            rewind($h);
        }

        return $h;
    }

    /**
     * The next record, skipping blank lines; null at the end of the file.
     *
     * @param resource $h
     * @return array<int, string|null>|null
     */
    private static function nextCsvRecord($h): ?array
    {
        while (($record = fgetcsv($h, null, ',', '"', '\\')) !== false) {
            if ($record === [null]) {
                continue;
            }

            return $record;
        }

        return null;
    }

    /**
     * Queue the jobs as one batch, with the completion notification.
     *
     * @param array<int, object> $jobs
     * @param array<string, string> $cleanColumnMap
     * @param array<string, mixed> $options
     */
    private function dispatchJobs(Import $import, Importer $importer, array $jobs, array $cleanColumnMap, array $options): int
    {
        $import->unsetRelation('user');

        event(new ImportStarted($import, $cleanColumnMap, $options));

        Bus::batch($jobs)
            ->allowFailures()
            ->when(
                filled($q = $importer->getJobQueue()),
                fn (PendingBatch $b) => $b->onQueue($q),
            )
            ->when(
                filled($c = $importer->getJobConnection()),
                fn (PendingBatch $b) => $b->onConnection($c),
            )
            ->finally(function () use ($import, $cleanColumnMap, $options): void {
                $fresh = Import::query()->find($import->getKey());
                if ($fresh === null) {
                    return;
                }
                $fresh->touch('completed_at');
                event(new ImportCompleted($fresh, $cleanColumnMap, $options));

                // BUG-03: mirror the Filament ImportAction finally() block —
                // send a database notification so the operator gets a bell-icon
                // signal when the import finishes, even if they navigated away
                // from the wizard page after clicking Dispatch.
                $importUser = $fresh->user;
                if ($importUser !== null) {
                    $fresh->columnMap($cleanColumnMap);
                    $fresh->options($options);
                    $failedRowsCount = $fresh->getFailedRowsCount();

                    $notification = Notification::make()
                        ->title($fresh->importer::getCompletedNotificationTitle($fresh))
                        ->body($fresh->importer::getCompletedNotificationBody($fresh))
                        ->when(
                            ! $failedRowsCount,
                            fn (Notification $n) => $n->success(),
                        )
                        ->when(
                            $failedRowsCount && ($failedRowsCount < $fresh->total_rows),
                            fn (Notification $n) => $n->warning(),
                        )
                        ->when(
                            $failedRowsCount === $fresh->total_rows,
                            fn (Notification $n) => $n->danger(),
                        )
                        ->when(
                            $failedRowsCount,
                            fn (Notification $n) => $n->actions([
                                FilamentAction::make('downloadFailedRowsCsv')
                                    ->label(trans_choice('filament-actions::import.notifications.completed.actions.download_failed_rows_csv.label', $failedRowsCount, [
                                        'count' => Number::format($failedRowsCount),
                                    ]))
                                    ->color('danger')
                                    ->url(UrlFacade::signedRoute('filament.imports.failed-rows.download', ['authGuard' => Filament::getAuthGuard(), 'import' => $fresh], absolute: false), shouldOpenInNewTab: true)
                                    ->markAsRead(),
                            ]),
                        );

                    $notification = $fresh->importer::modifyCompletedNotification($notification, $fresh);
                    $notification->sendToDatabase($importUser, isEventDispatched: true);
                }
            })
            ->dispatch();

        return (int) $import->getKey();
    }
}
