<?php

use App\Enums\UserRole;
use App\Jobs\ProcessDatasetDelivery;
use App\Models\Country;
use App\Models\DatasetDelivery;
use App\Models\DatasetImport;
use App\Models\DatasetSource;
use App\Models\Municipality;
use App\Models\ParkingOffstreet;
use App\Models\User;
use App\Services\DatasetDeliveryService;
use App\Services\DatasetDeliveryStorage;
use App\Services\OffstreetImportService;
use App\Services\OffstreetObservationService;
use App\Services\ParkingDiscovery;
use App\Services\SourceRegistrar;
use App\Support\GeoBounds;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function duesseldorfObject(string $json): Result
{
    return new Result(['Body' => Utils::streamFor($json), 'ContentLength' => strlen($json), 'Metadata' => ['sha256' => hash('sha256', $json)]]);
}

beforeEach(function () {
    $json = file_get_contents(base_path('tests/Fixtures/duesseldorf/catalog.json'));
    $this->catalog = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    $this->travelTo(CarbonImmutable::parse($this->catalog['retrieved_at'])->addSecond());
    $this->artisan('nipkaart:sync-geographic-reference')->assertSuccessful();
    $this->admin = User::factory()->create();
    $this->admin->assignRole(UserRole::ADMIN);
    Queue::fake([ProcessDatasetDelivery::class]);
    Notification::fake();
    config(['dataset-deliveries.enabled' => true, 'filesystems.disks.dataset-deliveries.bucket' => 'nrw-test']);
    $this->handler = new MockHandler;
    $client = new S3Client(['version' => 'latest', 'region' => 'auto', 'credentials' => ['key' => 'test', 'secret' => 'test'], 'handler' => $this->handler, 'retries' => 0]);
    app()->instance(DatasetDeliveryStorage::class, new DatasetDeliveryStorage($client));

    $prefix = 'offstreet/de-duesseldorf-garages/';
    $key = $prefix.$this->catalog['delivery_id'].'.json';
    $this->handler->append(new Result(['IsTruncated' => false]));
    $this->handler->append(new Result(['CommonPrefixes' => [['Prefix' => $prefix]], 'IsTruncated' => false]));
    $this->handler->append(new Result(['Contents' => [['Key' => $key, 'ETag' => '"catalog"', 'LastModified' => $this->catalog['retrieved_at']]], 'IsTruncated' => false]));
    $this->handler->append(duesseldorfObject($json));
    $this->handler->append(new Result(['IsTruncated' => false]));
    app(DatasetDeliveryService::class)->discover();
    $this->source = DatasetSource::sole();
    $this->service = app(OffstreetImportService::class);
});

function approveDuesseldorf(DatasetSource $source, User $admin, MockHandler $handler): DatasetImport
{
    app(SourceRegistrar::class)->approve($source, $admin, 'Local Düsseldorf trial');
    $handler->append(duesseldorfObject(file_get_contents(base_path('tests/Fixtures/duesseldorf/catalog.json'))));
    app(DatasetDeliveryService::class)->process(DatasetDelivery::sole()->id);

    return DatasetImport::sole();
}

function publishDuesseldorf(DatasetImport $import, User $admin): void
{
    $service = app(OffstreetImportService::class);
    $service->decide($import, $admin, 'publish', null, $service->review($import)['token']);
}

