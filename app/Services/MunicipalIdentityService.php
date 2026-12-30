<?php

namespace App\Services;

use App\Models\DatasetImport;
use App\Models\ParkingMunicipal;
use App\Support\MunicipalSnapshot;
use App\Support\StockholmRegulation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Reconciles original municipal claims to retained UUIDs; adjacent bays are never merged by proximity alone. */
class MunicipalIdentityService
{
    /**
     * @param  Collection<string, ParkingMunicipal>  $spaces
     * @return list<array<string, mixed>>
     */
    public function resolve(DatasetImport $import, Collection $spaces): array
    {
        if ($import->state === 'published' && $import->identity_resolution !== null) {
            return $import->identity_resolution;
        }
        $previous = DatasetImport::where('dataset_source_id', $import->dataset_source_id)
            ->where('state', 'published')->orderByDesc('retrieved_at')->first(['id', 'identity_resolution']);
        $previousResolution = $previous?->identity_resolution;
        $aliases = collect($previousResolution ?? [])->keyBy('external_id');
        $legacyIds = $previousResolution === null ? $spaces->groupBy('external_id') : collect();
        $decisions = $import->identity_decisions ?? [];
        $candidates = $this->candidates($import);
        $source = $import->datasetSource;
        $hague = $source->code === 'nl-den-haag' && $source->selection === 'algemeen-wfs-all';
        if ($hague) {
            $oldGuids = $this->guidCounts($spaces->pluck('source_record'));
            $newGuids = $this->guidCounts(collect($import->records)->pluck('source'));
        }
        $rows = [];
        $candidateCounts = [];
        foreach ($candidates as $options) {
            foreach ($options as $option) {
                $candidateCounts[$option['id']] = ($candidateCounts[$option['id']] ?? 0) + 1;
            }
        }
        $regulations = [];
        $incoming = [];
        if (StockholmRegulation::appliesTo($import->datasetSource)) {
            foreach ($spaces as $space) {
                $key = StockholmRegulation::key($space->source_record ?? [], trimStreet: true);
                if ($key !== null) {
                    $regulations[$key][] = $space->id;
                }
            }
            foreach ($import->records as $record) {
                $key = StockholmRegulation::key($record['source'], trimStreet: true);
                if ($key !== null) {
                    $incoming[$key][] = $record['source']['external_id'];
                }
            }
        }
        $additionalBays = [];
        $reserved = [];
        $fallbacks = [];
        foreach ($import->records as $record) {
            $externalId = $record['source']['external_id'];
            $options = $candidates[$externalId] ?? [];
            $knownId = $aliases->get($externalId)['facility_id'] ?? null;
            if ($previousResolution === null) {
                $legacy = $legacyIds->get($externalId);
                $knownId = $legacy?->count() === 1 ? $legacy->first()->id : null;
            }
            // Keep the original line direction, street spelling and regulation context for the first pass.
            $equivalent = array_values(array_filter($options, fn (array $option): bool => $option['same_geometry'] && $option['same_name'] && $option['same_type']));
            $exact = array_values(array_filter($equivalent, fn (array $option): bool => $option['literal_match']));
            $context = array_values(array_filter($exact, fn (array $option): bool => $option['same_source_context']));
            $known = collect($options)->firstWhere('id', $knownId);
            $matches = array_values(array_filter($options, fn (array $option): bool => $option['point_in_polygon'] || $option['similar_shape'] || ($option['rounding_only'] && $option['id'] === $knownId)));
            $match = $equivalent === [] && count($matches) === 1 ? $matches[0] : null;
            // Eindhoven replaced its point inventory with an independently numbered E6a layer.
            // A distant collision can only yield to a verified interior match on the same street.
            $reused = $known !== null && $known['distance_metres'] > 20
                && ($match['single_eindhoven_bay'] ?? false) && $match['point_in_polygon']
                && $match['street_evidence'] === 'same' && $known['previous_external_id'] === $externalId
                && $this->legacyEindhovenPoint($spaces->get($knownId)->source_record)
                && $this->streetEvidence($spaces->get($knownId)->source_record['street'] ?? null, $record['source']['street'] ?? null, true) === 'different';
            if ($knownId !== null && $knownId !== ($match['id'] ?? null) && ! $reused) {
                $match = null;
            }
            $id = null;
            $method = 'new';
            if ($known !== null && $known['literal_geometry'] && (count($context) !== 1 || $context[0]['id'] === $knownId)) {
                $id = $knownId;
                $method = 'source_id';
            } elseif (count($exact) === 1) {
                $id = $exact[0]['id'];
                $method = 'geometry';
            } elseif (count($context) === 1) {
                $id = $context[0]['id'];
                $method = 'source_context';
            } elseif (count($equivalent) === 1 && ($knownId === null || $equivalent[0]['id'] === $knownId)) {
                $id = $equivalent[0]['id'];
                $method = 'geometry';
            } elseif ($hague && $known !== null && count($options) === 1 && $candidateCounts[$knownId] === 1
                && $known['distance_metres'] <= 1 && $this->stableHaguePoint($spaces->get($knownId)->source_record, $record['source'], $oldGuids, $newGuids)) {
                $id = $knownId;
                $method = 'stable_point';
            } elseif ($match !== null && $match['rounding_only'] && $match['id'] === $knownId) {
                $id = $knownId;
                $method = 'source_precision';
            } elseif ($match !== null && $match['point_in_polygon'] && ($match['street_evidence'] === 'same'
                || ($match['street_evidence'] === 'different' && $match['single_eindhoven_bay']))) {
                $id = $match['id'];
                $method = 'point_in_polygon';
            } elseif ($knownId !== null || $options !== []) {
                $method = 'review';
            }
            $literal = $method === 'source_id' || ($id !== null && $exact !== []);
            if ($regulations !== [] && $method === 'review' && $knownId === null && $context === []) {
                $key = StockholmRegulation::key($record['source'], trimStreet: true);
                $targets = $regulations[$key] ?? [];
                if (count($targets) === 1 && count($incoming[$key] ?? []) === 1 && in_array($targets[0], array_column($equivalent, 'id'), true)) {
                    $id = $targets[0];
                    $method = 'source_context';
                }
            }
            // A previously grouped FID is evidence for a set only, even after a split or a move.
            if (($aliases->get($externalId)['method'] ?? null) === 'regulation_group') {
                $id = null;
                $method = 'review';
                $match = null;
                $literal = false;
            }
            $decision = $decisions[hash('sha256', $externalId)] ?? null;
            if ($decision !== null) {
                $id = $decision['facility_id'];
                $method = $id === null || $spaces->has($id) ? 'manual' : 'review';
            }
            if ($id !== null) {
                if ($literal || $decision !== null) {
                    $reserved[$id] = true;
                } else {
                    $fallbacks[count($rows)] = $id;
                }
            }
            $suggested = $match['id'] ?? null;
            if (count($options) === 1 && $options[0]['near_edge'] && $candidateCounts[$options[0]['id']] === 1
                && ($knownId === null || $knownId === $options[0]['id'])) {
                $suggested = $options[0]['id'];
            }
            if ($method === 'review' && $decision === null && $knownId === null && ! $aliases->has($externalId)
                && $options !== [] && $record['source']['geometry']['type'] === 'Polygon' && ($record['source']['number'] ?? null) === 1
                && (($source->code === 'nl-amsterdam' && $source->selection === 'e6a-all' && $record['source']['access_category'] === 'general')
                    || ($source->code === 'be-antwerpen' && $source->selection === 'identified-disabled-all'
                        && ($record['source']['source_attributes']['GISID'] ?? null) === $externalId
                        && ($record['source']['source_attributes']['STATUS'] ?? null) === 'actief'))) {
                $additionalBays[] = count($rows);
            }
            $rows[] = [
                'external_id' => $externalId, 'facility_id' => $id, 'method' => $method,
                'candidates' => $options, 'decision' => $decision,
                'suggested_id' => $method === 'review' && $decision === null ? $suggested : null,
            ];
        }
        // A weaker claim cannot displace an exact or manual link, regardless of delivery order.
        foreach ($fallbacks as $index => $id) {
            if (isset($reserved[$id])) {
                $rows[$index]['facility_id'] = null;
                $rows[$index]['method'] = 'review';
            }
        }
        $assigned = array_count_values(array_filter(array_column($rows, 'facility_id')));
        $suggestions = array_count_values(array_filter(array_column($rows, 'suggested_id')));
        foreach ($rows as &$row) {
            $suggested = $row['suggested_id'];
            if ($suggested !== null && (isset($assigned[$suggested]) || $suggestions[$suggested] > 1)) {
                $row['suggested_id'] = null;
            }
            if ($row['facility_id'] !== null && $assigned[$row['facility_id']] > 1) {
                $row['method'] = 'review';
            }
        }

        unset($row);
        if ($additionalBays !== []) {
            $this->recognizeAdditionalBays($import, $rows, $additionalBays);
        }

        return $rows;
    }

