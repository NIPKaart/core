<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\App\StoreDatasetImportRequest;
use App\Models\DatasetImport;
use App\Models\ParkingMunicipal;
use App\Models\ParkingOffstreet;
use App\Services\AerialImagery;
use App\Services\DatasetDeliveryService;
use App\Services\DatasetImports;
use App\Services\MunicipalImportService;
use App\Services\MunicipalProvenance;
use App\Services\OffstreetImportService;
use App\Services\SourceOverview;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class DatasetImportController extends Controller
{
    public function index(Request $request, SourceOverview $overview): Response
    {
        Gate::authorize('viewAny', DatasetImport::class);

        $request->validate([
            'q' => ['nullable', 'string', 'max:200'], 'state' => ['nullable', 'in:all,pending,published,rejected,superseded'],
            'dataset' => ['nullable', 'integer', 'exists:dataset_sources,id'], 'tab' => ['nullable', 'in:sources,deliveries'],
            'search' => ['nullable', 'string', 'max:200'], 'status' => ['nullable', Rule::in(['all', 'attention', ...SourceOverview::STATUSES])],
            'type' => ['nullable', 'in:all,municipal,offstreet,proposals'], 'country' => ['nullable', 'string', 'size:2'],
            'page' => ['nullable', 'integer', 'min:1'], 'source' => ['nullable', 'integer'],
        ]);
        $query = trim($request->string('q')->toString());
        $state = $request->string('state', 'all')->toString() ?: 'all';
        $sourceFilters = [
            'search' => trim($request->string('search')->toString()),
            'status' => $request->string('status', 'all')->toString() ?: 'all',
            'type' => $request->string('type', 'all')->toString() ?: 'all',
            'country' => $request->filled('country') ? strtoupper($request->string('country')->toString()) : null,
        ];
        $rows = $overview->rows();
        $imports = function () use ($request, $state, $query): LengthAwarePaginator {
            $imports = DatasetImport::with('datasetSource:id,name,target_type,last_published_retrieved_at')
                ->when($request->filled('dataset'), fn (Builder $builder) => $builder->where('dataset_source_id', $request->integer('dataset')))
                ->when(in_array($state, ['published', 'rejected']), fn (Builder $builder) => $builder->where('state', $state))
                ->when(in_array($state, ['pending', 'superseded']), fn (Builder $builder) => $builder->superseded($state === 'superseded'))
                ->when($query !== '', fn (Builder $builder) => $builder->whereHas('datasetSource', fn (Builder $source) => $source->where('name', 'ilike', '%'.$query.'%')))
                ->latest('id')->paginate(20)->withQueryString();
            $superseded = DatasetImport::whereKey($imports->getCollection()->modelKeys())->superseded()->pluck('id')->flip();

            return $imports->through(fn (DatasetImport $import) => [...$import->toArray(), 'superseded' => $superseded->has($import->id)]);
        };

        return Inertia::render('backend/imports/index', [
            'datasets' => $rows->map(fn (array $row) => Arr::only($row, ['id', 'name']))->values(),
            'sources' => fn () => $this->paginateSources($request, $rows, $sourceFilters),
            'summary' => [
                ...collect(SourceOverview::STATUSES)->mapWithKeys(fn (string $status) => [$status => $rows->where('status', $status)->count()])->all(),
                'total' => $rows->count(),
                'processing' => $rows->contains('processing', true),
            ],
            'countries' => $rows->pluck('country')->filter()->unique()->sort()->values(),
            'imports' => $imports,
            'filters' => [
                'q' => $query, 'state' => $state, 'dataset' => $request->filled('dataset') ? $request->integer('dataset') : null,
                'tab' => $request->string('tab', 'sources')->toString(), ...$sourceFilters,
                // A notification link opens this source's detail sheet.
                'source' => $request->filled('source') ? $request->integer('source') : null,
            ],
        ]);
    }

    /**
     * Filters and pages the overview; the default order puts sources that need an administrator first.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array{search: string, status: string, type: string, country: ?string}  $filters
     */
    private function paginateSources(Request $request, Collection $rows, array $filters): LengthAwarePaginator
    {
        $needle = mb_strtolower($filters['search']);
        $filtered = $rows
            ->when($needle !== '', fn (Collection $rows) => $rows->filter(fn (array $row) => str_contains(mb_strtolower(implode(' ', [
                $row['name'], $row['code'], $row['municipality_name'], $row['municipality_code'], $row['publisher'],
            ])), $needle)))
            ->when($filters['status'] === 'attention', fn (Collection $rows) => $rows->whereIn('status', SourceOverview::ATTENTION))
            ->when(! in_array($filters['status'], ['all', 'attention'], true), fn (Collection $rows) => $rows->where('status', $filters['status']))
            ->when($filters['type'] !== 'all', fn (Collection $rows) => $rows->where('target_type', $filters['type']))
            ->when($filters['country'] !== null, fn (Collection $rows) => $rows->where('country', $filters['country']))
            ->sortBy([fn (array $a, array $b) => array_search($a['status'], SourceOverview::STATUSES) <=> array_search($b['status'], SourceOverview::STATUSES), ['name', 'asc']])
            ->values();
        $perPage = 25;
        $page = max(1, min((int) $request->query('page', 1), (int) max(1, ceil($filtered->count() / $perPage))));

        return (new LengthAwarePaginator($filtered->forPage($page, $perPage)->values(), $filtered->count(), $perPage, $page, [
            'path' => $request->url(), 'pageName' => 'page',
        ]))->withQueryString();
    }

    public function store(StoreDatasetImportRequest $request, DatasetDeliveryService $service): RedirectResponse
    {
        $import = $service->upload($request->file('file')->getContent(), $request->user());

        return to_route('app.imports.show', $import);
    }

    public function show(Request $request, DatasetImport $datasetImport, DatasetImports $imports, MunicipalProvenance $provenance, AerialImagery $imagery): Response
    {
        Gate::authorize('view', $datasetImport);
        $service = $imports->forSource($datasetImport->datasetSource);
        $review = $service instanceof MunicipalImportService
            ? $service->review($datasetImport, preview: true)
            : $service->review($datasetImport);
        $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'filter' => ['nullable', 'in:all,changes,geometry,identity,new,changed,unchanged,missing,conflict'],
        ]);
        $query = trim($request->string('q')->toString());
        $defaultFilter = $datasetImport->state === 'pending' ? 'changes' : 'all';
        $filter = $request->string('filter', $defaultFilter)->toString() ?: $defaultFilter;
        $review['geometry_ids'] = array_values(array_column(array_filter($review['rows'], fn (array $row): bool => $row['geometry_review_required'] ?? false), 'external_id'));
        $review['identity_count'] = count(array_filter($review['rows'], fn (array $row): bool => ($row['identity']['method'] ?? null) === 'review'));
        if ($datasetImport->state === 'pending' && $datasetImport->datasetSource->target_type === 'municipal') {
            $review['identity_suggestions'] = collect($review['rows'])
                ->filter(fn (array $row) => isset($row['identity']['suggested_id']))
                ->take(100)->map(function (array $row): array {
                    $identity = $row['identity'];
                    $candidate = collect($identity['candidates'])->firstWhere('id', $identity['suggested_id']);

                    return [
                        'external_id' => $row['external_id'], 'street' => $row['after']['street'],
                        'street_evidence' => $candidate['street_evidence'] ?? null,
                        'contained' => $candidate['point_in_polygon'], 'previous' => $candidate['name'], 'previous_id' => $candidate['previous_external_id'],
                        'edge' => $candidate['near_edge'] ? $candidate['edge_distance'] : null,
                        'distance' => round($candidate['distance_metres'], 1),
                    ];
                })->values();
        }
        $review['map_points'] = array_values(array_map(fn (array $row): array => [
            'external_id' => $row['external_id'], 'title' => $row['after']['street'] ?? $row['after']['name'] ?? $row['before']['street'] ?? $row['before']['name'] ?? $row['external_id'],
            'status' => $row['status'], 'point' => $row['point'], 'review_required' => $row['geometry_review_required'] ?? false,
        ], array_filter($review['rows'], fn (array $row): bool => isset($row['point']))));
        $rows = array_values(array_filter($review['rows'], function (array $row) use ($query, $filter): bool {
            $matchesFilter = match ($filter) {
                'all' => true,
                'changes' => $row['status'] !== 'unchanged',
                'geometry' => $row['geometry_review_required'] ?? false,
                'identity' => ($row['identity']['method'] ?? null) === 'review',
                default => $row['status'] === $filter,
            };
            $searchable = implode(' ', [$row['external_id'], $row['after']['street'] ?? $row['after']['name'] ?? '', $row['before']['street'] ?? $row['before']['name'] ?? '']);

            return $matchesFilter && ($query === '' || mb_stripos($searchable, $query) !== false);
        }));
        $total = count($rows);
        $pages = max(1, (int) ceil($total / 25));
        $page = max(1, min((int) $request->query('page', 1), $pages));
        // Use the entire delivery, including assignments outside the current filter and page.
        $assigned = [];
        foreach ($review['identities'] ?? [] as $identity) {
            if ($identity['method'] === 'regulation_group') {
                foreach ($identity['decision']['facility_ids'] as $member) {
                    $assigned[$member] = implode(', ', $identity['decision']['incoming_ids']);
                }
            }
            if ($identity['facility_id'] !== null && $identity['method'] !== 'review') {
                $assigned[$identity['facility_id']] = $identity['external_id'];
            }
        }
        $review['rows'] = array_slice($rows, ($page - 1) * 25, 25);
        $candidateIds = collect($review['rows'])->flatMap(fn (array $row): array => $row['identity']['candidates'] ?? [])->pluck('id')->unique();
        $model = $datasetImport->datasetSource->target_type === 'offstreet' ? ParkingOffstreet::class : ParkingMunicipal::class;
        $candidates = $model::query()->where('dataset_source_id', $datasetImport->dataset_source_id)->whereIn('id', $candidateIds)->get(['id', 'source_record'])->keyBy('id');
        foreach ($review['rows'] as &$row) {
            if (isset($row['identity'])) {
                foreach ($row['identity']['candidates'] as &$candidate) {
                    $other = $assigned[$candidate['id']] ?? null;
                    $candidate['assigned_to'] = $other !== $row['external_id'] ? $other : null;
                    $candidate['source'] = $candidates->get($candidate['id'])?->source_record;
                }
                unset($candidate);
            }
        }
        unset($row, $review['identities']);

        return Inertia::render('backend/imports/show', [
            'import' => [...$datasetImport->toArray(), 'superseded' => $datasetImport->isSuperseded()], 'dataset' => $datasetImport->datasetSource,
            'municipalityName' => $datasetImport->datasetSource->municipality->name,
            'times' => $provenance->importTimes($datasetImport),
            'imagery' => $imagery->forCountry($datasetImport->datasetSource->municipality->country?->code),
            'review' => $review, 'page' => $page, 'pages' => $pages,
            'total' => $total, 'filters' => ['q' => $query, 'filter' => $filter],
        ]);
    }

    public function update(Request $request, DatasetImport $datasetImport, DatasetImports $imports, OffstreetImportService $offstreet, MunicipalImportService $municipal): RedirectResponse
    {
        Gate::authorize('update', $datasetImport);
        $data = $request->validate([
            'decision' => ['required', 'in:publish,publish_snapshot,publish_snapshot_exception,reject,resolve_identity,confirm_suggestions,resolve_group,preserve_group'], 'reason' => ['nullable', 'string', 'max:2000'],
            'review_token' => ['required', 'string', 'size:64'],
            'group_key' => ['required_if:decision,resolve_group,preserve_group', 'string', 'size:64'],
            'group_targets' => ['prohibited_if:decision,preserve_group', 'required_if:decision,resolve_group', 'array', 'list', 'min:2', 'max:100'],
            'group_targets.*' => ['required', 'uuid', 'distinct'],
            'suggestion_ids' => ['required_if:decision,confirm_suggestions', 'array', 'list', 'min:1', 'max:100'],
            'suggestion_ids.*' => ['required', 'string', 'distinct:strict', 'max:255'],
            'external_id' => ['required_if:decision,resolve_identity', 'string', 'max:255'],
            'facility_id' => ['nullable', 'string', 'max:255'],
            'geometry_reviewed' => ['sometimes', 'boolean'],
            'snapshot_token' => ['required_if:decision,publish_snapshot,publish_snapshot_exception', 'string', 'size:64'],
        ]);
        if (in_array($data['decision'], ['resolve_identity', 'confirm_suggestions', 'resolve_group', 'preserve_group'], true)) {
            if (trim($data['reason'] ?? '') === '') {
                throw ValidationException::withMessages(['reason' => 'Een locatiekoppeling vereist een reden.']);
            }
            if (in_array($data['decision'], ['resolve_group', 'preserve_group'], true)) {
                abort_unless($datasetImport->datasetSource->target_type === 'municipal', 422);
                $municipal->resolveGroup($datasetImport, $request->user(), $data['group_key'], $data['decision'] === 'preserve_group' ? null : $data['group_targets'], $data['reason'], $data['review_token']);

                return back();
            }
            if ($data['decision'] === 'confirm_suggestions') {
                abort_unless($datasetImport->datasetSource->target_type === 'municipal', 422);
                $municipal->confirmSuggestions($datasetImport, $request->user(), $data['suggestion_ids'], $data['reason'], $data['review_token']);

                return back();
            }
            ($datasetImport->datasetSource->target_type === 'offstreet' ? $offstreet : $municipal)->resolveIdentity($datasetImport, $request->user(), $data['external_id'], $data['facility_id'] ?? null, $data['reason'], $data['review_token']);

            return back();
        }
        $snapshot = in_array($data['decision'], ['publish_snapshot', 'publish_snapshot_exception'], true);
        $imports->forSource($datasetImport->datasetSource)->decide($datasetImport, $request->user(), $data['decision'], $data['reason'] ?? null, $snapshot ? $data['snapshot_token'] : $data['review_token'], (bool) ($data['geometry_reviewed'] ?? false));

        return $snapshot || $data['decision'] === 'publish'
            ? to_route('app.imports.index')
            : to_route('app.imports.show', $datasetImport);
    }
}
