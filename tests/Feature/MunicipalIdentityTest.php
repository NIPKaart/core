<?php

use App\Enums\UserRole;
use App\Models\DatasetImport;
use App\Models\DatasetSource;
use App\Models\Favorite;
use App\Models\ParkingMunicipal;
use App\Models\User;
use App\Services\DatasetPublicationPolicy;
use App\Services\MunicipalIdentityService;
use App\Services\MunicipalImportService;
use Database\Factories\DatasetSourceFactory;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

function identityMunicipalDelivery(array $records): array
{
    return [
        'format' => 'nipkaart-municipal-2', 'dataset' => 'nl-amsterdam', 'source' => DatasetSourceFactory::municipalDescription(),
        'delivery_id' => (string) Str::uuid(), 'retrieved_at' => now()->subMinute()->utc()->format('Y-m-d\TH:i:s.u\Z'),
        'selection' => 'e6a-all', 'complete' => true, 'source_count' => count($records), 'records' => $records,
    ];
}

function identityMunicipalRecord(string $id, float $longitude = 4.9): array
{
    return [
        'external_id' => $id, 'geometry' => ['type' => 'Point', 'coordinates' => [$longitude, 52.3]],
        'number' => null, 'street' => 'Teststraat', 'access_category' => 'general', 'orientation' => null,
        'source_attributes' => ['TYPE' => 'gehandicapten algemeen'], 'source_updated_at' => null,
    ];
}

function identityMunicipalReviewer(): User
{
    $user = User::factory()->create();
    $user->assignRole(UserRole::ADMIN);

    return $user;
}

it('bounds legacy identity lookup work while preserving each retained location', function () {
    $source = DatasetSource::factory()->create();
    $user = identityMunicipalReviewer();
    $records = array_map(fn (int $index): array => identityMunicipalRecord('legacy-'.$index, 4.9 + $index * 0.001), range(0, 3));
    $spaces = collect($records)->map(function (array $record) use ($source): ParkingMunicipal {
        $space = ParkingMunicipal::factory()->recycle($source->municipality)->create([
            'dataset_source_id' => $source->id, 'external_id' => $record['external_id'], 'source_record' => $record,
        ]);
        $tracked = new class extends ParkingMunicipal
        {
            public int $sourceIdReads = 0;

            public function getAttribute(mixed $key): mixed
            {
                if ($key === 'external_id') {
                    $this->sourceIdReads++;
                }

                return parent::getAttribute($key);
            }
        };

        return $tracked->setRawAttributes($space->getAttributes(), true);
    })->keyBy('id');
    $import = app(MunicipalImportService::class)->intake(json_encode(identityMunicipalDelivery($records), JSON_THROW_ON_ERROR), $user);

    $identities = app(MunicipalIdentityService::class)->resolve($import, $spaces);

    expect(array_column($identities, 'facility_id'))->toBe($spaces->keys()->all());
    expect(array_column($identities, 'method'))->toBe(array_fill(0, 4, 'source_id'));
    expect($spaces->sum('sourceIdReads'))->toBeLessThanOrEqual($spaces->count() * 2);
});

it('retains nearby candidates across latitude bands and distant source IDs without duplicate candidates', function () {
    $source = DatasetSource::factory()->create();
    $user = identityMunicipalReviewer();
    $createSpace = function (string $externalId, string $claimId, float $longitude, float $latitude) use ($source): ParkingMunicipal {
        $record = identityMunicipalRecord($claimId, $longitude);
        $record['geometry']['coordinates'][1] = $latitude;

        return ParkingMunicipal::factory()->recycle($source->municipality)->create([
            'dataset_source_id' => $source->id, 'external_id' => $externalId, 'source_record' => $record,
            'longitude' => $longitude, 'latitude' => $latitude,
        ]);
    };
    $near = $createSpace('same', 'same', 4.9, 52.30099);
    $distant = $createSpace('same', 'same', 4.92, 52.31);
    $alias = $createSpace('old-id', 'same', 4.94, 52.4);
    $createSpace('outside-radius', 'outside-radius', 4.9, 52.3025);
    $incoming = identityMunicipalRecord('same');
    $incoming['geometry']['coordinates'][1] = 52.30101;
    $service = app(MunicipalImportService::class);
    $import = $service->intake(json_encode(identityMunicipalDelivery([$incoming]), JSON_THROW_ON_ERROR), $user);

    $identity = $service->review($import)['identities'][0];

    expect($identity['method'])->toBe('review');
    expect(array_column($identity['candidates'], 'id'))->toBe([$near->id, $distant->id, $alias->id]);
    expect($identity['candidates'][0]['distance_metres'])->toBeLessThan(3);
});

it('retains municipal UUIDs favorites visibility and immutable resolutions across changing source IDs', function () {
    $this->freezeTime();
    DatasetSource::factory()->create();
    $user = identityMunicipalReviewer();
    $service = app(MunicipalImportService::class);
    $first = $service->intake(json_encode(identityMunicipalDelivery([identityMunicipalRecord('old')]), JSON_THROW_ON_ERROR), $user);
    $service->decide($first, $user, 'publish', null, $service->review($first)['token']);
    $space = ParkingMunicipal::sole();
    $space->update(['visibility' => false]);
    $favorite = Favorite::factory()->for($user)->create(['favoritable_type' => (new ParkingMunicipal)->getMorphClass(), 'favoritable_id' => $space->id]);
    $this->travel(5)->minutes();
    $second = $service->intake(json_encode(identityMunicipalDelivery([identityMunicipalRecord('new')]), JSON_THROW_ON_ERROR), $user);
    $review = $service->review($second);

    expect($review['counts'])->toMatchArray(['new' => 0, 'missing' => 0, 'changed' => 1, 'conflict' => 0]);
    expect($review['identities'][0])->toMatchArray(['method' => 'geometry', 'facility_id' => $space->id]);
    $service->decide($second, $user, 'publish', null, $review['token']);

    $this->assertDatabaseCount('parking_municipal_spaces', 1);
    expect($space->fresh())->id->toBe($space->id)->visibility->toBeFalse();
    expect($space->fresh()->source_record['external_id'])->toBe('new');
    expect($favorite->fresh()->favoritable_id)->toBe($space->id);
    expect($first->fresh()->identity_resolution[0]['external_id'])->toBe('old');
    expect($second->fresh()->identity_resolution[0]['facility_id'])->toBe($space->id);
});

it('requires an attributable decision for ambiguous adjacent municipal records and refuses stale decisions', function () {
    $this->freezeTime();
    DatasetSource::factory()->create();
    $user = identityMunicipalReviewer();
    $service = app(MunicipalImportService::class);
    $first = $service->intake(json_encode(identityMunicipalDelivery([identityMunicipalRecord('a'), identityMunicipalRecord('b')]), JSON_THROW_ON_ERROR), $user);
    $service->decide($first, $user, 'publish', null, $service->review($first)['token']);
    $this->travel(5)->minutes();
    $second = $service->intake(json_encode(identityMunicipalDelivery([identityMunicipalRecord('c')]), JSON_THROW_ON_ERROR), $user);
    $review = $service->review($second);

    expect($review['identities'][0]['method'])->toBe('review');
    expect(fn () => $service->decide($second, $user, 'publish', null, $review['token']))->toThrow(ValidationException::class);
    $space = ParkingMunicipal::where('external_id', 'a')->sole();
    $this->actingAs($user)->patch(route('app.imports.update', $second), [
        'decision' => 'resolve_identity', 'external_id' => 'c', 'facility_id' => $space->id,
        'reason' => 'Brongeometrie en bebording expliciet beoordeeld.', 'review_token' => $review['token'],
    ])->assertSessionHasNoErrors()->assertRedirect();
    expect($second->fresh()->identity_decisions[hash('sha256', 'c')]['actor_id'])->toBe($user->id);
    expect(fn () => $service->resolveIdentity($second->fresh(), $user, 'c', null, 'New decision', $review['token']))->toThrow(ValidationException::class);
    $review = $service->review($second->fresh());
    $service->decide($second->fresh(), $user, 'publish', null, $review['token']);
    expect($space->fresh()->source_record['external_id'])->toBe('c');
    $this->assertDatabaseCount('parking_municipal_spaces', 2);
});