    /**
     * An extra bay must coexist with every nearby identity. Only compare after
     * resolving collisions, so input order and manual decisions cannot supply that proof.
     *
     * @param  list<array<string,mixed>>  $rows
     * @param  list<int>  $indices
     */
    private function recognizeAdditionalBays(DatasetImport $import, array &$rows, array $indices): void
    {
        $retained = [];
        foreach ($rows as $row) {
            if (in_array($row['method'], ['source_id', 'source_precision'], true)) {
                $retained[$row['facility_id']] = $row['external_id'];
            }
        }
        $possible = [];
        foreach ($indices as $index) {
            foreach ($rows[$index]['candidates'] as $candidate) {
                if (($retained[$candidate['id']] ?? null) !== $candidate['previous_external_id']
                    || $candidate['previous_external_id'] === $rows[$index]['external_id'] || ! $candidate['same_type']) {
                    continue 2;
                }
            }
            $possible[$index] = true;
        }
        if ($possible === []) {
            return;
        }

        $shapes = [];
        foreach ($import->records as $index => $record) {
            $shapes[] = ['idx' => $index, 'candidate' => isset($possible[$index]), 'geometry' => $record['source']['geometry']];
        }
        // Adjacent polygons may share an edge. Reject any interior overlap, including duplicate incoming claims.
        $separate = DB::select(<<<'SQL'
            WITH bays AS MATERIALIZED (
                SELECT idx, candidate, ST_GeomFromGeoJSON(geometry) AS shape
                FROM jsonb_to_recordset(?::jsonb) AS b(idx int, candidate boolean, geometry jsonb)
            )
            SELECT a.idx FROM bays a
            WHERE a.candidate AND ST_IsValid(a.shape) AND NOT ST_IsEmpty(a.shape)
              AND NOT EXISTS (
                SELECT 1 FROM bays b WHERE b.idx <> a.idx AND b.shape && a.shape
                  AND CASE WHEN ST_IsValid(b.shape) AND ST_IsValid(a.shape)
                    THEN NOT ST_Relate(a.shape, b.shape, 'F********') ELSE true END
              )
            SQL, [json_encode($shapes, JSON_THROW_ON_ERROR)]);
        foreach ($separate as $bay) {
            $rows[$bay->idx]['method'] = 'new';
            $rows[$bay->idx]['suggested_id'] = null;
        }
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function candidates(DatasetImport $import): array
    {
        $records = array_map(fn (array $record): array => [
            'external_id' => $record['source']['external_id'], 'source' => $record['source'],
        ], $import->records);
        $rows = DB::select(<<<'SQL'
            WITH claims AS MATERIALIZED (
                SELECT external_id, source, ST_GeomFromGeoJSON(source->'geometry') AS shape
                FROM jsonb_to_recordset(?::jsonb) AS r(external_id text, source jsonb)
            ), incoming AS MATERIALIZED (
                SELECT *, ST_Centroid(ST_MakeValid(shape))::geography AS position FROM claims
            ), retained AS MATERIALIZED (
                SELECT id, external_id, source_record, source_record->>'external_id' AS source_external_id,
                    ST_GeomFromGeoJSON(source_record->'geometry') AS shape
                FROM parking_municipal_spaces WHERE dataset_source_id = ?
            ), existing AS MATERIALIZED (
                SELECT *, ST_Centroid(ST_MakeValid(shape))::geography AS position FROM retained
            ), coverage AS (
                -- Count all covered points before comparing streets or access. Boundaries veto ambiguous matches.
                SELECT incoming.external_id, existing.id,
                    count(*) OVER (PARTITION BY incoming.external_id) AS points,
                    count(*) OVER (PARTITION BY existing.id) AS polygons
                FROM incoming
                CROSS JOIN LATERAL generate_series(floor(ST_YMin(incoming.shape) * 1000)::int,
                    floor(ST_YMax(incoming.shape) * 1000)::int) AS bands(latitude)
                JOIN existing ON floor(ST_Y(existing.position::geometry) * 1000)::int = bands.latitude
                WHERE GeometryType(incoming.shape) = 'POLYGON' AND existing.source_record->'geometry'->>'type' = 'Point'
                    AND ST_Covers(ST_MakeValid(incoming.shape), existing.shape)
            ), pairs AS (
                SELECT incoming.external_id, existing.id FROM incoming JOIN existing ON existing.external_id = incoming.external_id
                UNION
                SELECT incoming.external_id, existing.id FROM incoming JOIN existing ON existing.source_external_id = incoming.external_id
                UNION
                SELECT incoming.external_id, existing.id FROM incoming
                CROSS JOIN generate_series(-1, 1) AS bands(offset_value)
                -- A 0.001-degree latitude band exceeds 110 metres; neighbouring bands cover every 20-metre match.
                JOIN existing ON floor(ST_Y(existing.position::geometry) * 1000) = floor(ST_Y(incoming.position::geometry) * 1000) + bands.offset_value
                    AND ST_DWithin(incoming.position, existing.position, 20)
            )
            SELECT incoming.external_id, existing.id, existing.source_record,
                incoming.source, ST_Distance(incoming.position, existing.position) AS distance_metres,
                CASE WHEN GeometryType(incoming.shape) = 'POLYGON' AND GeometryType(existing.shape) = 'POINT'
                    AND ST_IsValid(incoming.shape) THEN
                    CASE WHEN ST_Contains(incoming.shape, existing.shape) THEN 'inside'
                        WHEN ST_Covers(incoming.shape, existing.shape) THEN 'boundary' ELSE 'outside' END
                END AS point_relation,
                CASE WHEN GeometryType(incoming.shape) = 'POLYGON' AND GeometryType(existing.shape) = 'POINT'
                    AND ST_IsValid(incoming.shape) THEN ST_Distance(ST_Boundary(incoming.shape)::geography, existing.position)
                END AS edge_distance,
                CASE WHEN coverage.points = 1 AND coverage.polygons = 1
                    THEN ST_IsValid(incoming.shape) AND ST_Contains(incoming.shape, existing.shape)
                    ELSE false END AS point_in_polygon,
                CASE WHEN incoming.shape && existing.shape AND GeometryType(incoming.shape) = GeometryType(existing.shape)
                    AND GeometryType(incoming.shape) <> 'POINT' AND ST_IsValid(incoming.shape) AND ST_IsValid(existing.shape)
                    THEN ST_Equals(incoming.shape, existing.shape) ELSE false END AS equivalent_shape
            FROM pairs JOIN incoming ON incoming.external_id = pairs.external_id JOIN existing ON existing.id = pairs.id
            LEFT JOIN coverage ON coverage.external_id = pairs.external_id AND coverage.id = pairs.id
            ORDER BY incoming.external_id, distance_metres, existing.id
            SQL, [json_encode($records, JSON_THROW_ON_ERROR), $import->dataset_source_id]);
        $result = [];
        $eindhoven = $import->datasetSource->code === 'nl-eindhoven' && $import->datasetSource->selection === 'gehandicapten-all';
        foreach ($rows as $row) {
            $source = json_decode($row->source, true, flags: JSON_THROW_ON_ERROR);
            $old = json_decode($row->source_record, true, flags: JSON_THROW_ON_ERROR);
            $context = $this->sourceContext($source);
            $sameStreet = $this->street($old['street'] ?? null) === $this->street($source['street'] ?? null);
            $sameAccess = $old['access_category'] === $source['access_category'];
            $literalGeometry = MunicipalSnapshot::fingerprint($old['geometry']) === MunicipalSnapshot::fingerprint($source['geometry']);
            $sameGeometry = $row->equivalent_shape || $literalGeometry;
            $named = trim($source['street'] ?? '') !== '';
            $unnamedBay = ($source['street'] ?? null) === null && ($old['street'] ?? null) === null
                && $source['geometry']['type'] === 'Polygon' && $source['external_id'] === $old['external_id']
                && $source['number'] !== null && $source['number'] === ($old['number'] ?? null)
                && $source['orientation'] !== null && $source['orientation'] === ($old['orientation'] ?? null);
            $shift = ! $sameGeometry && $sameAccess && $sameStreet && ($named || $unnamedBay)
                && $source['geometry']['type'] !== 'Point' && $source['geometry']['type'] === $old['geometry']['type']
                ? $this->vertexShift($old['geometry']['coordinates'], $source['geometry']['coordinates']) : INF;
            $result[$row->external_id][] = [
                'id' => $row->id, 'name' => $old['street'] ?? $old['external_id'],
                'distance_metres' => (float) $row->distance_metres,
                'near_edge' => $row->point_relation === 'outside' && $row->edge_distance > 0 && $row->edge_distance <= 1
                    && $row->distance_metres <= 20 && $named && $sameStreet && $source['access_category'] === 'general'
                    && in_array($old['access_category'], ['unknown', 'general'], true),
                'point_relation' => $row->point_relation,
                'edge_distance' => $row->edge_distance === null ? null : (float) $row->edge_distance,
                'previous_external_id' => $old['external_id'],
                ...($row->point_in_polygon ? ['street_evidence' => $this->streetEvidence($old['street'] ?? null, $source['street'] ?? null, $eindhoven)] : []),
                'point_in_polygon' => $row->point_in_polygon && $row->distance_metres <= 20
                    && $source['access_category'] === 'general' && in_array($old['access_category'], ['unknown', 'general'], true),
                'single_eindhoven_bay' => $eindhoven && $row->point_in_polygon && $row->edge_distance >= 0.5
                    && $row->distance_metres <= 2 && $this->singleEindhovenBay($old, $source),
                'literal_geometry' => $literalGeometry,
                'literal_match' => $literalGeometry && ($source['street'] ?? null) === ($old['street'] ?? null),
                'similar_shape' => $named && $shift <= 0.00001,
                'rounding_only' => $shift <= 0.000001,
                'same_geometry' => $sameGeometry,
                'same_name' => $sameStreet,
                'same_type' => $sameAccess,
                'same_source_context' => $context !== [] && MunicipalSnapshot::fingerprint($this->sourceContext($old)) === MunicipalSnapshot::fingerprint($context),
            ];
        }

        return $result;
    }

    /**
     * The old point inventory and the new E6a polygons may name opposite streets at a corner.
     * Only accept a single legacy place, never a capacity cluster or an unverified feed.
     *
     * @param  array<string,mixed>  $old
     * @param  array<string,mixed>  $new
     */
    private function singleEindhovenBay(array $old, array $new): bool
    {
        $bay = $new['source_attributes'] ?? [];

        return $this->legacyEindhovenPoint($old)
            && is_int($bay['objectid'] ?? null) && (string) $bay['objectid'] === $new['external_id']
            && ($bay['type'] ?? null) === 'e6a' && ($bay['type_parkeerplaats'] ?? null) === 'Algemene gehandicaptenparkeerplaats'
            && ($new['number'] ?? 1) === 1;
    }

    /** @param  array<string,mixed>  $old */
    private function legacyEindhovenPoint(array $old): bool
    {
        $point = $old['source_attributes'] ?? [];

        return $old['geometry']['type'] === 'Point' && $old['access_category'] === 'unknown' && ($old['number'] ?? null) === 1
            && ($point['aantal'] ?? null) === 1 && ($point['type_en_merk'] ?? null) === 'Parkeerplaats Gehandicapten'
            && is_int($point['objectid'] ?? null) && (string) $point['objectid'] === $old['external_id'];
    }

    /** @return array<string,int> */
    private function guidCounts(Collection $records): array
    {
        return $records->pluck('source_attributes.GUID')->filter(fn ($guid): bool => is_string($guid))->map(fn (string $guid): string => strtolower(trim($guid, '{} ')))->countBy()->all();
    }

    /**
     * @param  array<string,mixed>  $old
     * @param  array<string,mixed>  $new
     * @param  array<string,int>  $oldGuids
     * @param  array<string,int>  $newGuids
     */
    private function stableHaguePoint(array $old, array $new, array $oldGuids, array $newGuids): bool
    {
        $attributes = $new['source_attributes'];
        $guid = $attributes['GUID'] ?? null;
        if (! is_string($guid) || ! preg_match('/^\{[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\}$/iD', $guid)
            || ! is_int($attributes['ID'] ?? null) || $attributes['ID'] <= 0 || (string) $attributes['ID'] !== $new['external_id']
            || ($attributes['PARKEERVAK_ID'] ?? null) !== $new['external_id']
            || $new['geometry']['type'] !== 'Point' || $old['geometry']['type'] !== 'Point'
            || $new['access_category'] !== 'general' || $new['orientation'] === null
            || ($new['number'] ?? 0) < 1 || $new['number'] !== ($attributes['CAPACITEIT'] ?? null)) {
            return false;
        }
        $key = strtolower(trim($guid, '{}'));
        if ($key === '00000000-0000-0000-0000-000000000000' || ($oldGuids[$key] ?? 0) !== 1 || ($newGuids[$key] ?? 0) !== 1) {
            return false;
        }
        unset($old['geometry'], $new['geometry'], $old['source_attributes']['BEGINDATUM'], $new['source_attributes']['BEGINDATUM']);

        return MunicipalSnapshot::fingerprint($old) === MunicipalSnapshot::fingerprint($new);
    }

    private function streetEvidence(?string $old, ?string $new, bool $eindhoven): string
    {
        $old = $this->street($old);
        $new = $this->street($new);
        if (blank($old) || blank($new) || ($eindhoven && in_array('niet ingevuld', [$old, $new], true))) {
            return 'missing';
        }
        if ($eindhoven) {
            // Only ignore a full stop after a standalone initial. Never expand abbreviations or match by similarity.
            [$old, $new] = preg_replace('/(?<!\S)(\p{L})\.(?= )/u', '$1', [$old, $new]);
        }

        return $old === $new ? 'same' : 'different';
    }

    private function street(?string $street): ?string
    {
        return $street === null ? null : Str::lower(Str::squish($street));
    }

    /** Maximum absolute shift per WGS84 axis. Never compare across rings or different vertex counts. */
    private function vertexShift(array $old, array $new): float
    {
        if (count($old) !== count($new)) {
            return INF;
        }
        $shift = 0.0;
        foreach ($new as $index => $value) {
            $shift = max($shift, is_array($value)
                ? $this->vertexShift($old[$index], $value)
                : abs($value - $old[$index]));
            if ($shift > 0.00001) {
                return INF;
            }
        }

        return $shift;
    }

    /**
     * Compare original claims without GeoJSON feature IDs that merely repeat the rotating source ID.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function sourceContext(array $record): array
    {
        $attributes = $record['source_attributes'] ?? [];
        if (($attributes['type'] ?? null) === 'Feature' && ($attributes['id'] ?? null) === $record['external_id']) {
            unset($attributes['id']);
            $featureId = $attributes['properties']['FID'] ?? null;
            if (is_int($featureId) && str_ends_with($record['external_id'], '.'.$featureId)) {
                unset($attributes['properties']['FID']);
            }
        }

        return $attributes;
    }
}
