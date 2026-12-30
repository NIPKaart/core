<?php

namespace App\Services;

use App\Models\DatasetImport;
use App\Models\ParkingMunicipal;
use App\Support\MunicipalSnapshot;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class MunicipalSnapshotPlan
{
    private const array CONFIRMABLE = ['many_missing', 'rapid_growth', 'persistent_missing'];

    /** @param list<string> $ids
     * @return list<string>
     */
    public static function protectedIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $protected = [];
        foreach (['favorites' => 'favoritable_id', 'parking_space_confirmations' => 'parking_municipal_id', 'parking_place_reports' => 'parking_municipal_id',
            'parking_place_removals' => 'place_id', 'location_proposal_decisions' => 'existing_parking_municipal_id', 'community_point_events' => 'subject_id'] as $table => $field) {
            $protected = [...$protected, ...DB::table($table)->whereIn($field, $ids)->distinct()->pluck($field)];
        }

        return $protected;
    }

    /**
     * Only the administrator's alternative publication path uses this plan.
     *
     * @param  array<string,mixed>  $review
     * @param  Collection<string,ParkingMunicipal>  $spaces
     * @return array{new:list<string>,hide:array<string,string>,protected:list<string>,reasons:list<string>,can_confirm_exception:bool,token:string}
     */
    public static function preview(DatasetImport $import, array $review, Collection $spaces, DatasetPublicationPolicy $policy): array
    {
        $missing = collect($review['rows'])->where('status', 'missing')->pluck('current.id')->all();
        $uncertain = collect($review['identities'])->where('method', 'review');
        $ids = array_values(array_unique([...$missing, ...$uncertain->pluck('candidates')->flatten(1)->pluck('id')]));
        $protected = array_fill_keys(self::protectedIds($ids), true);
        $hide = [];
        $exceptions = [];
        foreach ($ids as $id) {
            $space = $spaces->get($id);
            if (! $space || ! $space->visibility || self::corrected($space)) {
                $protected[$id] = true;
            }
        }
        foreach ($missing as $id) {
            $space = $spaces->get($id);
            if (! $space->visibility) {
                continue;
            }
            $externalId = $space->source_record['external_id'] ?? $space->external_id;
            if (isset($protected[$id])) {
                $exceptions[] = $externalId;
            } else {
                $hide[$id] = $externalId;
            }
        }

        $new = [];
        foreach ($uncertain as $identity) {
            if ($identity['decision'] !== null || $identity['facility_id'] !== null
                || array_intersect_key($protected, array_flip(array_column($identity['candidates'], 'id')))) {
                continue;
            }
            $new[] = $identity['external_id'];
        }

        // Recalculate the limits on the proposed outcome, including growth from newly created identities.
        $review['counts']['new'] += count($new);
        $review['counts']['conflict'] -= count($new);
        if (count($new) === $uncertain->count() && $review['identity_groups'] === [] && $exceptions === []) {
            $review['blockers'] = array_diff($review['blockers'], [MunicipalImportService::IDENTITY_BLOCKER]);
        } else {
            $review['blockers'][] = 'manual_review';
        }
        $checks = $policy->assess($import, $import->datasetSource, $review);
        $reasons = array_values(array_diff($checks['reasons'], ['geometry_review']));
        $plan = ['new' => $new, 'hide' => $hide, 'protected' => $exceptions, 'reasons' => $reasons];

        $plan['can_confirm_exception'] = $reasons !== [] && array_diff($reasons, self::CONFIRMABLE) === [];

        return [...$plan, 'token' => MunicipalSnapshot::fingerprint([$review['token'], $plan])];
    }

    private static function corrected(ParkingMunicipal $space): bool
    {
        $previous = $space->last_imported_values;
        foreach (['street', 'number', 'orientation', 'latitude', 'longitude'] as $field) {
            $value = $space->getAttribute($field);
            if (! is_array($previous) || ! array_key_exists($field, $previous)
                || MunicipalSnapshot::fingerprint($value instanceof \BackedEnum ? $value->value : $value) !== MunicipalSnapshot::fingerprint($previous[$field])) {
                return true;
            }
        }

        return false;
    }
}
