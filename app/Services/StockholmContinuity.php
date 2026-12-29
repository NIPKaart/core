<?php

namespace App\Services;

use App\Models\DatasetImport;
use App\Models\ParkingMunicipal;
use App\Support\MunicipalSnapshot;
use App\Support\StockholmRegulation;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class StockholmContinuity
{
    /**
     * A pair is a set. No member of the new delivery is assigned to an individual UUID.
     *
     * @param  list<array<string,mixed>>  $identities
     * @param  Collection<string,ParkingMunicipal>  $spaces
     * @return list<array<string,mixed>>
     */
    public function review(DatasetImport $import, array &$identities, Collection $spaces): array
    {
        $records = $import->records;
        $groups = StockholmRegulation::groups($records, $identities, $spaces);
        if (! $groups) {
            return [];
        }
        $previous = DatasetImport::where('dataset_source_id', $import->dataset_source_id)->where('state', 'published')->latest('retrieved_at')->first(['id', 'identity_resolution']);
        $aliases = collect($previous?->identity_resolution)->keyBy('external_id');
        $priorGroups = $aliases->where('method', 'regulation_group')->keyBy('decision.group_key');
        $targets = collect($groups)->pluck('retained')->flatten(1)->pluck('id')->all();
        $protected = $this->protectedIds($targets);
        $indices = array_flip(array_column($identities, 'external_id'));
        $open = [];
        $decisions = $import->identity_decisions ?? [];
        foreach ($groups as $group) {
            $key = $group['key'];
            $ids = array_column($group['retained'], 'id');
            sort($ids);
            $incoming = array_column($group['incoming'], 'external_id');
            sort($incoming);
            $prior = $priorGroups->get($key)['decision'] ?? null;
            $old = $prior['incoming_ids'] ?? array_column($group['retained'], 'external_id');
            sort($old);
            $group['continuity'] = null;
            if (count($ids) === 2 && $previous && ! array_intersect($ids, $protected)
                && (! $prior || $prior['facility_ids'] === $ids)
                && ! $aliases->only($incoming)->contains(fn (array $row): bool => $row['facility_id'] !== null || ($row['decision']['group_key'] ?? null) !== $key)
                && $this->equivalent($spaces->get($ids[0]), $spaces->get($ids[1]), $records[$indices[$incoming[0]]], $records[$indices[$incoming[1]]], $previous->id)) {
                $previousSource = $prior['incoming_source'] ?? $this->sharedSource($spaces->get($ids[0])->source_record);
                $group['continuity'] = [
                    'previous_source' => $previousSource, 'incoming_source' => $this->sharedSource($records[$indices[$incoming[0]]]['source']),
                    'group_key' => $key, 'facility_ids' => $ids, 'incoming_ids' => $incoming, 'previous_ids' => $old,
                    'import_id' => $import->id, 'previous_import_id' => $previous->id,
                ];
            }
            $decision = $decisions['pair:'.$key] ?? null;
            if (! $decision || ! $group['continuity'] || MunicipalSnapshot::fingerprint($group['continuity']) !== MunicipalSnapshot::fingerprint(Arr::only($decision, array_keys($group['continuity'])))) {
                $open[] = $group;

                continue;
            }
            foreach ($incoming as $externalId) {
                $index = $indices[$externalId];
                $identities[$index]['method'] = 'regulation_group';
                $identities[$index]['decision'] = $decision;
                $identities[$index]['suggested_id'] = null;
            }
        }

        return $open;
    }

    /**
     * @param  array<string,mixed>  $first
     * @param  array<string,mixed>  $second
     */
    private function equivalent(ParkingMunicipal $a, ParkingMunicipal $b, array $first, array $second, int $previous): bool
    {
        if (MunicipalSnapshot::fingerprint($this->sharedSource($a->source_record)) !== MunicipalSnapshot::fingerprint($this->sharedSource($b->source_record))
            || MunicipalSnapshot::fingerprint($this->sharedSource($first['source'])) !== MunicipalSnapshot::fingerprint($this->sharedSource($second['source']))) {
            return false;
        }
        $values = MunicipalSnapshot::fingerprint($first['values']);
        $derivation = MunicipalSnapshot::fingerprint($first['geometry_derivation'] ?? null);
        if ($values !== MunicipalSnapshot::fingerprint($second['values']) || $derivation !== MunicipalSnapshot::fingerprint($second['geometry_derivation'] ?? null)) {
            return false;
        }
        foreach ([$a, $b] as $space) {
            if (! $space->visibility || $space->published_import_id !== $previous
                || $values !== MunicipalSnapshot::fingerprint($space->last_imported_values)
                || $derivation !== MunicipalSnapshot::fingerprint($space->geometry_derivation)) {
                return false;
            }
            foreach ($first['values'] as $field => $value) {
                $current = $space->getAttribute($field);
                if (MunicipalSnapshot::fingerprint($current instanceof \BackedEnum ? $current->value : $current) !== MunicipalSnapshot::fingerprint($value)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  array<string,mixed>  $record
     * @return array<string,mixed>
     */
    private function sharedSource(array $record): array
    {
        unset($record['external_id'], $record['source_attributes']['id'], $record['source_attributes']['properties']['FID']);

        return $record;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function protectedIds(array $ids): array
    {
        $protected = [];
        foreach (['favorites' => 'favoritable_id', 'parking_space_confirmations' => 'parking_municipal_id', 'parking_place_reports' => 'parking_municipal_id',
            'parking_place_removals' => 'place_id', 'location_proposal_decisions' => 'existing_parking_municipal_id', 'community_point_events' => 'subject_id'] as $table => $field) {
            $protected = [...$protected, ...DB::table($table)->whereIn($field, $ids)->distinct()->pluck($field)];
        }

        return $protected;
    }
}