it('requires explicit Düsseldorf source approval and a separate catalog review before publishing', function () {
    $province = Country::where('code', 'DE')->sole()->provinces()->where('geocode', 'DE-NW')->sole();
    expect($province->name)->toBe('Nordrhein-Westfalen');
    expect($this->source)->approval_state->toBe('pending')->registration_error->toBeNull()
        ->licence->toBe('DL-DE-BY-2.0')->bounds->toEqual($this->catalog['source']['bounds'])
        ->attribution->toBe($this->catalog['source']['attribution']);
    Queue::assertNothingPushed();
    expect(fn () => app(SourceRegistrar::class)->approve($this->source, User::factory()->create(), null))->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('dataset_imports', 0);
    $import = approveDuesseldorf($this->source, $this->admin, $this->handler);
    $city = Municipality::sole();
    expect($city)->province_id->toBe($province->id)->code_scheme->toBe('de-ags')->code->toBe('05111000')->name->toBe('Düsseldorf');
    expect($this->service->review($import)['counts'])->toMatchArray(['new' => 31, 'conflict' => 0]);
    $this->assertDatabaseCount('parking_offstreet_spaces', 0);
    publishDuesseldorf($import, $this->admin);
    expect(app(ParkingDiscovery::class)->inViewport(new GeoBounds(...$this->source->bounds)))->toHaveCount(31);
    $this->assertDatabaseCount('parking_municipal_spaces', 0);
    $this->assertDatabaseCount('parking_spaces', 0);

    $this->artisan('nipkaart:sync-geographic-reference')->assertSuccessful();
    $changed = [...$this->catalog, 'delivery_id' => (string) Str::uuid(), 'retrieved_at' => now()->toISOString()];
    $changed['source']['attribution'] .= ' (revised)';
    $delivery = DatasetDelivery::factory()->create(['bucket' => 'nrw-test', 'dataset_source_id' => $this->source->id, 'object_key' => 'offstreet/de-duesseldorf-garages/'.$changed['delivery_id'].'.json']);
    $this->handler->append(duesseldorfObject(json_encode($changed, JSON_THROW_ON_ERROR)));
    app(DatasetDeliveryService::class)->process($delivery->id);
    expect($this->source->fresh())->approval_state->toBe('pending')->attribution->toBe($this->catalog['source']['attribution']);
    $this->assertDatabaseCount('dataset_imports', 1);
    app(SourceRegistrar::class)->approve($this->source, $this->admin, 'Reviewed attribution');
    expect($this->source->fresh())->municipality_id->toBe($city->id)->attribution->toBe($changed['source']['attribution']);
    expect(Municipality::sole()->id)->toBe($city->id);
});

it('rejects partial or out-of-bounds Düsseldorf snapshots before staging', function () {
    approveDuesseldorf($this->source, $this->admin, $this->handler);
    $catalog = [...$this->catalog, 'delivery_id' => (string) Str::uuid(), 'retrieved_at' => now()->toISOString()];
    $outside = $catalog;
    $outside['records'][0]['geometry']['coordinates'] = [6.65, 51.22];
    foreach ([[...$catalog, 'complete' => false], [...$catalog, 'records' => array_slice($catalog['records'], 1)], $outside] as $invalid) {
        expect(fn () => $this->service->intake(json_encode($invalid, JSON_THROW_ON_ERROR), $this->admin))->toThrow(ValidationException::class);
    }
    $this->assertDatabaseCount('dataset_imports', 1);
    $this->assertDatabaseCount('parking_offstreet_spaces', 0);
});

it('preserves Düsseldorf UUIDs on replay, missing rows and ID rotation and blocks uncertain matches', function () {
    publishDuesseldorf(approveDuesseldorf($this->source, $this->admin, $this->handler), $this->admin);
    $ids = ParkingOffstreet::pluck('id', 'external_id')->all();
    $stage = function (array $records): DatasetImport {
        $this->travel(1)->minute();
        $catalog = [...$this->catalog, 'records' => $records, 'source_count' => count($records), 'delivery_id' => (string) Str::uuid(), 'retrieved_at' => now()->toISOString()];

        return $this->service->intake(json_encode($catalog, JSON_THROW_ON_ERROR), $this->admin);
    };
    $records = $this->catalog['records'];
    $repeat = $stage($records);
    expect($this->service->review($repeat)['counts']['unchanged'])->toBe(31);
    publishDuesseldorf($repeat, $this->admin);
    expect(ParkingOffstreet::pluck('id', 'external_id')->all())->toEqual($ids);

    $heerdt = ParkingOffstreet::findOrFail($ids['103[Heerdt]']);
    $missing = $stage(array_slice($records, 1));
    expect($this->service->review($missing)['counts']['missing'])->toBe(1);
    publishDuesseldorf($missing, $this->admin);
    expect($heerdt->fresh()->missing_since)->not->toBeNull();

    $records[0]['external_id'] = 'replacement[Heerdt]';
    publishDuesseldorf($stage($records), $this->admin);
    expect($heerdt->fresh())->missing_since->toBeNull()->source_record->external_id->toBe('replacement[Heerdt]');
    $records[0]['external_id'] = 'unknown';
    $records[0]['name'] = $records[0]['source_name'] = 'Different operator';
    $ambiguous = $stage($records);
    expect($this->service->review($ambiguous)['counts']['conflict'])->toBe(1);
    expect(fn () => publishDuesseldorf($ambiguous, $this->admin))->toThrow(ValidationException::class);
    $this->assertDatabaseCount('parking_offstreet_spaces', 31);
});