it('does not assign two incoming municipal claims to one retained UUID', function () {
    $this->freezeTime();
    DatasetSource::factory()->create();
    $user = identityMunicipalReviewer();
    $service = app(MunicipalImportService::class);
    $first = $service->intake(json_encode(identityMunicipalDelivery([identityMunicipalRecord('old')]), JSON_THROW_ON_ERROR), $user);
    $service->decide($first, $user, 'publish', null, $service->review($first)['token']);
    $this->travel(5)->minutes();
    $next = $service->intake(json_encode(identityMunicipalDelivery([identityMunicipalRecord('new1'), identityMunicipalRecord('new2')]), JSON_THROW_ON_ERROR), $user);

    expect(array_column($service->review($next)['identities'], 'method'))->toBe(['review', 'review']);
    expect(fn () => $service->decide($next, $user, 'publish', null, $service->review($next)['token']))->toThrow(ValidationException::class);
    $this->assertDatabaseCount('parking_municipal_spaces', 1);
});

it('holds reused IDs on a nearby different bay and rejects targets from another dataset', function () {
    $this->freezeTime();
    DatasetSource::factory()->create();
    $user = identityMunicipalReviewer();
    $service = app(MunicipalImportService::class);
    $first = $service->intake(json_encode(identityMunicipalDelivery([identityMunicipalRecord('same')]), JSON_THROW_ON_ERROR), $user);
    $service->decide($first, $user, 'publish', null, $service->review($first)['token']);
    $this->travel(5)->minutes();
    $next = $service->intake(json_encode(identityMunicipalDelivery([identityMunicipalRecord('same', 4.90001)]), JSON_THROW_ON_ERROR), $user);
    $review = $service->review($next);
    $other = ParkingMunicipal::factory()->create();

    expect($review['identities'][0]['method'])->toBe('review');
    expect(fn () => $service->resolveIdentity($next, $user, 'same', $other->id, 'Invalid cross-dataset link', $review['token']))->toThrow(ValidationException::class);
    expect($next->fresh()->identity_decisions)->toBeNull();
    $this->assertDatabaseCount('parking_municipal_spaces', 2);
});

it('requires administrator authorization and a reason for municipal identity decisions', function () {
    DatasetSource::factory()->create();
    $admin = identityMunicipalReviewer();
    $service = app(MunicipalImportService::class);
    $import = $service->intake(json_encode(identityMunicipalDelivery([identityMunicipalRecord('a')]), JSON_THROW_ON_ERROR), $admin);
    $review = $service->review($import);
    $data = ['decision' => 'resolve_identity', 'external_id' => 'a', 'facility_id' => null, 'review_token' => $review['token']];
    $user = User::factory()->create();
    $user->assignRole(UserRole::USER);

    $this->actingAs($user)->patch(route('app.imports.update', $import), [...$data, 'reason' => 'Not authorized'])->assertForbidden();
    $this->actingAs($admin)->patch(route('app.imports.update', $import), $data)->assertSessionHasErrors('reason');
    expect($import->fresh()->identity_decisions)->toBeNull();
    $this->assertDatabaseCount('parking_municipal_spaces', 0);
});

/** Minimal GeoJSON evidence retaining Stockholm's regulation context and rotating feature identifiers. */
function identityMunicipalFeatureRecord(int $featureId, string $citation): array
{
    $record = identityMunicipalRecord('LTFR_P_RORELSEHINDRADE.'.$featureId);
    $record['source_attributes'] = [
        'type' => 'Feature', 'id' => $record['external_id'], 'geometry' => $record['geometry'],
        'properties' => ['FID' => $featureId, 'EXTENT_NO' => 8499, 'CITATION' => $citation],
    ];

    return $record;
}

it('retains distinct municipal identities when coincident regulations swap and replace their feature IDs', function () {
    $this->freezeTime();
    DatasetSource::factory()->create();
    $user = identityMunicipalReviewer();
    $service = app(MunicipalImportService::class);
    $first = $service->intake(json_encode(identityMunicipalDelivery([
        identityMunicipalFeatureRecord(1, '0180 2019-04459'), identityMunicipalFeatureRecord(2, '0180 2020-01573'),
    ]), JSON_THROW_ON_ERROR), $user);
    $service->decide($first, $user, 'publish', null, $service->review($first)['token']);
    $original = ParkingMunicipal::where('external_id', 'LTFR_P_RORELSEHINDRADE.1')->sole();
    $other = ParkingMunicipal::where('external_id', 'LTFR_P_RORELSEHINDRADE.2')->sole();
    $original->update(['visibility' => false]);
    $favorite = Favorite::factory()->for($user)->create(['favoritable_type' => $original->getMorphClass(), 'favoritable_id' => $original->id]);

    foreach ([[2, 1], [100, 101]] as [$firstId, $secondId]) {
        $this->travel(5)->minutes();
        $import = $service->intake(json_encode(identityMunicipalDelivery([
            identityMunicipalFeatureRecord($firstId, '0180 2019-04459'), identityMunicipalFeatureRecord($secondId, '0180 2020-01573'),
        ]), JSON_THROW_ON_ERROR), $user);
        $review = $service->review($import);

        expect($review['counts'])->toMatchArray(['new' => 0, 'missing' => 0, 'conflict' => 0]);
        expect($review['identities'][0])->toMatchArray(['facility_id' => $original->id, 'method' => 'source_context']);
        expect($review['identities'][1])->toMatchArray(['facility_id' => $other->id, 'method' => 'source_context']);
        $service->decide($import, $user, 'publish', null, $review['token']);
    }

    $this->assertDatabaseCount('parking_municipal_spaces', 2);
    expect($original->fresh())->visibility->toBeFalse()->source_record->external_id->toBe('LTFR_P_RORELSEHINDRADE.100');
    expect($other->fresh()->source_record['source_attributes']['properties']['CITATION'])->toBe('0180 2020-01573');
    expect($favorite->fresh()->favoritable_id)->toBe($original->id);
    expect($first->fresh()->identity_resolution[0]['external_id'])->toBe('LTFR_P_RORELSEHINDRADE.1');
});

it('requires municipal review when coincident claims have no unique verified source context', function (string $case) {
    $this->freezeTime();
    DatasetSource::factory()->create();
    $user = identityMunicipalReviewer();
    $service = app(MunicipalImportService::class);
    $records = [
        identityMunicipalFeatureRecord(1, '0180 2019-04459'),
        identityMunicipalFeatureRecord(2, $case === 'duplicate claims' ? '0180 2019-04459' : '0180 2020-01573'),
    ];
    if ($case === 'missing context') {
        $records[0]['source_attributes'] = new stdClass;
    }
    $first = $service->intake(json_encode(identityMunicipalDelivery($records), JSON_THROW_ON_ERROR), $user);
    $service->decide($first, $user, 'publish', null, $service->review($first)['token']);
    $this->travel(5)->minutes();
    $record = identityMunicipalFeatureRecord(3, '0180 2019-04459');
    if ($case === 'changed context') {
        $record['source_attributes']['properties']['CITATION'] = '0180 2025-01234';
    } elseif ($case === 'unverified feature ID') {
        $record['source_attributes']['id'] = 'another-feature';
    } elseif ($case === 'unverified FID') {
        $record['source_attributes']['properties']['FID'] = 999;
    } elseif ($case === 'missing context') {
        $record['source_attributes'] = new stdClass;
    }
    $import = $service->intake(json_encode(identityMunicipalDelivery([$record]), JSON_THROW_ON_ERROR), $user);
    $review = $service->review($import);

    expect($review['identities'][0]['method'])->toBe('review');
    expect(fn () => $service->decide($import, $user, 'publish', null, $review['token']))->toThrow(ValidationException::class);
    $this->assertDatabaseCount('parking_municipal_spaces', 2);
    expect($import->fresh()->state)->toBe('pending');
})->with(['duplicate claims', 'changed context', 'unverified feature ID', 'unverified FID', 'missing context']);

