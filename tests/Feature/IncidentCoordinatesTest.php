<?php

namespace Tests\Feature;

use App\Http\Requests\StoreAlertRequest;
use App\Models\Alert;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IncidentCoordinatesTest extends TestCase
{
    use RefreshDatabase;

    private const PAYLOAD = [
        'facility' => 'MCC MAIN',
        'type' => 'Medical',
        'location' => 'Room 204',
        'details' => 'Help near the stairs.',
    ];

    private const NULL_LOCATION = [
        'latitude' => null,
        'longitude' => null,
        'location_accuracy' => null,
        'location_source' => null,
    ];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
    }

    public function test_legacy_payload_preserves_text_and_authenticated_ownership(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $response = $this->withToken($owner->createToken('mobile')->plainTextToken)
            ->postJson('/api/alerts', self::PAYLOAD + ['user_id' => $other->id]);

        $response->assertCreated()
            ->assertJsonPath('data.user_id', $owner->id)
            ->assertJsonPath('data.status', Alert::STATUS_ACTIVE)
            ->assertJsonPath('data.open', true)
            ->assertJsonStructure(['data' => [
                'id', 'user_id', 'facility', 'type', 'location', 'details', 'status',
                'open', 'acknowledged_at', 'resolved_at', 'response_seconds', 'created_at',
                'latitude', 'longitude', 'location_accuracy', 'location_source',
            ]]);
        foreach (self::PAYLOAD + self::NULL_LOCATION as $field => $value) {
            $response->assertJsonPath("data.$field", $value);
        }
        $this->assertDatabaseHas('alerts', self::PAYLOAD + self::NULL_LOCATION + [
            'user_id' => $owner->id,
        ]);
    }

    #[DataProvider('validLocations')]
    public function test_valid_locations_are_persisted_and_returned(array $coordinates): void
    {
        $owner = User::factory()->create();
        $this->withToken($owner->createToken('mobile')->plainTextToken);

        $response = $this->postJson('/api/alerts', self::PAYLOAD + $coordinates);

        $response->assertCreated();
        foreach ($coordinates + self::NULL_LOCATION as $field => $value) {
            if (is_numeric($value)) {
                $actual = $response->json("data.$field");
                $this->assertTrue(is_int($actual) || is_float($actual));
                $this->assertEqualsWithDelta((float) $value, $actual, 1e-10);
            } else {
                $response->assertJsonPath("data.$field", $value);
            }
        }
        $alert = Alert::findOrFail($response->json('data.id'));
        foreach ($coordinates + self::NULL_LOCATION as $field => $value) {
            if (is_numeric($value)) {
                $this->assertIsFloat($alert->$field);
                $this->assertEqualsWithDelta((float) $value, $alert->$field, 1e-10);
            } else {
                $this->assertSame($value, $alert->$field);
            }
        }
        $this->getJson("/api/alerts/{$alert->id}")
            ->assertOk()
            ->assertJsonPath('data.latitude', $response->json('data.latitude'))
            ->assertJsonPath('data.longitude', $response->json('data.longitude'))
            ->assertJsonPath('data.location_accuracy', $response->json('data.location_accuracy'))
            ->assertJsonPath('data.location_source', $response->json('data.location_source'));
    }

    public static function validLocations(): array
    {
        $gps = ['latitude' => 15.241652673917553, 'longitude' => 120.56758437427484,
            'location_source' => 'gps'];

        return [
            'GPS with accuracy' => [$gps + ['location_accuracy' => 5.5]],
            'GPS accuracy omitted' => [$gps],
            'GPS accuracy null' => [$gps + ['location_accuracy' => null]],
            'manual pin' => [[
                'latitude' => 15.25, 'longitude' => 120.57, 'location_source' => 'manual_pin',
            ]],
            'manual pin accuracy null' => [[
                'latitude' => 15.25, 'longitude' => 120.57, 'location_source' => 'manual_pin',
                'location_accuracy' => null,
            ]],
            'all metadata null' => [self::NULL_LOCATION],
            'zero is not missing' => [[
                'latitude' => 0, 'longitude' => 0, 'location_source' => 'manual_pin',
            ]],
            'lower limits' => [[
                'latitude' => -90, 'longitude' => -180, 'location_source' => 'gps',
            ]],
            'upper limits' => [[
                'latitude' => 90, 'longitude' => 180, 'location_source' => 'gps',
            ]],
            'numeric strings' => [[
                'latitude' => '15.25', 'longitude' => '120.57',
                'location_source' => 'gps', 'location_accuracy' => '4.5',
            ]],
        ];
    }

    #[DataProvider('invalidLocations')]
    public function test_invalid_locations_return_422_without_creating_an_alert(
        array $coordinates, string $field
    ): void {
        $owner = User::factory()->create();

        $response = $this->withToken($owner->createToken('mobile')->plainTextToken)
            ->postJson('/api/alerts', self::PAYLOAD + $coordinates);

        $response->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('alerts', 0);
    }

    public static function invalidLocations(): array
    {
        $gps = ['latitude' => 15.25, 'longitude' => 120.57, 'location_source' => 'gps'];
        $cases = [
            'latitude only' => [['latitude' => 15.25], 'longitude'],
            'longitude only' => [['longitude' => 120.57], 'latitude'],
            'null longitude' => [['longitude' => null] + $gps, 'longitude'],
            'null latitude' => [['latitude' => null] + $gps, 'latitude'],
            'accuracy without coordinates' => [['location_accuracy' => 5], 'location_accuracy'],
            'source without coordinates' => [['location_source' => 'gps'], 'location_source'],
            'metadata with null coordinates' => [[
                'location_source' => 'gps',
                'latitude' => null, 'longitude' => null,
            ], 'location_source'],
            'missing source' => [['latitude' => 15.25, 'longitude' => 120.57], 'location_source'],
            'null source' => [['location_source' => null] + $gps, 'location_source'],
            'invalid source' => [['location_source' => 'verified_gps'] + $gps, 'location_source'],
            'manual pin accuracy' => [[
                'location_source' => 'manual_pin', 'location_accuracy' => 5,
            ] + $gps, 'location_accuracy'],
            'accuracy underflows double precision' => [
                ['location_accuracy' => '1e-999'] + $gps, 'location_accuracy',
            ],
        ];
        foreach (['latitude' => [-90.01, 90.01], 'longitude' => [-180.01, 180.01]] as $field => $values) {
            foreach ($values as $value) {
                $cases["$field out of range $value"] = [[$field => $value] + $gps, $field];
            }
        }
        foreach (['latitude', 'longitude', 'location_accuracy'] as $field) {
            foreach ([
                'NaN' => 'NaN', 'infinity' => 'INF', 'negative infinity' => '-Infinity',
                'overflow' => '1e999', 'true' => true, 'false' => false,
                'array' => [15], 'empty array' => [], 'object' => (object) ['value' => 15],
            ] as $label => $value) {
                $cases["$field $label"] = [[$field => $value] + $gps, $field];
            }
        }
        foreach (['latitude', 'longitude'] as $field) {
            foreach (['1e-999', '-1e-999'] as $value) {
                $cases["$field underflow $value"] = [[$field => $value] + $gps, $field];
            }
        }
        foreach ([0, -1] as $accuracy) {
            $cases["accuracy $accuracy"] = [['location_accuracy' => $accuracy] + $gps, 'location_accuracy'];
        }
        foreach (['boolean' => true, 'array' => ['gps'], 'object' => (object) ['source' => 'gps']] as $label => $source) {
            $cases["source $label"] = [['location_source' => $source] + $gps, 'location_source'];
        }

        return $cases;
    }

    public function test_native_nan_is_rejected_before_numeric_serialization(): void
    {
        // JSON cannot encode NaN; exercise the same request rules without an encoder.
        $input = self::PAYLOAD + [
            'latitude' => NAN, 'longitude' => 120.57, 'location_source' => 'gps',
        ];
        $request = StoreAlertRequest::create('/api/alerts', 'POST', $input);

        $validator = Validator::make($input, $request->rules());

        $this->assertTrue($validator->fails());
        $this->assertSame(['The latitude must be a finite number.'], $validator->errors()->get('latitude'));
    }

    public function test_json_numeric_overflow_returns_422(): void
    {
        $owner = User::factory()->create();

        $response = $this->call('POST', '/api/alerts', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$owner->createToken('overflow')->plainTextToken,
        ], '{"facility":"MCC MAIN","type":"Medical","location":"Room 204",'
            .'"latitude":1e999,"longitude":120.57,"location_source":"gps"}');

        $response->assertUnprocessable()->assertJsonValidationErrors('latitude');
        $this->assertDatabaseCount('alerts', 0);
    }

    public function test_dashboard_exposes_numeric_location_fields_without_changing_existing_fields(): void
    {
        $owner = User::factory()->create();
        $alert = Alert::factory()->create(self::PAYLOAD + [
            'user_id' => $owner->id,
            'latitude' => 15.25, 'longitude' => 120.57,
            'location_accuracy' => 6.5, 'location_source' => 'gps',
        ]);

        $response = $this->actingAs($owner)->getJson('/admin/alerts');

        $response->assertOk()->assertJsonStructure(['data', 'history', 'stats'])
            ->assertJsonPath('data.0.id', $alert->id)
            ->assertJsonPath('data.0.user_id', $owner->id)
            ->assertJsonPath('data.0.status', Alert::STATUS_ACTIVE)
            ->assertJsonPath('data.0.latitude', 15.25)
            ->assertJsonPath('data.0.longitude', 120.57)
            ->assertJsonPath('data.0.location_accuracy', 6.5)
            ->assertJsonPath('data.0.location_source', 'gps');
        foreach (self::PAYLOAD as $field => $value) {
            $response->assertJsonPath("data.0.$field", $value);
        }
    }

    public function test_old_records_expose_null_metadata_in_mobile_and_dashboard_history(): void
    {
        $owner = User::factory()->create();
        $alert = Alert::factory()->resolved()->create(['user_id' => $owner->id]);
        $this->withToken($owner->createToken('mobile')->plainTextToken);

        $mobile = $this->getJson("/api/alerts/{$alert->id}");
        $dashboard = $this->actingAs($owner)->getJson('/admin/alerts');

        $mobile->assertOk();
        $dashboard->assertOk()->assertJsonPath('history.0.id', $alert->id);
        foreach (self::NULL_LOCATION as $field => $value) {
            $mobile->assertJsonPath("data.$field", $value);
            $dashboard->assertJsonPath("data.0.$field", $value)
                ->assertJsonPath("history.0.$field", $value);
        }
    }

    public function test_status_actions_preserve_manual_pin_coordinates(): void
    {
        $owner = User::factory()->create();
        $alert = Alert::factory()->create([
            'user_id' => $owner->id, 'latitude' => 15.25, 'longitude' => 120.57,
            'location_source' => 'manual_pin',
        ]);

        $response = $this->actingAs($owner)
            ->patchJson("/admin/alerts/{$alert->id}/status", ['status' => Alert::STATUS_ACKNOWLEDGED]);

        $response->assertOk()->assertJsonPath('data.status', Alert::STATUS_ACKNOWLEDGED)
            ->assertJsonPath('data.latitude', 15.25)
            ->assertJsonPath('data.longitude', 120.57)
            ->assertJsonPath('data.location_accuracy', null)
            ->assertJsonPath('data.location_source', 'manual_pin');
        $this->assertDatabaseHas('alerts', [
            'id' => $alert->id, 'status' => Alert::STATUS_ACKNOWLEDGED,
            'latitude' => 15.25, 'longitude' => 120.57, 'location_source' => 'manual_pin',
        ]);
    }
}
