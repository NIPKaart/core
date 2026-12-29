<?php

namespace App\Support;

use App\Models\DatasetSource;

final class StockholmRegulation
{
    public static function appliesTo(DatasetSource $source): bool
    {
        return $source->code === 'se-stockholm' && $source->selection === 'prorelsehindrad-all';
    }

    /** @param array<string, mixed> $record */
    public static function key(array $record): ?string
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

        // FIDs rotate. The tariff is a mutable claim, and the old missing-address marker disappeared.
        unset($record['external_id'], $feature['id'], $properties['FID'], $properties['PARKING_RATE']);
        if (($properties['ADDRESS'] ?? null) === '<Adress saknas>') {
            unset($properties['ADDRESS']);
        }
        $feature['properties'] = $properties;
        $record['source_attributes'] = $feature;

        return MunicipalSnapshot::fingerprint($record);
    }
}