it('shows only uncertain identity tasks with source evidence from the same dataset', function () {
    $this->freezeTime();
    DatasetSource::factory()->create();
    $user = identityMunicipalReviewer();
    $service = app(MunicipalImportService::class);
    $first = $service->intake(json_encode(identityMunicipalDelivery([identityMunicipalRecord('a'), identityMunicipalRecord('b')]), JSON_THROW_ON_ERROR), $user);
    $service->decide($first, $user, 'publish', null, $service->review($first)['token']);
    $this->travel(5)->minutes();
    $second = $service->intake(json_encode(identityMunicipalDelivery([identityMunicipalRecord('c')]), JSON_THROW_ON_ERROR), $user);

    $this->actingAs($user)->get(route('app.imports.show', [$second, 'filter' => 'identity']))->assertInertia(fn (Assert $page) => $page
        ->where('filters.filter', 'identity')->where('review.identity_count', 1)->has('review.rows', 1)
        ->where('review.rows.0.external_id', 'c')->has('review.rows.0.identity.candidates', 2)
        ->where('review.rows.0.identity.candidates.0.source.geometry.type', 'Point')
        ->where('review.rows.0.identity.candidates.0.source.street', 'Teststraat'));
    $this->get(route('app.imports.show', [$second, 'filter' => 'identity', 'q' => 'no-match']))->assertInertia(fn (Assert $page) => $page
        ->has('review.rows', 0)->where('review.identity_count', 1));
});

it('requires a unique stable Den Haag point and at most one metre of movement', function (string $case) {
    $old = [...identityMunicipalRecord('1234567'), 'street' => null, 'number' => 2, 'orientation' => 'parallel', 'source_attributes' => [
        'ID' => 1234567, 'PARKEERVAK_ID' => '1234567', 'GUID' => '{AC456789-1234-CABC-9999-000000000001}', 'BEGINDATUM' => '2025-01-01', 'CAPACITEIT' => 2,
    ]];
    $new = $old;
    $new['geometry']['coordinates'][0] += $case === 'far' ? 0.00002 : 0.000014;
    $new['source_attributes']['BEGINDATUM'] = '2026-01-01';
    if ($case === 'capacity') {
        $new['number'] = $new['source_attributes']['CAPACITEIT'] = 4;
    }
    if ($case === 'reused') {
        $new['source_attributes']['GUID'] = '{'.Str::uuid().'}';
    }
    $records = [$new];
    if ($case === 'duplicate') {
        $other = $new;
        $other['external_id'] = '9876543';
        $other['geometry']['coordinates'][0] += 0.01;
        $records[] = $other;
    }
    [$service, $import] = reviewMunicipalTransition([$old], $records);
    if ($case !== 'other dataset') {
        $import->datasetSource->forceFill(['code' => 'nl-den-haag', 'selection' => 'algemeen-wfs-all']);
    }
    $identity = $service->review($import)['identities'][0];
    expect($identity['method'])->toBe($case === 'near' ? 'stable_point' : 'review')
        ->and($identity['facility_id'])->toBe($case === 'near' ? ParkingMunicipal::sole()->id : null);
})->with(['near', 'far', 'capacity', 'duplicate', 'reused', 'other dataset']);

it('limits Eindhoven street equivalence to initials on unambiguous interior points', function (string $old, string $new, string $evidence) {
    [$service, $import] = reviewMunicipalTransition(
        [[...identityMunicipalRecord('old'), 'street' => $old]],
        [[...identityPolygon('new'), 'street' => $new]],
    );
    $import->datasetSource->forceFill(['code' => 'nl-eindhoven', 'selection' => 'gehandicapten-all']);
    $identity = $service->review($import)['identities'][0];
    expect($identity['method'])->toBe($evidence === 'same' ? 'point_in_polygon' : 'review')
        ->and($identity['candidates'][0]['street_evidence'])->toBe($evidence)
        ->and($identity['suggested_id'])->toBe($evidence === 'same' ? null : ParkingMunicipal::sole()->id);
})->with([['A. Teststraat', 'A Teststraat', 'same'], ['Bomanshof', 'Bomansplaats', 'different'], ['Niet ingevuld', 'Niet ingevuld', 'missing']]);

function identityPolygon(string $id, float $x = 4.9): array
{
    return [
        ...identityMunicipalRecord($id),
        'geometry' => ['type' => 'Polygon', 'coordinates' => [[
            [$x - 0.00002, 52.29999], [$x + 0.00002, 52.29999], [$x + 0.00002, 52.30001],
            [$x - 0.00002, 52.30001], [$x - 0.00002, 52.29999],
        ]]],
    ];
}

function reviewMunicipalTransition(array $old, array $new): array
{
    DatasetSource::factory()->create();
    $user = identityMunicipalReviewer();
    $service = app(MunicipalImportService::class);
    $first = $service->intake(json_encode(identityMunicipalDelivery($old), JSON_THROW_ON_ERROR), $user);
    $service->decide($first, $user, 'publish', null, $service->review($first)['token']);
    test()->travel(5)->minutes();
    $next = $service->intake(json_encode(identityMunicipalDelivery($new), JSON_THROW_ON_ERROR), $user);

    return [$service, $next, $user];
}

it('links only the interior point on the same street and retains corrections and favorites', function () {
    $old = [...identityMunicipalRecord('old'), 'access_category' => 'unknown'];
    [$service, $import, $user] = reviewMunicipalTransition([$old, identityMunicipalRecord('adjacent', 4.90006)], [identityPolygon('new')]);
    $space = ParkingMunicipal::where('external_id', 'old')->sole();
    $space->update(['visibility' => false, 'street' => 'Corrected street']);
    $favorite = Favorite::factory()->for($user)->create(['favoritable_type' => $space->getMorphClass(), 'favoritable_id' => $space->id]);
    $review = $service->review($import);
    expect($review['identities'][0])->toMatchArray(['method' => 'point_in_polygon', 'facility_id' => $space->id]);
    expect($review['counts'])->toMatchArray(['changed' => 1, 'missing' => 1, 'conflict' => 0]);

    $service->decide($import, $user, 'publish', null, $review['token']);
    expect($space->fresh())->street->toBe('Corrected street')->visibility->toBeFalse();
    expect($space->fresh()->source_record['geometry']['type'])->toBe('Polygon');
    expect($favorite->fresh()->favoritable_id)->toBe($space->id);
});

it('does not guess at ambiguous, boundary, conflicting or downgraded point links', function (string $case) {
    $points = [identityMunicipalRecord('old')];
    $polygons = [identityPolygon('new')];
    switch ($case) {
        case 'boundary':
            $points[0]['geometry']['coordinates'][0] = $polygons[0]['geometry']['coordinates'][0][0][0];
            break;
        case 'outside':
            $points[0] = identityMunicipalRecord('old', 4.90004);
            break;
        case 'multiple points':
            $points[] = [...identityMunicipalRecord('other', 4.90001), 'street' => 'Other street'];
            break;
        case 'overlap':
            $polygons[] = identityPolygon('other', 4.90001);
            break;
        case 'reused ID':
            $points[] = identityMunicipalRecord('new', 4.91);
            break;
        case 'downgrade':
            $polygons[0]['access_category'] = 'unknown';
            break;
    }
    [$service, $import] = reviewMunicipalTransition($points, $polygons);
    foreach ($service->review($import)['identities'] as $identity) {
        expect($identity)->toMatchArray(['method' => 'review', 'suggested_id' => null]);
    }
})->with(['boundary', 'outside', 'multiple points', 'overlap', 'reused ID', 'downgrade']);

