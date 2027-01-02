<?php

namespace App\Services;

use App\Contracts\DatasetImporter;
use App\Models\DatasetImport;
use App\Models\DatasetSource;
use App\Models\ParkingMunicipal;
use App\Models\User;
use App\Support\MunicipalSnapshot;
use App\Support\StockholmRegulation;
use App\Traits\StagesDatasetImports;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MunicipalImportService implements DatasetImporter
{
    use StagesDatasetImports;

    public const string IDENTITY_BLOCKER = 'Beoordeel eerst de onzekere locatiekoppelingen.';

    public function __construct(private MunicipalSnapshot $snapshot, private MunicipalIdentityService $identity, private DatasetPublicationPolicy $publicationPolicy, private StockholmContinuity $continuity) {}

    /** @return array<string, mixed> */
    protected function decodeSnapshot(string $json): array
    {
        return $this->snapshot->decode($json);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    protected function validateRecords(array $data, DatasetSource $source): array
    {
        return $this->snapshot->validate($data, $source);
    }

    /** @return array<string, mixed> */
    public function review(DatasetImport $import, bool $lock = false, bool $preview = false): array
    {
        $source = $import->datasetSource;
        $query = ParkingMunicipal::where('dataset_source_id', $source->id)->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }
        $existing = $query->get()->keyBy('id');
        $all = $preview ? clone $existing : null;
        $identities = $this->identity->resolve($import, $existing);
        $groups = $import->state === 'pending' && StockholmRegulation::appliesTo($source)
            ? $this->continuity->review($import, $identities, $existing) : [];
        $groupMembers = [];
        $rows = [];
        $counts = ['new' => 0, 'changed' => 0, 'unchanged' => 0, 'missing' => 0, 'conflict' => 0];
        foreach ($import->records as $index => $record) {
            $id = $record['source']['external_id'];
            $identity = $identities[$index];
            $members = $identity['method'] === 'regulation_group' ? $identity['decision']['facility_ids'] : [];
            // Both retained claims have identical values. Compare once per incoming row without presenting a UUID binding.
            $space = $existing->get($members[0] ?? $identity['facility_id']);
            foreach ($members as $member) {
                $groupMembers[$member] = true;
            }
            $before = $members ? [
                ...$identity['decision']['previous_source'],
                'external_id' => implode(', ', $identity['decision']['previous_ids']),
            ] : $space?->source_record;
            $previousValues = $space?->last_imported_values;
            $previousDerivation = $space?->geometry_derivation;
            $fields = [];
            $conflicts = [];
            if ($space) {
                foreach (array_unique([...array_keys($record['source']), ...array_keys($before ?? [])]) as $field) {
                    $value = $record['source'][$field] ?? null;
                    $previous = $before[$field] ?? null;
                    if ($field === 'source_attributes') {
                        $value = $this->comparableSourceAttributes($value ?? []);
                        $previous = $this->comparableSourceAttributes($previous ?? []);
                    }
                    if (MunicipalSnapshot::fingerprint($value) !== MunicipalSnapshot::fingerprint($previous)) {
                        $fields[] = $field;
                    }
                }
                foreach ($record['values'] as $field => $value) {
                    if ($previousValues === null || (MunicipalSnapshot::fingerprint($this->value($space, $field)) !== MunicipalSnapshot::fingerprint($previousValues[$field]) && MunicipalSnapshot::fingerprint($value) !== MunicipalSnapshot::fingerprint($previousValues[$field]) && MunicipalSnapshot::fingerprint($value) !== MunicipalSnapshot::fingerprint($this->value($space, $field)))) {
                        $conflicts[] = $field;
                    }
                }
            }
            if ($space && MunicipalSnapshot::fingerprint($record['geometry_derivation'] ?? null) !== MunicipalSnapshot::fingerprint($previousDerivation)) {
                $fields[] = 'geometry_derivation';
            }
            $status = $identity['method'] === 'review' ? 'conflict' : (! $space ? 'new' : ($conflicts ? 'conflict' : ($fields ? 'changed' : 'unchanged')));
            $counts[$status]++;
            $rows[] = [
                'external_id' => $id, 'identity' => $identity, 'status' => $status, 'fields' => $fields, 'conflicts' => $conflicts,
                'before' => $before, 'after' => $record['source'],
                'geometry_derivation' => $record['geometry_derivation'] ?? null,
                'geometry_review_required' => ! empty($record['geometry_derivation']) && (! $space
                    || MunicipalSnapshot::fingerprint($record['source']['geometry']) !== MunicipalSnapshot::fingerprint($before['geometry'] ?? null)
                    || MunicipalSnapshot::fingerprint($record['geometry_derivation']) !== MunicipalSnapshot::fingerprint($previousDerivation)),
                'previous_geometry_derivation' => $previousDerivation,
                'point' => ['latitude' => $record['values']['latitude'], 'longitude' => $record['values']['longitude']],
                'current' => $members ? null : $space?->only(['id', 'number', 'street', 'orientation', 'latitude', 'longitude', 'visibility']),
            ];
            if (! $members) {
                $existing->forget($identity['facility_id']);
            }
        }
        $existing->forget(array_keys($groupMembers));
        // Keep hidden locations available for matching. A later source sighting ends the snapshot exclusion.
        $existing = $existing->whereNull('missing_since');
        if ($existing->contains('visibility', false)) {
            $hidden = DB::table('parking_municipal_spaces as space')
                ->join('dataset_imports as last_seen', 'last_seen.id', '=', 'space.published_import_id')
                ->join('dataset_imports as snapshot', 'snapshot.dataset_source_id', '=', 'space.dataset_source_id')
                ->where('space.dataset_source_id', $source->id)
                ->where('space.visibility', false)
                ->where('snapshot.state', 'published')
                ->where('snapshot.retrieved_at', '<', $import->retrieved_at)
                ->whereColumn('snapshot.retrieved_at', '>', 'last_seen.retrieved_at')
                ->whereNotNull('snapshot.publication_checks->snapshot->hide')
                ->whereRaw("jsonb_exists(snapshot.publication_checks->'snapshot'->'hide', space.id::text)")
                ->pluck('space.id');
            $existing->forget($hidden->all());
        }
        foreach ($existing as $space) {
            $counts['missing']++;
            $rows[] = ['external_id' => $space->source_record['external_id'] ?? $space->external_id, 'status' => 'missing', 'fields' => [], 'conflicts' => [], 'before' => $space->source_record, 'after' => null, 'point' => ['latitude' => $space->latitude, 'longitude' => $space->longitude], 'current' => $space->only(['id', 'visibility'])];
        }
        $rows = collect($rows)->sortByDesc(fn ($row) => $row['geometry_review_required'] ?? false)->values()->all();
        $derivations = count(array_filter($rows, fn ($row) => $row['geometry_review_required'] ?? false));
        $blockers = [];
        if (MunicipalSnapshot::fingerprint($source->configuration()) !== MunicipalSnapshot::fingerprint(Arr::except($import->dataset_config, ['publication_enabled']))) {
            $blockers[] = 'De datasetconfiguratie is gewijzigd sinds ontvangst. Lever een nieuw bestand aan.';
        }
        if ($source->last_published_retrieved_at && $import->retrieved_at->lessThanOrEqualTo($source->last_published_retrieved_at)) {
            $blockers[] = 'Deze levering is niet nieuwer dan de laatst gepubliceerde levering.';
        }
        if (collect($identities)->contains('method', 'review')) {
            $blockers[] = self::IDENTITY_BLOCKER;
        }
        if (collect($rows)->contains(fn (array $row): bool => $row['conflicts'] !== [])) {
            $blockers[] = 'Bronwijzigingen conflicteren met handmatig aangepaste velden. Publicatie is geblokkeerd.';
        }

        $review = ['identity_groups' => $groups, 'identities' => $identities, 'rows' => $rows, 'counts' => $counts, 'derivations' => $derivations, 'blockers' => $blockers, 'token' => MunicipalSnapshot::fingerprint([$source->configuration(), $source->last_published_retrieved_at, $rows, $import->identity_decisions, $groups])];
        if ($all !== null && $import->state === 'pending' && ($counts['missing'] || $counts['conflict'])) {
            $review['snapshot'] = MunicipalSnapshotPlan::preview($import, $review, $all, $this->publicationPolicy);
        }

        return $review;
    }

    /** Records an explicit identity decision without changing published municipal spaces. */
    public function resolveIdentity(DatasetImport $import, User $actor, string $externalId, ?string $facilityId, string $reason, string $token): void
    {
        $this->recordIdentities($import, $actor, [$externalId], $facilityId, $reason, $token, false);
    }

    /** @param  list<string>  $externalIds */
    public function confirmSuggestions(DatasetImport $import, User $actor, array $externalIds, string $reason, string $token): void
    {
        $this->recordIdentities($import, $actor, $externalIds, null, $reason, $token, true);
    }

    /** @param list<string>|null $targets Null explicitly preserves a pair as a set. */
    public function resolveGroup(DatasetImport $import, User $actor, string $key, ?array $targets, string $reason, string $token): void
    {
        $this->recordIdentities($import, $actor, [], null, $reason, $token, false, $key, $targets);
    }

    /**
     * @param  list<string>  $externalIds
     * @param  list<string>|null  $targets
     */
    private function recordIdentities(DatasetImport $import, User $actor, array $externalIds, ?string $facilityId, string $reason, string $token, bool $suggested, ?string $groupKey = null, ?array $targets = []): void
    {
        Gate::forUser($actor)->authorize('update', $import);
        DB::transaction(function () use ($import, $actor, $externalIds, $facilityId, $reason, $token, $suggested, $groupKey, $targets) {
            $source = DatasetSource::whereKey($import->dataset_source_id)->lockForUpdate()->firstOrFail();
            $import = DatasetImport::whereKey($import->id)->lockForUpdate()->firstOrFail();
            $import->setRelation('datasetSource', $source);
            $review = $this->review($import, true);
            if ($import->state !== 'pending' || $import->isSuperseded() || ! hash_equals($review['token'], $token)) {
                throw ValidationException::withMessages(['identity' => 'De levering is veranderd of al beoordeeld. Bekijk de verschillen opnieuw.']);
            }
            if ($groupKey !== null) {
                $group = collect($review['identity_groups'])->firstWhere('key', '===', $groupKey);
                if ($targets === null) {
                    if (empty($group['continuity']) || trim($reason) === '') {
                        throw ValidationException::withMessages(['identity' => 'Controleer de groep opnieuw.']);
                    }
                    $decisions = $import->identity_decisions ?? [];
                    $key = 'pair:'.$groupKey;
                    $decisions[$key] = [...$group['continuity'], 'reason' => $reason, 'actor_id' => $actor->id,
                        'decided_at' => now()->toISOString(), 'previous' => $decisions[$key] ?? null];
                    $import->forceFill(['identity_decisions' => $decisions])->save();

                    return;
                }
                $allowed = array_column($group['retained'] ?? [], 'id');
                $submitted = $targets;
                sort($allowed, SORT_STRING);
                sort($submitted, SORT_STRING);
                if ($group === null || $allowed !== $submitted || trim($reason) === '') {
                    throw ValidationException::withMessages(['identity' => 'Controleer alle koppelingen in deze groep opnieuw.']);
                }
                $externalIds = array_column($group['incoming'], 'external_id');
            }
            $identities = collect($review['identities'])->keyBy('external_id');
            if ($facilityId !== null && ! ParkingMunicipal::where('dataset_source_id', $source->id)->whereKey($facilityId)->exists()) {
                throw ValidationException::withMessages(['identity' => 'De gekoppelde locatie hoort niet bij deze dataset.']);
            }
            $decisions = $import->identity_decisions ?? [];
            foreach ($externalIds as $index => $externalId) {
                $row = $identities->get($externalId);
                if ($row === null || ($suggested && $row['suggested_id'] === null)) {
                    throw ValidationException::withMessages(['identity' => 'Controleer de voorgestelde koppelingen opnieuw.']);
                }
                $key = hash('sha256', $externalId);
                $decisions[$key] = [
                    'facility_id' => $suggested ? $row['suggested_id'] : ($targets[$index] ?? $facilityId),
                    'reason' => $reason, 'actor_id' => $actor->id,
                    'decided_at' => now()->toISOString(), 'previous' => $decisions[$key] ?? null,
                ];
            }
            $import->forceFill(['identity_decisions' => $decisions])->save();
        });
    }

    protected function publish(DatasetImport $import, DatasetSource $source, ?array $plan = null): void
    {
        $municipality = $source->municipality;
        $existing = ParkingMunicipal::where('dataset_source_id', $source->id)->orderBy('id')->get()->keyBy('id');
        $identities = $this->identity->resolve($import, $existing);
        if (StockholmRegulation::appliesTo($source)) {
            $this->continuity->review($import, $identities, $existing);
        }
        $new = array_fill_keys($plan['new'] ?? [], true);
        foreach ($identities as $index => $identity) {
            if ($identity['method'] !== 'review') {
                continue;
            }
            if (! isset($new[$identity['external_id']]) || $identity['facility_id'] !== null || $identity['decision'] !== null) {
                throw ValidationException::withMessages(['identity' => 'Controleer de koppelingen opnieuw.']);
            }
            $identities[$index]['method'] = 'new';
            $identities[$index]['suggested_id'] = null;
        }
        $seen = [];
        $updates = [];
        $before = [];
        foreach ($import->records as $index => $record) {
            $externalId = $record['source']['external_id'];
            if ($identities[$index]['method'] === 'regulation_group') {
                // Keep the last individual source records intact. This delivery owns both unassigned source records.
                foreach ($identities[$index]['decision']['facility_ids'] as $member) {
                    if (! isset($before[$member])) {
                        $before[$member] = Arr::except($existing->get($member)->getAttributes(), ['location']);
                        $seen[] = $member;
                    }
                }

                continue;
            }
            $space = $existing->get($identities[$index]['facility_id']);
            $id = $space?->id ?? (string) Str::uuid();
            $identities[$index]['facility_id'] = $id;
            $seen[] = $id;
            if ($space && MunicipalSnapshot::fingerprint($space->source_record) === MunicipalSnapshot::fingerprint($record['source']) && MunicipalSnapshot::fingerprint($space->geometry_derivation) === MunicipalSnapshot::fingerprint($record['geometry_derivation'] ?? null)) {
                continue;
            }
            $values = $record['values'];
            if ($space) {
                foreach ($values as $field => $value) {
                    if ($space->last_imported_values === null || MunicipalSnapshot::fingerprint($this->value($space, $field)) !== MunicipalSnapshot::fingerprint($space->last_imported_values[$field])) {
                        $values[$field] = $this->value($space, $field);
                    }
                }
            }
            $before[$id] = $space?->getAttributes();
            unset($before[$id]['location']);
            $updates[] = [
                'id' => $id, 'dataset_source_id' => $source->id, 'external_id' => $externalId,
                'country_id' => $municipality->country_id, 'province_id' => $municipality->province_id, 'municipality_id' => $municipality->id,
                ...$values, 'visibility' => $space?->visibility ?? true,
                'source_record' => json_encode($record['source'], JSON_THROW_ON_ERROR),
                'geometry_derivation' => isset($record['geometry_derivation']) ? json_encode($record['geometry_derivation'], JSON_THROW_ON_ERROR) : null,
                'last_imported_values' => json_encode($record['values'], JSON_THROW_ON_ERROR),
                'last_checked_at' => now(), 'created_at' => $space?->created_at ?? now(), 'updated_at' => now(),
            ];
        }
        foreach (array_chunk($updates, 100) as $chunk) {
            ParkingMunicipal::upsert($chunk, ['id'], ['street', 'number', 'orientation', 'latitude', 'longitude', 'source_record', 'geometry_derivation', 'last_imported_values', 'last_checked_at', 'updated_at']);
        }
        ParkingMunicipal::where('dataset_source_id', $source->id)
            ->whereIn('id', $seen)
            ->toBase()->update(['last_checked_at' => now(), 'published_import_id' => $import->id]);
        $hide = array_keys($plan['hide'] ?? []);
        if ($hide !== []) {
            foreach ($hide as $id) {
                $before[$id] = Arr::except($existing->get($id)->getAttributes(), ['location']);
            }
            // Avoid the model hook that deletes favorites. Roll back if contributions arrived during publication.
            ParkingMunicipal::whereKey($hide)->update(['visibility' => false]);
            if (MunicipalSnapshotPlan::protectedIds($hide) !== []) {
                throw ValidationException::withMessages(['decision' => 'Controleer de gewijzigde locaties opnieuw.']);
            }
        }
        $this->reconcileAbsences($source, $import, $seen, $existing, $before);
        $import->before_values = $before;
        $import->identity_resolution = $identities;
    }

    /**
     * @param  list<string>  $seen
     * @param  Collection<string, ParkingMunicipal>  $existing
     * @param  array<string, mixed>  $before
     */
    private function reconcileAbsences(DatasetSource $source, DatasetImport $import, array $seen, Collection $existing, array &$before): void
    {
        $hours = $source->expected_interval_hours * config('dataset-deliveries.late_after_intervals');
        if ($import->records === [] || $import->retrieved_at->lt(now()->subHours($hours))) {
            return;
        }

        $spaces = ParkingMunicipal::where('dataset_source_id', $source->id)
            ->whereHas('publishedImport', fn ($query) => $query->where('dataset_config->selection', $source->selection));
        (clone $spaces)->whereNotNull('missing_since')->whereIn('id', $seen)
            ->update(['visibility' => true, 'missing_since' => null]);

        // Only visible locations enter automatic absence tracking. Keep manual hides intact.
        $missing = $existing->toBase()->except($seen);
        $hide = $missing->where('visibility', true)->except(array_keys($import->publication_checks['snapshot']['hide'] ?? []));
        foreach ($hide as $id => $space) {
            $before[$id] = Arr::except($space->getAttributes(), ['location']);
        }
        if ($hide->isNotEmpty()) {
            (clone $spaces)->whereKey($hide->keys()->all())->where('visibility', true)
                ->update(['visibility' => false, 'missing_since' => $import->retrieved_at->toISOString()]);
        }

        // A fresh delivery after an outage must not purge locations on its own.
        if (! $source->last_published_retrieved_at || $source->last_published_retrieved_at->lt($import->retrieved_at->subHours($hours))) {
            return;
        }

        $expired = $missing->filter(fn (ParkingMunicipal $space): bool => $space->missing_since !== null
            && $space->missing_since->lte($import->retrieved_at->subDays(90))
            && ! MunicipalSnapshotPlan::corrected($space));
        $ids = $expired->keys()->all();
        if ($ids !== []) {
            $spaces->whereKey(array_diff($ids, MunicipalSnapshotPlan::protectedIds($ids)))
                ->where('visibility', false)->whereNotNull('missing_since')->delete();
        }
    }

    /** @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function comparableSourceAttributes(array $attributes): array
    {
        $attributes = Arr::except($attributes, ['version_date']);
        if (isset($attributes['regimes'])) {
            $attributes['regimes'] = collect($attributes['regimes'])
                ->sortBy(fn (array $regime) => MunicipalSnapshot::fingerprint($regime))
                ->values()->all();
        }

        return $attributes;
    }

    private function value(ParkingMunicipal $space, string $field): mixed
    {
        $value = $space->getAttribute($field);

        return $value instanceof \BackedEnum ? $value->value : $value;
    }
}