function ingestDuesseldorf(MockHandler $handler, array $data): array
{
    $key = 'offstreet-observations/de-duesseldorf-garages/'.CarbonImmutable::parse($data['fetched_at'])->format('Ymd\THis\Z').'-'.$data['delivery_id'].'.json';
    $handler->append(new Result(['Contents' => [['Key' => $key, 'ETag' => '"measurement"']], 'IsTruncated' => false]));
    $handler->append(duesseldorfObject(json_encode($data, JSON_THROW_ON_ERROR)));

    return app(OffstreetObservationService::class)->ingest()['de-duesseldorf-garages'];
}

it('keeps the original Düsseldorf measurement clock and hides closed and stale free counts', function () {
    publishDuesseldorf(approveDuesseldorf($this->source, $this->admin, $this->handler), $this->admin);
    $data = json_decode(file_get_contents(base_path('tests/Fixtures/duesseldorf/observations.json')), true, flags: JSON_THROW_ON_ERROR);
    expect($data['identity_records'])->toBe($this->catalog['records']);
    expect(ingestDuesseldorf($this->handler, $data))->toBe(['applied' => 31, 'unknown' => 0]);

    $garage = ParkingOffstreet::where('external_id', '10[PH 10 - Bleichstraße]')->sole();
    expect($garage->publicOccupancy())->toMatchArray(['availability' => 'current', 'free_space' => 0]);
    $next = function (array $payload): array {
        $this->travel(1)->second();

        return ingestDuesseldorf($this->handler, [...$payload, 'delivery_id' => (string) Str::uuid(), 'fetched_at' => now()->toISOString()]);
    };
    expect($next($data)['applied'])->toBe(0);
    $index = collect($data['records'])->search(fn (array $row) => $row['external_id'] === $garage->external_id);
    $clock = CarbonImmutable::parse($data['records'][$index]['observed_at']);
    expect($garage->observed_at)->toEqual($clock);
    $data['records'][$index]['observed_at'] = $clock->subMillisecond()->toISOString();
    $data['records'][$index]['available'] = 100;
    expect($next($data)['applied'])->toBe(0);
    $clock = $clock->addMillisecond();
    $data['records'][$index]['observed_at'] = $clock->toISOString();
    $data['records'][$index]['available'] = 1;
    expect($next($data)['applied'])->toBe(1);
    $this->travelTo($clock->addMinutes(10));
    expect($garage->fresh()->publicOccupancy())->toMatchArray(['availability' => 'current', 'free_space' => 1]);
    $this->travel(1)->second();
    expect($garage->fresh()->publicOccupancy())->toMatchArray(['availability' => 'stale', 'free_space' => null]);
    $data['records'][$index]['observed_at'] = now()->toISOString();
    $data['records'][$index]['status'] = 'closed';
    expect($next($data)['applied'])->toBe(1);
    expect($garage->fresh()->publicOccupancy())->toMatchArray(['availability' => 'closed', 'free_space' => null]);
    $this->assertDatabaseCount('parking_municipal_spaces', 0);
    $this->assertDatabaseCount('parking_spaces', 0);
});