it('checks selected suggestions atomically against the locked review and records the actor per link', function () {
    [$service, $import, $user] = reviewMunicipalTransition(
        [identityMunicipalRecord('a'), identityMunicipalRecord('b', 4.901)],
        [[...identityPolygon('11'), 'street' => 'Other'], [...identityPolygon('22', 4.901), 'street' => null]],
    );
    $review = $service->review($import);
    expect($review['counts']['conflict'])->toBe(2);
    $this->actingAs($user)->get(route('app.imports.show', $import))->assertInertia(fn (Assert $page) => $page
        ->has('review.identity_suggestions', 2)->where('review.identity_suggestions.0.previous_id', 'a'));
    $url = route('app.imports.update', $import);
    $payload = ['decision' => 'confirm_suggestions', 'review_token' => $review['token'], 'reason' => 'Checked both polygons'];
    $this->patch($url, $payload + ['suggestion_ids' => ['11', 'invalid']])->assertSessionHasErrors('identity');
    expect($import->fresh()->identity_decisions)->toBeNull();
    $this->patch($url, $payload + ['suggestion_ids' => ['11', '22']])->assertSessionHasNoErrors();
    $updated = $import->fresh();
    expect($service->review($updated)['counts']['conflict'])->toBe(0);
    foreach (['11', '22'] as $index => $id) {
        expect($updated->identity_decisions[hash('sha256', $id)])->toMatchArray([
            'facility_id' => $review['identities'][$index]['suggested_id'], 'actor_id' => $user->id, 'reason' => $payload['reason'],
        ]);
    }
    $this->patch($url, $payload + ['suggestion_ids' => ['11']])->assertSessionHasErrors('identity');
    expect($updated->state)->toBe('pending');
});

it('distinguishes equivalent linework, coordinate noise and actual movement', function () {
    $line = [...identityMunicipalRecord('line'), 'geometry' => ['type' => 'LineString', 'coordinates' => [[4.92, 52.3], [4.9201, 52.3]]]];
    $reversed = [...$line, 'external_id' => 'rotated', 'street' => 'TESTSTRAAT'];
    $reversed['geometry']['coordinates'] = array_reverse($line['geometry']['coordinates']);
    [$service, $import] = reviewMunicipalTransition(
        [$line, identityPolygon('stable'), identityPolygon('moved', 4.901), identityPolygon('far', 4.902)],
        [$reversed, identityPolygon('stable', 4.9000004), identityPolygon('moved', 4.901004), identityPolygon('far', 4.90204)],
    );
    $identities = $service->review($import)['identities'];
    expect(array_column($identities, 'method'))->toBe(['geometry', 'source_precision', 'review', 'review']);
    expect($identities[2]['suggested_id'])->not->toBeNull();
    expect($identities[3]['suggested_id'])->toBeNull();
});

it('preserves literal street matches when normalization makes coincident claims indistinguishable', function () {
    $record = function (int $id, string $street): array {
        $record = identityMunicipalFeatureRecord($id, 'same regulation');
        $record['street'] = $street;
        $record['source_attributes']['properties']['STREET_NAME'] = $street;

        return $record;
    };
    [$service, $import] = reviewMunicipalTransition(
        [$record(1, 'Emils gata'), $record(2, 'Emils Gata')],
        [$record(101, 'Emils Gata'), $record(102, 'Emils gata'), $record(103, 'EMILS GATA')],
    );

    $ids = ParkingMunicipal::pluck('id', 'external_id');
    $rows = $service->review($import)['identities'];
    expect(array_column($rows, 'facility_id'))->toBe([$ids['LTFR_P_RORELSEHINDRADE.2'], $ids['LTFR_P_RORELSEHINDRADE.1'], null]);
    expect($rows[2]['method'])->toBe('review');
});

it('requires stable bay details and a known ID for rounding on unnamed polygons', function () {
    $bay = fn (string $id, float $x): array => [...identityPolygon($id, $x), 'street' => null, 'number' => 1, 'orientation' => 'parallel'];
    [$service, $import] = reviewMunicipalTransition(
        [$bay('stable', 4.9), $bay('changed', 4.901), $bay('old', 4.902), $bay('unknown', 4.903)],
        [
            $bay('stable', 4.9000004),
            [...$bay('changed', 4.9010004), 'orientation' => 'angle'],
            $bay('new', 4.9020004),
            [...$bay('unknown', 4.9030004), 'number' => null],
        ],
    );
    $rows = $service->review($import)['identities'];
    expect(array_column($rows, 'method'))->toBe(['source_precision', 'review', 'review', 'review']);
    expect(array_column($rows, 'suggested_id'))->toBe([null, null, null, null]);
});

function stockholmLineClaim(int $fid, string $street, string $citation, bool $reverse = false): array
{
    $record = identityMunicipalFeatureRecord($fid, $citation);
    $line = [[4.9, 52.3], [4.9001, 52.3]];
    $record['geometry'] = ['type' => 'LineString', 'coordinates' => $reverse ? array_reverse($line) : $line];
    $record['access_category'] = 'unknown';
    $record['street'] = $street;
    $record['source_attributes']['geometry'] = $record['geometry'];
    $record['source_attributes']['properties']['STREET_NAME'] = $street;

    return $record;
}

it('keeps exact Stockholm line claims when a weaker claim competes in either order', function (bool $first) {
    $exact = stockholmLineClaim(49634, 'Emils gata', 'A');
    $weaker = stockholmLineClaim(49635, 'Emils Gata', 'B', true);
    [$service, $import, $user] = reviewMunicipalTransition(
        [stockholmLineClaim(2272, 'Emils gata', 'A')],
        $first ? [$exact, $weaker] : [$weaker, $exact],
    );
    $review = $service->review($import);
    $rows = collect($review['identities'])->keyBy('external_id');
    expect($rows[$exact['external_id']])->toMatchArray(['method' => 'geometry', 'facility_id' => ParkingMunicipal::sole()->id]);
    expect($rows[$weaker['external_id']])->toMatchArray(['method' => 'review', 'facility_id' => null, 'suggested_id' => null]);
    expect($review['counts'])->toMatchArray(['conflict' => 1, 'missing' => 0]);
    expect(fn () => $service->decide($import, $user, 'publish', null, $review['token']))->toThrow(ValidationException::class);
})->with([true, false]);

it('preserves three coincident Stockholm rules across a feature ID rotation', function () {
    [$service, $import] = reviewMunicipalTransition(
        [stockholmLineClaim(1, 'Emils gata', 'A'), stockholmLineClaim(2, 'Emils gata', 'B'), stockholmLineClaim(3, 'Emils Gata', 'A')],
        [stockholmLineClaim(101, 'Emils Gata', 'A'), stockholmLineClaim(102, 'Emils gata', 'B'), stockholmLineClaim(103, 'Emils gata', 'A')],
    );
    $ids = ParkingMunicipal::pluck('id', 'external_id');
    $review = $service->review($import);
    expect($review['counts'])->toMatchArray(['conflict' => 0, 'missing' => 0]);
    expect(array_column($review['identities'], 'facility_id'))->toBe([
        $ids['LTFR_P_RORELSEHINDRADE.3'], $ids['LTFR_P_RORELSEHINDRADE.2'], $ids['LTFR_P_RORELSEHINDRADE.1'],
    ]);
});

it('only proposes an isolated point just outside a matching bay and never assigns it automatically', function () {
    [$service, $import, $user] = reviewMunicipalTransition(
        [identityMunicipalRecord('old', 4.900025), identityMunicipalRecord('other', 4.901025), identityMunicipalRecord('shared', 4.902025)],
        [identityPolygon('bay'), [...identityPolygon('different', 4.901), 'street' => 'Elsewhere'], identityPolygon('first', 4.902), identityPolygon('second', 4.90205)],
    );
    $rows = $service->review($import)['identities'];
    expect(array_column($rows, 'method'))->toBe(['review', 'review', 'review', 'review']);
    expect(array_column($rows, 'suggested_id'))->toBe([ParkingMunicipal::where('external_id', 'old')->sole()->id, null, null, null]);
    expect($rows[0]['candidates'][0]['point_relation'])->toBe('outside');
    expect($rows[0]['candidates'][0]['edge_distance'])->toBeBetween(0.3, 0.4);
    $this->actingAs($user)->get(route('app.imports.show', $import))->assertInertia(fn (Assert $page) => $page
        ->has('review.identity_suggestions', 1)->where('review.identity_suggestions.0.external_id', 'bay'));
});

