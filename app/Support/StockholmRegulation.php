<?php

namespace App\Support;

use App\Models\DatasetSource;
use App\Models\ParkingMunicipal;
use Illuminate\Support\Collection;

final class StockholmRegulation
{
    public static function appliesTo(DatasetSource $source): bool
    {
        return $source->code === 'se-stockholm' && $source->selection === 'prorelsehindrad-all';
    }

    /** @param array<string, mixed> $record */
    public static function key(array $record, bool $trimStreet = false): ?string
    {
        $feature = $record['source_attributes'] ?? [];
        $properties = $feature['properties'] ?? [];
        if (($feature['type'] ?? null) !== 'Feature' || ! is_int($properties['FID'] ?? null)
            || ($feature['id'] ?? null) !== 'LTFR_P_RORELSEHINDRADE.'.$properties['FID']
            || $feature['id'] !== $record['external_id']
            || ! in_array($record['geometry']['type'], ['LineString', 'MultiLineString'], true)
            || blank($record['street'] ?? null) || ($properties['STREET_NAME'] ?? null) !== $record['street']
            || blank($properties['CITATION'] ?? null) || blank($properties['RDT_URL'] ?? null)
            || blank($properties['VALID_FROM'] ?? null) || ! is_int($properties['EXTENT_NO'] ?? null)) {
            return null;
        }

        if ($trimStreet) {
            $record['street'] = $properties['STREET_NAME'] = trim($record['street'], ' ');
        }

        // FIDs rotate. The tariff is a mutable claim, and the old missing-address marker disappeared.
        unset($record['external_id'], $feature['id'], $properties['FID'], $properties['PARKING_RATE']);
        if (($properties['ADDRESS'] ?? null) === '<Adress saknas>') {
            unset($properties['ADDRESS']);
        }
        $feature['properties'] = $properties;
        $record['source_attributes'] = $feature;

        return MunicipalSnapshot::fingerprint($record);
    }

    /**
     * Present equal-sized sets only. A shared key never decides which UUID belongs to a particular rule.
     *
     * @param  list<array<string,mixed>>  $records
     * @param  list<array<string,mixed>>  $identities
     * @param  Collection<string,ParkingMunicipal>  $spaces
     * @return list<array<string,mixed>>
     */
    public static function groups(array $records, array $identities, Collection $spaces): array
    {
        $retained = [];
        $claimed = array_fill_keys(array_filter(array_column($identities, 'facility_id')), true);
        foreach ($spaces as $space) {
            $key = self::key($space->source_record ?? []);
            if ($key !== null) {
                $retained[$key][] = $space;
            }
        }
        $incoming = [];
        foreach ($records as $index => $record) {
            $key = self::key($record['source']);
            if ($key !== null && count($retained[$key] ?? []) > 1) {
                $incoming[$key][] = $index;
            }
        }
        $groups = [];
        foreach ($incoming as $key => $indices) {
            $old = $retained[$key];
            if (count($indices) !== count($old) || count($indices) > 100) {
                continue;
            }
            foreach ($indices as $index) {
                $match = $identities[$index];
                if ($match['method'] !== 'review' || $match['decision'] !== null || $match['facility_id'] !== null
                    || array_diff(collect($old)->pluck('id')->all(), array_column($match['candidates'], 'id'))) {
                    continue 2;
                }
            }
            foreach ($old as $space) {
                if (isset($claimed[$space->id])) {
                    continue 2;
                }
            }
            $source = $records[$indices[0]]['source'];
            $properties = $source['source_attributes']['properties'];
            $groups[] = [
                'key' => $key, 'street' => $source['street'], 'citation' => $properties['CITATION'], 'extent' => $properties['EXTENT_NO'],
                'incoming' => array_map(fn (int $index): array => self::summary($records[$index]['source']), $indices),
                'retained' => array_map(fn (ParkingMunicipal $space): array => ['id' => $space->id, ...self::summary($space->source_record)], $old),
            ];
        }

        return $groups;
    }

    /** @param array<string,mixed> $record
     * @return array{external_id:string,rate:?string}
     */
    private static function summary(array $record): array
    {
        $rate = $record['source_attributes']['properties']['PARKING_RATE'] ?? null;

        return ['external_id' => $record['external_id'], 'rate' => is_scalar($rate) ? (string) $rate : null];
    }
}
