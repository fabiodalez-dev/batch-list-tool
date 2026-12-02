<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\Accession;
use App\Models\Authority;
use App\Models\Batch;
use App\Models\Box;
use App\Models\Document;
use App\Models\Location;
use App\Models\Repository;
use App\Models\Scopes\RepositoryScope;
use App\Models\Series;
use App\Models\User;
use App\Support\ActiveRepository;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Factory helpers that build Filament `Select` components configured for
 * the "speak to operator" UX brief (PR — feat/ux-searchable-selects).
 *
 * The legacy pattern was `Select::make()->relationship(...)->searchable()->preload()`
 * which on the production-realistic dataset (3,113 documents, 808 authorities,
 * 669 boxes) preloads the entire option list into a `<select>` element and
 * is unusable.
 *
 * The new pattern is:
 *   - `preload()` + `options(...)` — the list opens on the first 50 rows the
 *     empty search would return, so the operator can pick without knowing
 *     what to type (client 2026-10-30: "check that dropdowns show all the
 *     options instead of trying to type them in"). Never the whole table.
 *   - `getSearchResultsUsing(...)` — server-side autocomplete capped at 50.
 *   - `getOptionLabelUsing(...)` — single-record label for the already-selected
 *     value, with a "(deleted)" suffix when the relation is soft-deleted.
 *   - `getOptionLabelFromRecordUsing(...)` — same human-friendly label format
 *     used by both the autocomplete dropdown and the static option.
 *
 * Each factory below returns a `Select` that callers can further refine
 * (`->required()`, `->label('...')`, `->visible(fn)`, etc.) — the helpers
 * do NOT call `->relationship()` because some sites need a custom query
 * (tenant-scoped repository list, RAS-only parent box list, …). Callers
 * declare the relationship as before; the helpers only wire the
 * search/label closures.
 */
final class SearchableSelects
{
    /** Hard cap on autocomplete result rows. Anything above this is paginated by typing more. */
    public const int MAX_RESULTS = 50;

    /* =========================================================================
     |  Document
     |========================================================================*/

    /**
     * Build a Select bound to a Document FK column.
     *
     * Label format: `<identifier> — <primary authority surname> — bc:<barcode_in>`.
     * Search across: identifier, catalogue_identifier, barcode_in, authorities.surname.
     */
    public static function document(string $name = 'document_id'): Select
    {
        return Select::make($name)
            ->relationship('document', 'identifier')
            ->searchable(['identifier', 'catalogue_identifier', 'barcode_in'])
            ->preload()
            ->getOptionLabelFromRecordUsing(fn (Document $r): string => self::documentLabel($r))
            ->options(fn (): array => self::documentSearchResults(''))
            ->getSearchResultsUsing(fn (string $search): array => self::documentSearchResults($search))
            ->getOptionLabelUsing(fn ($value): ?string => self::documentOptionLabel($value));
    }

    /**
     * Same as {@see Document()} but resolves through an arbitrary relationship
     * name (Filament uses the relation name to load the current value).
     */
    public static function documentVia(string $fieldName, string $relationshipName): Select
    {
        return Select::make($fieldName)
            ->relationship($relationshipName, 'identifier')
            ->searchable(['identifier', 'catalogue_identifier', 'barcode_in'])
            ->preload()
            ->getOptionLabelFromRecordUsing(fn (Document $r): string => self::documentLabel($r))
            ->options(fn (): array => self::documentSearchResults(''))
            ->getSearchResultsUsing(fn (string $search): array => self::documentSearchResults($search))
            ->getOptionLabelUsing(fn ($value): ?string => self::documentOptionLabel($value));
    }

    /**
     * Search closure for Document — exposed so tests can call it directly
     * via reflection without spinning up a Livewire page.
     *
     * @return array<int|string, string>
     */
    public static function documentSearchResults(string $search): array
    {
        $search = trim($search);

        $query = Document::query()->with('authorities');

        if ($search === '') {
            $query->orderBy('identifier');
        } else {
            $needle = '%' . $search . '%';
            $query->where(function ($q) use ($needle, $search) {
                $q->where('identifier', 'like', $needle)
                    ->orWhere('catalogue_identifier', 'like', $needle)
                    ->orWhere('barcode_in', 'like', $needle)
                    ->orWhereHas('authorities', fn ($a) => $a->where('surname', 'like', '%' . $search . '%'));
            })->orderBy('identifier');
        }

        $rows = $query->limit(self::MAX_RESULTS)->get();
        $out = [];
        foreach ($rows as $r) {
            /** @var Document $r */
            $out[$r->id] = self::documentLabel($r);
        }

        return $out;
    }

    public static function documentLabel(Document $r): string
    {
        /** @var Authority|null $authority */
        $authority = $r->relationLoaded('authorities')
            ? $r->authorities->first()
            : $r->authorities()->first();

        $surname = $authority instanceof Authority && $authority->surname !== null
            ? $authority->surname
            : '—';
        $barcode = $r->barcode_in !== null && $r->barcode_in !== '' ? $r->barcode_in : '—';

        return "{$r->identifier} — {$surname} — bc:{$barcode}";
    }

    /* =========================================================================
     |  Box
     |========================================================================*/

    /**
     * Build a Select bound to a Box FK column.
     *
     * Label format: `Batch <batch_number>/Box <box_number> — <box_type> — <barcode_status>`.
     */
    public static function box(string $name = 'current_box_id', string $relationship = 'currentBox'): Select
    {
        return Select::make($name)
            ->relationship($relationship, 'box_number')
            ->searchable(['box_number', 'barcode'])
            ->preload()
            ->getOptionLabelFromRecordUsing(fn (Box $r): string => self::boxLabel($r))
            ->options(fn (): array => self::boxSearchResults(''))
            ->getSearchResultsUsing(fn (string $search): array => self::boxSearchResults($search))
            ->getOptionLabelUsing(fn ($value): ?string => self::boxOptionLabel($value));
    }

    /**
     * Build a Box Select with a caller-supplied query modifier (e.g. RAS-only
     * for the IN_SITU parent picker). The modifier runs on top of the
     * standard search closure.
     */
    public static function boxFiltered(
        string $name,
        string $relationship,
        \Closure $queryModifier,
    ): Select {
        return Select::make($name)
            ->relationship($relationship, 'box_number', $queryModifier)
            ->searchable(['box_number', 'barcode'])
            ->preload()
            ->getOptionLabelFromRecordUsing(fn (Box $r): string => self::boxLabel($r))
            ->options(fn (): array => self::boxSearchResults('', $queryModifier))
            ->getSearchResultsUsing(fn (string $search): array => self::boxSearchResults($search, $queryModifier))
            ->getOptionLabelUsing(fn ($value): ?string => self::boxOptionLabel($value));
    }

    /**
     * @param ?\Closure(Box): string $labeler custom option-label builder
     *                                        (defaults to {@see boxLabel()})
     * @return array<int|string, string>
     */
    public static function boxSearchResults(string $search, ?\Closure $queryModifier = null, ?\Closure $labeler = null): array
    {
        $search = trim($search);

        $query = Box::query()->with('batch');
        if ($queryModifier instanceof \Closure) {
            $queryModifier($query);
        }

        if ($search === '') {
            $query->orderBy('box_number');
        } else {
            $needle = '%' . $search . '%';
            $query->where(function ($q) use ($needle) {
                $q->where('box_number', 'like', $needle)
                    ->orWhere('barcode', 'like', $needle)
                    ->orWhereHas('batch', fn ($b) => $b->where('batch_number', 'like', $needle));
            })->orderBy('box_number');
        }

        $rows = $query->limit(self::MAX_RESULTS)->get();
        $out = [];
        foreach ($rows as $r) {
            /** @var Box $r */
            $out[$r->id] = $labeler instanceof \Closure ? $labeler($r) : self::boxLabel($r);
        }

        return $out;
    }

    public static function boxLabel(Box $r): string
    {
        /** @var Batch|null $batch */
        $batch = $r->batch;
        $batchNumber = $batch instanceof Batch && $batch->batch_number !== null
            ? $batch->batch_number
            : '?';

        $type = $r->box_type ?? '—';
        $status = $r->barcode_status ?? '—';

        return "Batch {$batchNumber}/Box {$r->box_number} — {$type} — {$status}";
    }

    /**
     * Bug #34 — box-number-only label for pickers where the batch is already
     * shown separately on the record (e.g. Documents → Move box): "the
     * function should just have a box number rather than a batch and box
     * number".
     */
    public static function boxShortLabel(Box $r): string
    {
        $type = $r->box_type ?? '—';
        $status = $r->barcode_status ?? '—';

        return "Box {$r->box_number} — {$type} — {$status}";
    }

    /**
     * How a box reads when documents are moved into it: "NRA 5", or "Batch 4 /
     * Box 192 — IN". Only RAS boxes have a barcode status (client 2026-11-05).
     */
    public static function boxPickLabel(Box $r): string
    {
        $status = ($r->box_type ?? 'RAS') === 'RAS' ? $r->barcode_status : null;

        return $r->shortLabel() . (filled($status) ? ' — ' . $status : '');
    }

    /* =========================================================================
     |  Authority
     |========================================================================*/

    /**
     * Build a Select bound to an Authority FK column.
     *
     * Label format: `<citing code>: <authorised form of name>`.
     */
    public static function authority(string $name = 'authority_id'): Select
    {
        // Not bound to a relationship: a document has no single authority (it
        // threw on the document pages), and an action form saves nothing itself.
        return Select::make($name)
            ->searchable()
            ->preload()
            ->options(fn (): array => self::authoritySearchResults(''))
            ->getSearchResultsUsing(fn (string $search): array => self::authoritySearchResults($search))
            ->getOptionLabelUsing(fn ($value): ?string => self::authorityOptionLabel($value));
    }

    /**
     * Build a multi-Select bound to the BelongsToMany Authority relation.
     * Used by Document's "Authorities (Creators)" section.
     */
    public static function authoritiesMulti(string $name = 'authorities'): Select
    {
        return Select::make($name)
            ->multiple()
            ->relationship('authorities', 'surname')
            ->searchable(['identifier', 'surname', 'given_names', 'alternative_identifier', 'authorised_form_of_name'])
            ->preload()
            ->getOptionLabelFromRecordUsing(fn (Authority $r): string => self::authorityLabel($r))
            ->options(fn (): array => self::authoritySearchResults(''))
            ->getSearchResultsUsing(fn (string $search): array => self::authoritySearchResults($search))
            ->getOptionLabelsUsing(fn (array $values): array => self::authorityOptionLabels($values));
    }

    /**
     * @return array<int|string, string>
     */
    public static function authoritySearchResults(string $search): array
    {
        $search = trim($search);

        $query = Authority::query();

        if ($search === '') {
            $query->orderBy('surname');
        } elseif (preg_match('/^([^:]+):\s*(.*)$/', $search, $parts) === 1) {
            // Client 2026-11-05: options read "R611: Muscat, Elizabeth Amalia",
            // so what somebody types can read the same way.
            $query->where('alternative_identifier', trim($parts[1]))
                ->where(function ($q) use ($parts) {
                    $q->where('authorised_form_of_name', 'like', '%' . $parts[2] . '%')
                        ->when($parts[2] === '', fn ($any) => $any->orWhereNull('authorised_form_of_name'));
                })
                ->orderBy('surname');
        } else {
            $needle = '%' . $search . '%';
            $query->where(function ($q) use ($needle) {
                $q->where('identifier', 'like', $needle)
                    ->orWhere('alternative_identifier', 'like', $needle)
                    ->orWhere('surname', 'like', $needle)
                    ->orWhere('given_names', 'like', $needle)
                    ->orWhere('authorised_form_of_name', 'like', $needle);
            })->orderBy('surname');
        }

        $rows = $query->limit(self::MAX_RESULTS)->get();
        $out = [];
        foreach ($rows as $r) {
            /** @var Authority $r */
            $out[$r->id] = self::authorityLabel($r);
        }

        return $out;
    }

    /**
     * Client 2026-11-05: "This should show the Citing Reference Code: Authorised
     * form of name".
     */
    public static function authorityLabel(Authority $r): string
    {
        return $r->citingLabel();
    }

    /* =========================================================================
     |  Batch
     |========================================================================*/

    /**
     * Build a Select bound to a Batch FK column.
     *
     * Label format: `Batch <batch_number> — <type>`.
     */
    public static function batch(
        string $name = 'batch_id',
        string $relationship = 'batch',
    ): Select {
        return Select::make($name)
            ->relationship($relationship, 'batch_number')
            ->searchable(['batch_number'])
            ->preload()
            ->getOptionLabelFromRecordUsing(fn (Batch $r): string => self::batchLabel($r))
            // NAF Feedback-1 comment #9 — only ACTIVE batches are offered as a
            // selectable parent here (Box / Document forms). An already-selected
            // batch that later went inactive still renders via the label
            // resolver below, so editing an existing record is unaffected.
            ->options(fn (): array => self::batchSearchResults('', activeOnly: true))
            ->getSearchResultsUsing(fn (string $search): array => self::batchSearchResults($search, activeOnly: true))
            ->getOptionLabelUsing(fn ($value): ?string => self::batchOptionLabel($value));
    }

    /**
     * @return array<int|string, string>
     */
    public static function batchSearchResults(string $search, ?int $repositoryId = null, bool $activeOnly = false): array
    {
        $search = trim($search);

        $query = Batch::query();

        // F041 — when a repository is in context, only same-repo batches are
        // attachable (the pivot guard would reject cross-repo rows anyway).
        if ($repositoryId !== null) {
            $query->where('repository_id', $repositoryId);
        }

        // NAF Feedback-1 comment #9 — hide inactive batches from parent-selection
        // autocompletes (Box / Document). Not applied to the Accession↔Batch
        // multi-select, which passes activeOnly=false.
        if ($activeOnly) {
            $query->where('is_active', true);
        }

        if ($search === '') {
            $query->orderByRaw('batch_number + 0');
        } else {
            // Client 2026-11-05: options read "Batch 2", so "Batch 2" has to find it.
            $number = (string) preg_replace('/^batch\s+/i', '', $search);
            $needle = '%' . $search . '%';
            $query->where(function ($q) use ($needle, $number) {
                $q->where('batch_number', 'like', '%' . $number . '%')
                    ->orWhere('description', 'like', $needle)
                    ->orWhere('type', 'like', $needle);
            })->orderByRaw('batch_number + 0');
        }

        $rows = $query->limit(self::MAX_RESULTS)->get();
        $out = [];
        foreach ($rows as $r) {
            /** @var Batch $r */
            $out[$r->id] = self::batchLabel($r);
        }

        return $out;
    }

    public static function batchLabel(Batch $r): string
    {
        $type = $r->type ?? '—';

        return "Batch {$r->batch_number} — {$type}";
    }

    /* =========================================================================
     |  Series
     |========================================================================*/

    /**
     * Build a Select bound to a Series FK column.
     *
     * Label format: `<code>: <title>`, as the list column reads.
     */
    public static function series(string $name = 'series_id'): Select
    {
        return Select::make($name)
            ->relationship('series', 'code')
            ->searchable(['code', 'title'])
            ->preload()
            ->getOptionLabelFromRecordUsing(fn (Series $r): string => self::seriesLabel($r))
            ->options(fn (): array => self::seriesSearchResults(''))
            ->getSearchResultsUsing(fn (string $search): array => self::seriesSearchResults($search))
            ->getOptionLabelUsing(fn ($value): ?string => self::seriesOptionLabel($value));
    }

    /**
     * @return array<int|string, string>
     */
    public static function seriesSearchResults(string $search): array
    {
        $search = trim($search);

        $query = Series::query();

        if ($search === '') {
            $query->orderBy('code');
        } else {
            $needle = '%' . $search . '%';
            $query->where(function ($q) use ($needle) {
                $q->where('code', 'like', $needle)
                    ->orWhere('title', 'like', $needle);
            })->orderBy('code');
        }

        $rows = $query->limit(self::MAX_RESULTS)->get();
        $out = [];
        foreach ($rows as $r) {
            /** @var Series $r */
            $out[$r->id] = self::seriesLabel($r);
        }

        return $out;
    }

    public static function seriesLabel(Series $r): string
    {
        return filled($r->title) ? "{$r->code}: {$r->title}" : (string) $r->code;
    }

    /* =========================================================================
     |  Repository
     |========================================================================*/

    /**
     * Build a Select bound to a Repository FK column.
     *
     * Label format: `<code> — <name>`.
     *
     * The caller passes the query modifier (Repository selects are typically
     * scoped to the user's assigned tenants — see DocumentResource /
     * BatchResource / AccessionResource).
     */
    public static function repository(
        string $name = 'repository_id',
        ?\Closure $queryModifier = null,
    ): Select {
        // Filament injects the relationship query by name ("query"); since 5.12 it also
        // runs this modifier to check the selected value, so a caller's closure gets
        // the query positionally whatever it names its parameter.
        $relationshipQuery = static fn ($query) => $queryModifier instanceof \Closure ? ($queryModifier($query) ?? $query) : $query;

        return Select::make($name)
            ->relationship('repository', 'name', $relationshipQuery)
            ->searchable(['code', 'name'])
            ->preload()
            ->getOptionLabelFromRecordUsing(fn (Repository $r): string => self::repositoryLabel($r))
            ->options(fn (): array => self::repositorySearchResults('', $queryModifier))
            ->getSearchResultsUsing(fn (string $search): array => self::repositorySearchResults($search, $queryModifier))
            ->getOptionLabelUsing(fn ($value): ?string => self::repositoryOptionLabel($value));
    }

    /**
     * @return array<int|string, string>
     */
    public static function repositorySearchResults(string $search, ?\Closure $queryModifier = null): array
    {
        $search = trim($search);

        $query = Repository::query();
        if ($queryModifier instanceof \Closure) {
            $queryModifier($query);
        }

        if ($search === '') {
            $query->orderBy('code');
        } else {
            $needle = '%' . $search . '%';
            $query->where(function ($q) use ($needle) {
                $q->where('code', 'like', $needle)
                    ->orWhere('name', 'like', $needle);
            })->orderBy('code');
        }

        $rows = $query->limit(self::MAX_RESULTS)->get();
        $out = [];
        foreach ($rows as $r) {
            /** @var Repository $r */
            $out[$r->id] = self::repositoryLabel($r);
        }

        return $out;
    }

    public static function repositoryLabel(Repository $r): string
    {
        $name = $r->name !== null && $r->name !== '' ? $r->name : '—';

        return "{$r->code} — {$name}";
    }

    /* =========================================================================
     |  Accession
     |========================================================================*/

    /**
     * Build a Select bound to an Accession FK column (single FK, e.g. documents.accession_id).
     *
     * Label format: the accession `code` is already unique and short — we
     * keep it but append the first linked batch number when available.
     */
    public static function accession(string $name = 'accession_id'): Select
    {
        return Select::make($name)
            ->relationship('accession', 'code')
            ->searchable(['code'])
            ->preload()
            ->getOptionLabelFromRecordUsing(fn (Accession $r): string => self::accessionLabel($r))
            ->options(fn (): array => self::accessionSearchResults(''))
            ->getSearchResultsUsing(fn (string $search): array => self::accessionSearchResults($search))
            ->getOptionLabelUsing(fn ($value): ?string => self::accessionOptionLabel($value));
    }

    /**
     * Build a multi-Select bound to the BelongsToMany Accession relation on Batch.
     * Used by BatchResource's "Accessions" section.
     */
    public static function accessionsMulti(string $name = 'accessions'): Select
    {
        return Select::make($name)
            ->multiple()
            ->relationship('accessions', 'code')
            ->searchable(['code'])
            ->preload()
            ->getOptionLabelFromRecordUsing(fn (Accession $r): string => self::accessionLabel($r))
            // F041 — scope the autocomplete to the editing record's repository
            // (on edit) or the form's currently-selected repository_id (on
            // create) so admins never see foreign-repo accessions to attach.
            // null (no record, no selection) → unscoped, mirroring prior behaviour.
            ->options(fn (Get $get, ?Model $record): array => self::accessionSearchResults('', self::resolveRepositoryId($get, $record)))
            ->getSearchResultsUsing(fn (string $search, Get $get, ?Model $record): array => self::accessionSearchResults($search, self::resolveRepositoryId($get, $record)))
            ->getOptionLabelsUsing(fn (array $values): array => self::accessionOptionLabels($values));
    }

    /**
     * Build a multi-Select bound to the BelongsToMany Batch relation on Accession.
     * Used by AccessionResource's "Batches" section.
     */
    public static function batchesMulti(string $name = 'batches'): Select
    {
        return Select::make($name)
            ->multiple()
            ->relationship('batches', 'batch_number')
            ->searchable(['batch_number', 'description'])
            ->preload()
            ->getOptionLabelFromRecordUsing(fn (Batch $r): string => self::batchLabel($r))
            // F041 — scope the autocomplete to the editing record's repository
            // (on edit) or the form's currently-selected repository_id (on
            // create) so admins never see foreign-repo batches to attach.
            // null (no record, no selection) → unscoped, mirroring prior behaviour.
            ->options(fn (Get $get, ?Model $record): array => self::batchSearchResults('', self::resolveRepositoryId($get, $record)))
            ->getSearchResultsUsing(fn (string $search, Get $get, ?Model $record): array => self::batchSearchResults($search, self::resolveRepositoryId($get, $record)))
            ->getOptionLabelsUsing(fn (array $values): array => self::batchOptionLabels($values));
    }

    /**
     * @return array<int|string, string>
     */
    public static function accessionSearchResults(string $search, ?int $repositoryId = null): array
    {
        $search = trim($search);

        // Wave B — Accession no longer has a single batch; use batches() N:N.
        // Order by batch_number so ->first() deterministically returns the lowest
        // batch number for the label suffix (matching the stated label rule).
        $query = Accession::query()->with(['batches' => fn ($q) => $q->orderByRaw('batch_number + 0')]);

        // F041 — when a repository is in context, only same-repo accessions are
        // attachable (the pivot guard would reject cross-repo rows anyway).
        if ($repositoryId !== null) {
            $query->where('repository_id', $repositoryId);
        }

        if ($search === '') {
            $query->orderBy('code');
        } else {
            $needle = '%' . $search . '%';
            $query->where(function ($q) use ($needle) {
                $q->where('code', 'like', $needle)
                    ->orWhereHas('batches', fn ($b) => $b->where('batch_number', 'like', $needle));
            })->orderBy('code');
        }

        $rows = $query->limit(self::MAX_RESULTS)->get();
        $out = [];
        foreach ($rows as $r) {
            /** @var Accession $r */
            $out[$r->id] = self::accessionLabel($r);
        }

        return $out;
    }

    public static function accessionLabel(Accession $r): string
    {
        // Wave B — accession now links to multiple batches via N:N.
        // Use the first batch number (lowest batch_number) as the label suffix.
        $batches = $r->relationLoaded('batches')
            ? $r->batches
            : $r->batches()->orderByRaw('batch_number + 0')->get();

        /** @var Batch|null $first */
        $first = $batches->first();
        $batchNumber = $first instanceof Batch ? $first->batch_number : null;

        return $batchNumber !== null
            ? "{$r->code} — batch {$batchNumber}"
            : (string) $r->code;
    }

    /* =========================================================================
     |  Location
     |========================================================================*/

    /**
     * Build a Select bound to a Location FK column.
     *
     * Label format: full breadcrumb path (`Repository > Room > Shelf`).
     * The caller passes the query modifier (typically `->active()->forRepository(...)`).
     */
    public static function location(
        string $name = 'location_id',
        ?\Closure $queryModifier = null,
        string $relationship = 'location',
    ): Select {
        // Filament injects the relationship query by name ("query"); since 5.12 it also
        // runs this modifier to check the selected value, so a caller's closure gets
        // the query positionally whatever it names its parameter.
        $relationshipQuery = static fn ($query) => $queryModifier instanceof \Closure ? ($queryModifier($query) ?? $query) : $query;

        return Select::make($name)
            ->relationship($relationship, 'name', $relationshipQuery)
            ->searchable(['name', 'code'])
            ->preload()
            ->getOptionLabelFromRecordUsing(fn (Location $r): string => $r->breadcrumb())
            ->options(fn (): array => self::locationSearchResults('', $queryModifier))
            ->getSearchResultsUsing(fn (string $search): array => self::locationSearchResults($search, $queryModifier))
            ->getOptionLabelUsing(fn ($value): ?string => self::locationOptionLabel($value));
    }

    /**
     * The same picker for an action form on a document: bound to a relationship
     * it would open on the location the document has now, not on the empty field
     * "the location of the target box" or a museum location needs.
     */
    public static function locationPicker(string $name, ?\Closure $queryModifier = null): Select
    {
        return Select::make($name)
            ->searchable()
            ->preload()
            ->options(fn (): array => self::locationSearchResults('', $queryModifier))
            ->getSearchResultsUsing(fn (string $search): array => self::locationSearchResults($search, $queryModifier))
            ->getOptionLabelUsing(fn ($value): ?string => self::locationOptionLabel($value));
    }

    /**
     * @return array<int|string, string>
     */
    public static function locationSearchResults(string $search, ?\Closure $queryModifier = null): array
    {
        $search = trim($search);

        $query = self::visibleLocations(Location::query());
        if ($queryModifier instanceof \Closure) {
            $queryModifier($query);
        }

        if ($search === '') {
            $query->orderBy('path');
        } else {
            $needle = '%' . $search . '%';
            $query->where(function ($q) use ($needle) {
                $q->where('name', 'like', $needle)
                    ->orWhere('code', 'like', $needle);
            })->orderBy('path');
        }

        $rows = $query->limit(self::MAX_RESULTS)->get();
        $out = [];
        foreach ($rows as $r) {
            /** @var Location $r */
            $out[$r->id] = $r->breadcrumb();
        }

        return $out;
    }

    /* =========================================================================
     |  User (for box_movements.user_id, document_flags.flagged_by_user_id, ...)
     |========================================================================*/

    /**
     * Build a Select bound to a User FK column.
     */
    public static function user(string $name, string $relationship): Select
    {
        return Select::make($name)
            ->relationship($relationship, 'name')
            ->searchable(['name', 'email'])
            ->preload()
            ->getOptionLabelFromRecordUsing(fn (User $r): string => self::userLabel($r))
            ->options(fn (): array => self::userSearchResults(''))
            ->getSearchResultsUsing(fn (string $search): array => self::userSearchResults($search))
            ->getOptionLabelUsing(fn ($value): ?string => self::userOptionLabel($value));
    }

    /**
     * @return array<int|string, string>
     */
    public static function userSearchResults(string $search): array
    {
        $search = trim($search);

        $query = User::query();

        if ($search === '') {
            $query->orderBy('name');
        } else {
            $needle = '%' . $search . '%';
            $query->where(function ($q) use ($needle) {
                $q->where('name', 'like', $needle)
                    ->orWhere('email', 'like', $needle);
            })->orderBy('name');
        }

        $rows = $query->limit(self::MAX_RESULTS)->get();
        $out = [];
        foreach ($rows as $r) {
            /** @var User $r */
            $out[$r->id] = self::userLabel($r);
        }

        return $out;
    }

    public static function userLabel(User $r): string
    {
        $email = $r->email !== null && $r->email !== '' ? " ({$r->email})" : '';

        return "{$r->name}{$email}";
    }

    public static function boxOptionLabel(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $record = Box::withTrashed()->with('batch')->find($value);

        if ($record === null) {
            return null;
        }

        $label = self::boxLabel($record);

        if ($record->trashed()) {
            $label .= ' (deleted)';
        }

        return $label;
    }

    /**
     * Bug #33 wanted GLOBAL locations (repository_id IS NULL) to show —
     * RepositoryScope's `whereIn(repository_id, allowed)` silently drops
     * NULLs. Review finding: dropping the scope entirely leaked OTHER
     * tenants' locations into the picker. Correct scope = the user's own
     * repositories PLUS global, never a different tenant's. Reuses
     * ActiveRepository (RepositoryScope's own source of truth) so the two
     * can never diverge; privileged users (allowed === null) stay
     * unrestricted, matching RepositoryScope.
     *
     * @param Builder<Location> $query
     * @return Builder<Location>
     */
    private static function visibleLocations(Builder $query): Builder
    {
        $query->withoutGlobalScope(RepositoryScope::class);
        $allowed = ActiveRepository::allowedRepositoryIdsFor(auth()->user());
        if (auth()->check() && $allowed !== null) {
            $query->where(function ($q) use ($allowed) {
                $q->whereNull('repository_id');
                if ($allowed !== []) {
                    $q->orWhereIn('repository_id', $allowed);
                }
            });
        }

        return $query;
    }

    /**
     * F041 — resolve the repository_id to scope the multi-select autocomplete:
     * prefer the form's current `repository_id` value (covers create, where the
     * record has no id yet, and live edits), falling back to the editing
     * record's stored repository_id. Returns null when neither is available
     * (e.g. relation-manager contexts) → the search runs unscoped.
     */
    private static function resolveRepositoryId(Get $get, ?Model $record): ?int
    {
        $fromForm = $get('repository_id');
        if ($fromForm !== null && $fromForm !== '') {
            return (int) $fromForm;
        }

        $fromRecord = $record?->getAttribute('repository_id');
        if ($fromRecord !== null && $fromRecord !== '') {
            return (int) $fromRecord;
        }

        return null;
    }

    private static function documentOptionLabel(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        // withTrashed so a soft-deleted parent still shows a meaningful label
        // instead of falling back to a raw ID or blank string.
        $record = Document::withTrashed()->with('authorities')->find($value);

        if ($record === null) {
            return null;
        }

        $label = self::documentLabel($record);

        if ($record->trashed()) {
            $label .= ' (deleted)';
        }

        return $label;
    }

    private static function authorityOptionLabel(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $record = Authority::withTrashed()->find($value);

        if ($record === null) {
            return null;
        }

        $label = self::authorityLabel($record);

        if ($record->trashed()) {
            $label .= ' (deleted)';
        }

        return $label;
    }

    /**
     * @param array<int, int|string> $values
     * @return array<int|string, string>
     */
    private static function authorityOptionLabels(array $values): array
    {
        if ($values === []) {
            return [];
        }

        $rows = Authority::withTrashed()->whereIn('id', $values)->get();
        $out = [];
        foreach ($rows as $r) {
            /** @var Authority $r */
            $label = self::authorityLabel($r);
            if ($r->trashed()) {
                $label .= ' (deleted)';
            }
            $out[$r->id] = $label;
        }

        return $out;
    }

    private static function batchOptionLabel(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $record = Batch::withTrashed()->find($value);

        if ($record === null) {
            return null;
        }

        $label = self::batchLabel($record);

        if ($record->trashed()) {
            $label .= ' (deleted)';
        }

        return $label;
    }

    private static function seriesOptionLabel(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $record = Series::withTrashed()->find($value);

        if ($record === null) {
            return null;
        }

        $label = self::seriesLabel($record);

        if ($record->trashed()) {
            $label .= ' (deleted)';
        }

        return $label;
    }

    private static function repositoryOptionLabel(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $record = Repository::withTrashed()->find($value);

        if ($record === null) {
            return null;
        }

        $label = self::repositoryLabel($record);

        if ($record->trashed()) {
            $label .= ' (deleted)';
        }

        return $label;
    }

    private static function accessionOptionLabel(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        // Wave B — Accession no longer has a single batch; eager-load batches().
        // Order by batch_number so the label suffix deterministically shows the lowest number.
        $record = Accession::withTrashed()->with(['batches' => fn ($q) => $q->orderByRaw('batch_number + 0')])->find($value);

        if ($record === null) {
            return null;
        }

        $label = self::accessionLabel($record);

        if ($record->trashed()) {
            $label .= ' (deleted)';
        }

        return $label;
    }

    /**
     * @param array<int, int|string> $values
     * @return array<int|string, string>
     */
    private static function accessionOptionLabels(array $values): array
    {
        if ($values === []) {
            return [];
        }

        // Order by batch_number so the label suffix deterministically shows the lowest number.
        $rows = Accession::withTrashed()->with(['batches' => fn ($q) => $q->orderByRaw('batch_number + 0')])->whereIn('id', $values)->get();
        $out = [];
        foreach ($rows as $r) {
            /** @var Accession $r */
            $label = self::accessionLabel($r);
            if ($r->trashed()) {
                $label .= ' (deleted)';
            }
            $out[$r->id] = $label;
        }

        return $out;
    }

    /**
     * @param array<int, int|string> $values
     * @return array<int|string, string>
     */
    private static function batchOptionLabels(array $values): array
    {
        if ($values === []) {
            return [];
        }

        $rows = Batch::withTrashed()->whereIn('id', $values)->get();
        $out = [];
        foreach ($rows as $r) {
            /** @var Batch $r */
            $label = self::batchLabel($r);
            if ($r->trashed()) {
                $label .= ' (deleted)';
            }
            $out[$r->id] = $label;
        }

        return $out;
    }

    private static function locationOptionLabel(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        // The picker lists global locations: one picked must have a label too,
        // a Select without one refuses the value as invalid.
        $record = self::visibleLocations(Location::withTrashed())->find($value);

        if ($record === null) {
            return null;
        }

        $label = $record->breadcrumb();

        if ($record->trashed()) {
            $label .= ' (deleted)';
        }

        return $label;
    }

    private static function userOptionLabel(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $record = User::withTrashed()->find($value);

        if ($record === null) {
            return null;
        }

        $label = self::userLabel($record);

        if ($record->trashed()) {
            $label .= ' (deleted)';
        }

        return $label;
    }
}