it('flags a candidate already assigned outside the review filter', function () {
    [$service, $import, $user] = reviewMunicipalTransition(
        [identityMunicipalRecord('old')],
        [identityMunicipalRecord('retained'), identityMunicipalRecord('nearby', 4.90005)],
    );
    $this->actingAs($user)->get(route('app.imports.show', [$import, 'filter' => 'identity']))->assertInertia(fn (Assert $page) => $page
        ->has('review.rows', 1)->where('review.rows.0.identity.candidates.0.assigned_to', 'retained'));
});

function stockholmRule(int $fid, string $citation, string $rate, ?string $address = null): array
{
    $record = stockholmLineClaim($fid, 'Emils gata', $citation);
    $record['source_attributes']['properties'] += [
        'RDT_URL' => 'https://example.test/'.$citation, 'VALID_FROM' => '2025-01-01', 'PARKING_RATE' => $rate,
    ];
    if ($address !== null) {
        $record['source_attributes']['properties']['ADDRESS'] = $address;
    }

    return $record;
}

function stockholmTransition(array $old, array $new): array
{
    $dataset = ['code' => 'se-stockholm', 'selection' => 'prorelsehindrad-all'];
    DatasetSource::factory()->create($dataset);
    $user = identityMunicipalReviewer();
    $service = app(MunicipalImportService::class);
    $delivery = fn (array $records): string => json_encode([
        ...identityMunicipalDelivery($records), 'dataset' => $dataset['code'], 'selection' => $dataset['selection'],
    ], JSON_THROW_ON_ERROR);
    $first = $service->intake($delivery($old), $user);
    $service->decide($first, $user, 'publish', null, $service->review($first)['token']);
    test()->travel(5)->minutes();

    return [$service, $service->intake($delivery($new), $user), $user];
}

it('matches only unique Stockholm street variants after trimming outer spaces', function (string $variant) {
    $claim = function (int $id, string $street): array {
        $row = stockholmRule($id, 'A', '1');
        $row['street'] = $row['source_attributes']['properties']['STREET_NAME'] = $street;

        return $row;
    };
    $old = [$claim(1, ' Carl Bondes väg'), $claim(2, 'Carl Bondes Väg')];
    $new = [$claim(11, $variant === 'internal' ? 'Carl  Bondes väg' : 'Carl Bondes väg '), $claim(12, 'Carl Bondes Väg')];
    if ($variant === 'duplicate') {
        $old[] = $claim(3, 'Carl Bondes väg');
    }
    if ($variant === 'changed') {
        $new[0]['source_attributes']['properties']['EXTENT_NO']++;
    }
    [$service, $import] = stockholmTransition($old, $new);
    $review = $service->review($import);
    $ids = ParkingMunicipal::orderBy('external_id')->pluck('id');
    expect($review['identities'][0]['facility_id'])->toBe($variant === 'unique' ? $ids[0] : null)
        ->and($review['identities'][1]['facility_id'])->toBe($ids[1])
        ->and($import->records[0]['source']['street'])->toBe($new[0]['street']);
})->with(['unique', 'internal', 'duplicate', 'changed']);

it('retains the right Stockholm regulation when tariff and address placeholder change', function () {
    [$service, $import] = stockholmTransition(
        [stockholmRule(1, 'A', '1', '<Adress saknas>'), stockholmRule(2, 'B', '2', '<Adress saknas>')],
        [stockholmRule(11, 'B', '1'), stockholmRule(12, 'A', '2')],
    );
    $review = $service->review($import);
    expect($review['counts']['conflict'])->toBe(0)
        ->and(array_column($review['identities'], 'facility_id'))->toBe(ParkingMunicipal::orderByDesc('external_id')->pluck('id')->all())
        ->and($review['rows'][0]['after']['source_attributes']['properties']['PARKING_RATE'])->toBe('1')
        ->and($review['rows'][0]['fields'])->toContain('source_attributes');
});

it('does not infer a Stockholm regulation across competing claims or meaningful changes', function (string $case) {
    $old = [stockholmRule(1, 'A', '1'), stockholmRule(2, $case === 'old duplicate' ? 'A' : 'B', '2')];
    $new = [stockholmRule(11, 'A', '3', $case === 'address' ? 'Gatan 2' : null)];
    if ($case === 'incoming duplicate') {
        $new[] = stockholmRule(12, 'A', '4');
    }
    if ($case === 'hours') {
        $new[0]['source_attributes']['properties']['START_TIME'] = '09:00';
    }
    [$service, $import] = $case === 'another source' ? reviewMunicipalTransition($old, $new) : stockholmTransition($old, $new);
    expect($service->review($import)['counts']['conflict'])->toBe(count($new));
})->with(['old duplicate', 'incoming duplicate', 'address', 'hours', 'another source']);

it('requires an explicit bijection for a Stockholm group and preserves the reviewer per decision', function () {
    [$service,$import,$user] = stockholmTransition(
        [stockholmRule(1, 'A', '1'), stockholmRule(2, 'A', '1')],
        [stockholmRule(11, 'A', '2'), stockholmRule(12, 'A', '2')],
    );
    $review = $service->review($import);
    expect($review['identity_groups'])->toHaveCount(1)->and($review['counts']['conflict'])->toBe(2);
    $group = $review['identity_groups'][0];
    $ids = array_reverse(array_column($group['retained'], 'id'));
    $url = route('app.imports.update', $import);
    $this->actingAs($user);
    $data = ['decision' => 'resolve_group', 'review_token' => $review['token'], 'group_key' => $group['key'], 'reason' => 'Checked original decisions', 'group_targets' => $ids];
    $this->patch($url, [...$data, 'group_targets' => [$ids[0], $ids[0]]])->assertSessionHasErrors('group_targets.0');
    $this->patch($url, [...$data, 'group_targets' => [$ids[0], (string) Str::uuid()]])->assertSessionHasErrors('identity');
    expect($import->refresh()->identity_decisions ?? [])->toBeEmpty();
    $this->patch($url, $data)->assertSessionHasNoErrors();
    $this->patch($url, $data)->assertSessionHasErrors('identity');
    $after = $service->review($import->refresh());
    expect($import->state)->toBe('pending')->and($after['identity_groups'])->toBeEmpty()
        ->and(array_column($after['identities'], 'facility_id'))->toBe($ids);
    foreach ($after['identities'] as $row) {
        expect($row['decision']['actor_id'])->toBe($user->id)->and($row['decision']['reason'])->toBe($data['reason']);
    }
});

it('excludes unequal Stockholm groups from bulk review', function () {
    [$service,$import] = stockholmTransition(
        [stockholmRule(1, 'A', '1'), stockholmRule(2, 'A', '1')],
        [stockholmRule(11, 'A', '2'), stockholmRule(12, 'A', '2'), stockholmRule(13, 'A', '2')],
    );
    expect($service->review($import)['identity_groups'])->toBeEmpty();
});

it('retains a Stockholm pair as a set without inventing individual aliases across deliveries', function () {
    [$service, $import, $user] = stockholmTransition(
        [stockholmRule(1, 'A', '1'), stockholmRule(2, 'A', '1')],
        [stockholmRule(12, 'A', '2'), stockholmRule(11, 'A', '2')],
    );
    $spaces = ParkingMunicipal::orderBy('id')->get();
    $previous = $spaces->first()->publishedImport;
    $original = $previous->identity_resolution;
    $review = $service->review($import);
    $group = $review['identity_groups'][0];
    expect($group['continuity']['facility_ids'])->toBe($spaces->modelKeys());
    $url = route('app.imports.update', $import);
    $data = ['decision' => 'preserve_group', 'review_token' => $review['token'], 'group_key' => $group['key'], 'reason' => 'Same regulation and both locations retained'];
    $this->actingAs($user)->patch($url, [...$data, 'reason' => ' '])->assertSessionHasErrors('reason');
    $this->patch($url, $data)->assertSessionHasNoErrors();
    $this->patch($url, $data)->assertSessionHasErrors('identity');
    $review = $service->review($import->refresh());
    expect($import->state)->toBe('pending')->and($review['counts']['conflict'])->toBe(0)
        ->and($review['counts']['missing'])->toBe(0)->and($review['counts']['new'])->toBe(0)
        ->and($review['identity_groups'])->toBeEmpty()
        ->and(app(DatasetPublicationPolicy::class)->assess($import, $import->datasetSource, $review)['reasons'])->toContain('review_blocked');
    $service->decide($import, $user, 'publish', null, $review['token']);
    $import->refresh();
    expect($previous->refresh()->identity_resolution)->toBe($original)
        ->and(ParkingMunicipal::orderBy('id')->get()->modelKeys())->toBe($spaces->modelKeys())
        ->and(ParkingMunicipal::where('published_import_id', $import->id)->count())->toBe(2)
        ->and($import->before_values)->toHaveCount(2);
    foreach ($import->identity_resolution as $identity) {
        expect($identity['facility_id'])->toBeNull()->and($identity['method'])->toBe('regulation_group')
            ->and($identity['decision']['facility_ids'])->toBe($spaces->modelKeys())
            ->and($identity['decision']['actor_id'])->toBe($user->id)
            ->and($identity['decision']['reason'])->toBe($data['reason'])
            ->and($identity['decision']['incoming_ids'])->toEqualCanonicalizing(array_column($group['incoming'], 'external_id'))
            ->and($identity['decision']['previous_ids'])->toEqualCanonicalizing(array_column($group['retained'], 'external_id'));
    }
    $this->travel(5)->minutes();
    $again = $service->intake(json_encode([...identityMunicipalDelivery([stockholmRule(21, 'A', '3'), stockholmRule(22, 'A', '3')]), 'dataset' => 'se-stockholm', 'selection' => 'prorelsehindrad-all'], JSON_THROW_ON_ERROR), $user);
    $repeat = $service->review($again);
    $pair = $repeat['identity_groups'][0]['continuity'];
    expect($pair['previous_ids'])->toBe($identity['decision']['incoming_ids'])
        ->and($pair['previous_source']['source_attributes']['properties']['PARKING_RATE'])->toBe('2');
    $this->travel(5)->minutes();
    $next = $service->intake(json_encode([...identityMunicipalDelivery([stockholmRule(11, 'A', '2')]), 'dataset' => 'se-stockholm', 'selection' => 'prorelsehindrad-all'], JSON_THROW_ON_ERROR), $user);
    $split = $service->review($next);
    expect($split['counts']['conflict'])->toBe(1)->and($split['identity_groups'])->toBeEmpty()
        ->and($split['identities'][0]['facility_id'])->toBeNull()
        ->and(app(DatasetPublicationPolicy::class)->assess($next, $next->datasetSource, $split)['counts']['newly_missing'])->toBe(2);
});

it('automatically retains only unchanged approved Stockholm pairs across successive deliveries', function () {
    [$service, $import, $user] = stockholmTransition(
        [stockholmRule(1, 'A', '1'), stockholmRule(2, 'A', '1')],
        [stockholmRule(11, 'A', '2'), stockholmRule(12, 'A', '2')],
    );
    $review = $service->review($import);
    $group = $review['identity_groups'][0];
    $service->resolveGroup($import, $user, $group['key'], null, 'Keep both bays', $review['token']);
    $service->decide($import, $user, 'publish', null, $service->review($import->refresh())['token']);

    $deliver = function (int $fid) use ($service, $user) {
        $this->travel(5)->minutes();
        $records = [stockholmRule($fid, 'A', '2'), stockholmRule($fid + 1, 'A', '2')];

        return $service->intake(json_encode([
            ...identityMunicipalDelivery($records), 'dataset' => 'se-stockholm', 'selection' => 'prorelsehindrad-all',
        ], JSON_THROW_ON_ERROR), $user, automatic: true);
    };

    $ids = $group['continuity']['facility_ids'];
    $previous = $import->id;
    foreach ([21, 31] as $fid) {
        $next = $deliver($fid)->refresh();
        expect($next->publication_method)->toBe('automatic');
        expect(ParkingMunicipal::where('published_import_id', $next->id)->orderBy('id')->pluck('id')->all())->toBe($ids);
        foreach ($next->identity_resolution as $identity) {
            expect($identity['facility_id'])->toBeNull();
            expect($identity['decision'])->toMatchArray([
                'facility_ids' => $ids, 'approved_import_id' => $import->id, 'previous_import_id' => $previous,
                'actor_id' => $user->id, 'reason' => 'Keep both bays',
            ]);
        }
        $previous = $next->id;
    }

    Favorite::factory()->for($user)->create(['favoritable_type' => (new ParkingMunicipal)->getMorphClass(), 'favoritable_id' => $ids[0]]);
    $protected = $deliver(41);
    expect($protected->state)->toBe('pending');
    expect($protected->publication_checks['counts']['conflict'])->toBe(2);
});

it('refuses Stockholm pair preservation for unequal claims or protected UUIDs', function (string $case) {
    [$service, $import, $user] = stockholmTransition(
        [stockholmRule(1, 'A', '1'), stockholmRule(2, 'A', $case === 'old rate' ? '4' : '1')],
        [stockholmRule(11, 'A', '2'), stockholmRule(12, 'A', $case === 'new rate' ? '3' : '2')],
    );
    $space = ParkingMunicipal::firstOrFail();
    $review = $service->review($import);
    $data = ['decision' => 'preserve_group', 'group_key' => $review['identity_groups'][0]['key'], 'review_token' => $review['token'], 'reason' => 'Test'];
    if ($case === 'favorite') {
        Favorite::factory()->for($user)->create(['favoritable_type' => $space->getMorphClass(), 'favoritable_id' => $space->id]);
    }
    if ($case === 'hidden') {
        $space->update(['visibility' => false]);
    }
    if ($case === 'correction') {
        $space->update(['street' => 'Corrected']);
    }
    $now = $service->review($import);
    expect($now['identity_groups'][0]['continuity'])->toBeNull()->and($now['counts']['conflict'])->toBe(2);
    $this->actingAs($user)->patch(route('app.imports.update', $import), [...$data, 'review_token' => $now['token']])->assertSessionHasErrors('identity');
    expect($import->refresh()->identity_decisions)->toBeNull();
})->with(['old rate', 'new rate', 'favorite', 'hidden', 'correction']);

it('rechecks a retained Stockholm group when a favorite appears before publication', function () {
    [$service, $import, $user] = stockholmTransition(
        [stockholmRule(1, 'A', '1'), stockholmRule(2, 'A', '1')],
        [stockholmRule(11, 'A', '2'), stockholmRule(12, 'A', '2')],
    );
    $review = $service->review($import);
    $group = $review['identity_groups'][0];
    $url = route('app.imports.update', $import);
    $data = ['decision' => 'preserve_group', 'group_key' => $group['key'], 'review_token' => $review['token'], 'reason' => 'Same pair'];
    $this->actingAs($user)->patch($url, [...$data, 'group_targets' => $group['continuity']['facility_ids']])->assertSessionHasErrors('group_targets');
    $this->patch($url, $data)->assertSessionHasNoErrors();
    $ready = $service->review($import->refresh());
    expect($ready['counts']['conflict'])->toBe(0);
    $space = ParkingMunicipal::firstOrFail();
    Favorite::factory()->for($user)->create(['favoritable_type' => $space->getMorphClass(), 'favoritable_id' => $space->id]);
    expect(fn () => $service->decide($import, $user, 'publish', null, $ready['token']))->toThrow(ValidationException::class);
    expect($import->refresh()->state)->toBe('pending')->and($service->review($import)['counts']['conflict'])->toBe(2)
        ->and($import->identity_decisions['pair:'.$group['key']]['reason'])->toBe($data['reason']);
});

function eindhovenLegacyPoint(int $id, float $longitude = 4.9): array
{
    return [...identityMunicipalRecord((string) $id, $longitude), 'number' => 1, 'access_category' => 'unknown',
        'source_attributes' => ['aantal' => 1, 'objectid' => $id, 'type_en_merk' => 'Parkeerplaats Gehandicapten']];
}

function eindhovenGeneralBay(int $id): array
{
    return [...identityPolygon((string) $id), 'street' => 'Dwarsstraat',
        'source_attributes' => ['objectid' => $id, 'type' => 'e6a', 'type_parkeerplaats' => 'Algemene gehandicaptenparkeerplaats']];
}

it('requires a single legacy Eindhoven place well inside one general bay across street changes', function (string $case) {
    $old = eindhovenLegacyPoint(11, $case === 'edge' ? 4.900019 : 4.9);
    $bay = eindhovenGeneralBay(22);
    if ($case === 'capacity') {
        $old['number'] = 2;
    } elseif ($case === 'wrong type') {
        $bay['source_attributes']['type'] = 'other';
    } elseif ($case === 'placeholder') {
        $old['street'] = 'Niet ingevuld';
    }
    [$service, $import] = reviewMunicipalTransition([$old], $case === 'overlap' ? [$bay, eindhovenGeneralBay(23)] : [$bay]);
    if ($case !== 'other source') {
        $import->datasetSource->forceFill(['code' => 'nl-eindhoven', 'selection' => 'gehandicapten-all']);
    }
    foreach ($service->review($import)['identities'] as $row) {
        expect($row['method'])->toBe($case === 'interior' ? 'point_in_polygon' : 'review')
            ->and($row['facility_id'])->toBe($case === 'interior' ? ParkingMunicipal::sole()->id : null);
    }
})->with(['interior', 'edge', 'capacity', 'wrong type', 'placeholder', 'overlap', 'other source']);

it('separates distant Eindhoven object ID reuse from competing nearby claims', function (string $case) {
    $old = eindhovenLegacyPoint(11);
    $collision = eindhovenLegacyPoint(22, $case === 'nearby' ? 4.9001 : 4.92);
    $collision['street'] = $case === 'same street' ? 'Teststraat' : 'Anderestraat';
    $bay = eindhovenGeneralBay(22);
    if ($case !== 'different target street') {
        $bay['street'] = 'Teststraat';
    }
    if ($case === 'unknown provenance') {
        unset($collision['source_attributes']['objectid']);
    }
    [$service, $import] = reviewMunicipalTransition([$old, $collision], [$bay]);
    $import->datasetSource->forceFill(['code' => 'nl-eindhoven', 'selection' => 'gehandicapten-all']);
    $row = $service->review($import)['identities'][0];
    expect($row['method'])->toBe($case === 'distant' ? 'point_in_polygon' : 'review')
        ->and($row['facility_id'])->toBe($case === 'distant' ? ParkingMunicipal::where('external_id', '11')->sole()->id : null);
})->with(['distant', 'nearby', 'same street', 'different target street', 'unknown provenance']);

it('recognizes additional polygon bays only when the old neighbours still coexist', function (string $case) {
    $old = [...identityPolygon('retained'), 'number' => 1];
    $extra = [...identityPolygon('extra', $case === 'overlap' ? 4.90001 : 4.90008), 'number' => 1];
    $before = [$old];
    $after = [$extra, $old];
    if ($case === 'missing') {
        $before[] = identityPolygon('missing', 4.90014);
    } elseif ($case === 'duplicate') {
        $after[] = [...$extra, 'external_id' => 'copy'];
    } elseif ($case === 'retained first') {
        $after = [$old, $extra];
    } elseif ($case === 'touching') {
        $after[0]['geometry']['coordinates'][0][0][0] = $after[0]['geometry']['coordinates'][0][3][0]
            = $after[0]['geometry']['coordinates'][0][4][0] = $old['geometry']['coordinates'][0][1][0];
    }
    [$service, $import] = reviewMunicipalTransition($before, $after);
    $rows = collect($service->review($import)['identities'])->keyBy('external_id');
    expect($rows['retained']['method'])->toBe('source_id')
        ->and($rows['extra']['method'])->toBe(in_array($case, ['missing', 'duplicate', 'overlap'], true) ? 'review' : 'new')
        ->and($rows['extra']['facility_id'])->toBeNull();
})->with(['extra first', 'retained first', 'touching', 'missing', 'duplicate', 'overlap']);

it('previews a complete selection and keeps the previous UUID and history when explicitly replacing an uncertain location', function () {
    [$service, $import, $user] = reviewMunicipalTransition([identityMunicipalRecord('old')], [identityMunicipalRecord('next', 4.90006)]);
    $old = ParkingMunicipal::sole();
    $previous = $old->published_import_id;
    $review = $service->review($import, preview: true);
    expect($review['snapshot'])->toMatchArray(['new' => ['next'], 'hide' => [$old->id => 'old'], 'protected' => [], 'reasons' => []]);
    $this->actingAs($user)->get(route('app.imports.show', $import))->assertInertia(fn (Assert $page) => $page
        ->where('review.snapshot.new', ['next'])->where('review.snapshot.token', $review['snapshot']['token']));
    expect($old->refresh()->visibility)->toBeTrue();
    expect(fn () => $service->decide($import, $user, 'publish_snapshot', null, $review['token']))->toThrow(ValidationException::class);
    $this->actingAs($user)->patch(route('app.imports.update', $import), [
        'decision' => 'publish_snapshot', 'review_token' => $review['token'], 'snapshot_token' => $review['snapshot']['token'],
    ])->assertSessionHasNoErrors()->assertRedirect(route('app.imports.index'));
    $import->refresh();
    expect($old->refresh()->visibility)->toBeFalse()
        ->and($old->published_import_id)->toBe($previous)
        ->and($import->before_values[$old->id]['visibility'])->toBeTrue()
        ->and($import->identity_resolution[0]['facility_id'])->not->toBe($old->id)
        ->and($import->identity_resolution[0]['method'])->toBe('new')
        ->and($import->publication_checks['snapshot']['hide'])->toBe([$old->id => 'old'])
        ->and(ParkingMunicipal::where('visibility', true)->sole()->external_id)->toBe('next');
});

it('excludes snapshot-hidden locations from missing only until they return to the source', function () {
    $old = identityMunicipalRecord('old');
    $kept = identityMunicipalRecord('kept', 4.91);
    [$service, $import, $user] = reviewMunicipalTransition([$old, $kept], [$kept]);
    $plan = $service->review($import, preview: true)['snapshot'];
    $service->decide($import, $user, 'publish_snapshot', null, $plan['token']);
    $hidden = ParkingMunicipal::where('external_id', 'old')->sole();

    $deliver = function (array $records) use ($service, $user): DatasetImport {
        $this->travel(5)->minutes();

        return $service->intake(json_encode(identityMunicipalDelivery($records), JSON_THROW_ON_ERROR), $user);
    };
    $next = $deliver([$kept]);
    $review = $service->review($next);
    expect(array_column($review['rows'], 'external_id'))->toBe(['kept']);
    $service->decide($next, $user, 'publish', null, $review['token']);
    expect($next->refresh()->publication_checks['counts'])->toMatchArray(['missing' => 0, 'newly_missing' => 0]);

    $return = $deliver([$old, $kept]);
    $service->decide($return, $user, 'publish', null, $service->review($return)['token']);
    expect($hidden->refresh()->published_import_id)->toBe($return->id);
    expect($hidden->visibility)->toBeFalse();

    $absent = $deliver([$kept]);
    $service->decide($absent, $user, 'publish', null, $service->review($absent)['token']);
    expect($absent->refresh()->publication_checks['counts'])->toMatchArray(['missing' => 1, 'newly_missing' => 1]);
});

it('refuses snapshot publication when a contribution or correction appears after preview', function (string $case) {
    [$service, $import, $user] = reviewMunicipalTransition([identityMunicipalRecord('old')], [identityMunicipalRecord('next', 4.90006)]);
    $old = ParkingMunicipal::sole();
    $token = $service->review($import, preview: true)['snapshot']['token'];
    if ($case === 'favorite') {
        Favorite::factory()->for($user)->create(['favoritable_type' => $old->getMorphClass(), 'favoritable_id' => $old->id]);
    } else {
        $old->update(['street' => 'Correctie']);
    }
    $plan = $service->review($import, preview: true)['snapshot'];
    expect($plan['new'])->toBe([])->and($plan['hide'])->toBe([])->and($plan['protected'])->toBe(['old']);
    expect(fn () => $service->decide($import, $user, 'publish_snapshot', null, $token))->toThrow(ValidationException::class);
    expect($old->refresh()->visibility)->toBeTrue()->and($import->refresh()->state)->toBe('pending');
    if ($case === 'favorite') {
        $this->assertDatabaseCount('favorites', 1);
    }
})->with(['favorite', 'correction']);

it('blocks a suspicious complete selection even with a fresh snapshot token', function () {
    [$service, $import, $user] = reviewMunicipalTransition(
        [identityMunicipalRecord('a'), identityMunicipalRecord('b', 4.901), identityMunicipalRecord('c', 4.902)],
        [identityMunicipalRecord('new', 4.905)],
    );
    $plan = $service->review($import, preview: true)['snapshot'];
    expect($plan['reasons'])->toContain('many_missing');
    expect(fn () => $service->decide($import, $user, 'publish_snapshot', null, $plan['token']))->toThrow(ValidationException::class);
    expect(ParkingMunicipal::where('visibility', true)->count())->toBe(3);
});

it('keeps explicit links when using the complete selection for other uncertain rows', function () {
    [$service, $import, $user] = reviewMunicipalTransition(
        [identityMunicipalRecord('old'), identityMunicipalRecord('other', 4.902)],
        [identityMunicipalRecord('next', 4.90006), identityMunicipalRecord('extra', 4.90206)],
    );
    $id = ParkingMunicipal::where('external_id', 'old')->sole()->id;
    $service->resolveIdentity($import, $user, 'next', $id, 'Confirmed link', $service->review($import)['token']);
    $plan = $service->review($import->refresh(), preview: true)['snapshot'];
    expect($plan['new'])->toBe(['extra']);
    $service->decide($import, $user, 'publish_snapshot', null, $plan['token']);
    expect($import->refresh()->identity_resolution[0])->toMatchArray(['method' => 'manual', 'facility_id' => $id])
        ->and(ParkingMunicipal::findOrFail($id)->visibility)->toBeTrue();
});

it('requires a separate motivated snapshot exception for growth and missing records and audits it', function () {
    config(['dataset-deliveries.automatic_publication.limits.growth_minimum' => 1]);
    [$service, $import, $user] = reviewMunicipalTransition(
        [identityMunicipalRecord('a'), identityMunicipalRecord('b', 4.901), identityMunicipalRecord('c', 4.902)],
        [identityMunicipalRecord('next', 4.90006)],
    );
    $review = $service->review($import, preview: true);
    $plan = $review['snapshot'];
    expect($plan['can_confirm_exception'])->toBeTrue()
        ->and($plan['reasons'])->toBe(['many_missing', 'rapid_growth'])
        ->and($plan['new'])->toBe(['next']);
    $url = route('app.imports.update', $import);
    $data = ['decision' => 'publish_snapshot_exception', 'review_token' => $review['token'], 'snapshot_token' => $plan['token']];
    $this->actingAs($user)->patch($url, $data + ['reason' => '   '])->assertSessionHasErrors('reason');
    $data['reason'] = 'Complete survey verified';
    $this->patch($url, ['decision' => 'publish_snapshot'] + $data)->assertSessionHasErrors('decision');
    $this->patch($url, ['snapshot_token' => $review['token']] + $data)->assertSessionHasErrors('decision');
    expect($import->refresh()->state)->toBe('pending')->and(ParkingMunicipal::where('visibility', true)->count())->toBe(3);
    $this->patch($url, $data)->assertSessionHasNoErrors()->assertRedirect(route('app.imports.index'));
    expect($import->refresh()->publication_checks['snapshot'])->toMatchArray($plan + ['exception_confirmed' => true])
        ->and($import->review_reason)->toBe($data['reason'])
        ->and($import->reviewed_by)->toBe($user->id)
        ->and($import->reviewed_at)->not->toBeNull()
        ->and($import->publication_method)->toBe('manual')
        ->and($import->identity_resolution[0]['method'])->toBe('new')
        ->and(ParkingMunicipal::where('visibility', false)->count())->toBe(3)
        ->and(ParkingMunicipal::where('visibility', true)->sole()->external_id)->toBe('next');
});

it('blocks a snapshot exception when a favorite appears or the delivery becomes stale', function (string $change) {
    config(['dataset-deliveries.automatic_publication.limits.missing_minimum' => 1]);
    [$service, $import, $user] = reviewMunicipalTransition([identityMunicipalRecord('old')], [identityMunicipalRecord('next', 4.90006)]);
    $old = ParkingMunicipal::sole();
    $plan = $service->review($import, preview: true)['snapshot'];
    expect($plan['can_confirm_exception'])->toBeTrue();
    if ($change === 'favorite') {
        Favorite::factory()->for($user)->create(['favoritable_type' => $old->getMorphClass(), 'favoritable_id' => $old->id]);
    } else {
        $this->travel(10)->days();
    }
    $fresh = $service->review($import, preview: true)['snapshot'];
    expect($fresh['can_confirm_exception'])->toBeFalse()->and($fresh['reasons'])->toContain('many_missing');
    foreach ([$plan, $fresh] as $attempt) {
        expect(fn () => $service->decide($import, $user, 'publish_snapshot_exception', 'Verified', $attempt['token']))->toThrow(ValidationException::class);
    }
    expect($old->refresh()->visibility)->toBeTrue()->and($import->refresh()->state)->toBe('pending');
})->with(['favorite', 'stale']);

it('still requires geometry confirmation for a persistent missing snapshot exception', function () {
    [$service, $first, $user] = reviewMunicipalTransition(
        [identityMunicipalRecord('a'), identityMunicipalRecord('b', 4.902)],
        [identityMunicipalRecord('a'), identityMunicipalRecord('b', 4.902)],
    );
    $service->decide($first, $user, 'publish', null, $service->review($first)['token']);
    $this->travel(1)->days();
    $service->intake(json_encode(identityMunicipalDelivery([identityMunicipalRecord('a')]), JSON_THROW_ON_ERROR), $user, true);
    $this->travel(1)->days();
    $service->intake(json_encode(identityMunicipalDelivery([identityMunicipalRecord('a')]), JSON_THROW_ON_ERROR), $user, true);
    // Legacy absences from before automatic hiding still require the snapshot checks.
    ParkingMunicipal::where('external_id', 'b')->update(['visibility' => true, 'missing_since' => null]);
    $this->travel(7)->days();
    $polygon = identityPolygon('new');
    $polygon['geometry']['coordinates'][0] = [[4.91, 52.3], [4.911, 52.301], [4.911, 52.3], [4.91, 52.301], [4.91, 52.3]];
    $import = $service->intake(json_encode(identityMunicipalDelivery([$polygon]), JSON_THROW_ON_ERROR), $user);
    $plan = $service->review($import, preview: true)['snapshot'];
    expect($plan['reasons'])->toBe(['persistent_missing'])->and($plan['can_confirm_exception'])->toBeTrue();
    expect(fn () => $service->decide($import, $user, 'publish_snapshot_exception', 'Checked', $plan['token']))->toThrow(ValidationException::class);
    $service->decide($import, $user, 'publish_snapshot_exception', 'Checked', $plan['token'], true);
    expect($import->refresh()->state)->toBe('published');
});
