<?php

namespace Tests\Feature;

use App\Models\Alert;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IncidentCoordinatesMigrationTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
    }

    public function test_migration_preserves_existing_rows_and_is_reversible(): void
    {
        $this->assertTrue(Schema::hasColumns('alerts', [
            'latitude', 'longitude', 'location_accuracy', 'location_source',
        ]));
        $alert = Alert::factory()->create();
        $old = DB::table('alerts')->where('id', $alert->id)->first();
        $migration = require glob(database_path('migrations/*_add_incident_coordinates_to_alerts_table.php'))[0];
        $migration->down();
        $legacy = DB::table('alerts')->where('id', $alert->id)->first();

        $migration->up();

        $upgraded = DB::table('alerts')->where('id', $alert->id)->first();
        foreach ((array) $legacy as $field => $value) {
            $this->assertSame($value, $upgraded->$field);
        }
        foreach (['latitude', 'longitude', 'location_accuracy', 'location_source'] as $field) {
            $this->assertNull($upgraded->$field);
        }
        $this->assertSame($old->location, $legacy->location);
        $this->assertFalse(property_exists($legacy, 'latitude'));
    }

    #[DataProvider('invalidRows')]
    public function test_database_rejects_invalid_coordinate_insert_without_api_validation(array $location): void
    {
        $attributes = Alert::factory()->create()->getAttributes();
        unset($attributes['id']);
        $this->expectException(QueryException::class);

        DB::table('alerts')->insert(array_replace($attributes, $location));
    }

    #[DataProvider('invalidRows')]
    public function test_database_rejects_invalid_coordinate_update_without_api_validation(array $location): void
    {
        $alert = Alert::factory()->create();
        $this->expectException(QueryException::class);

        DB::table('alerts')->where('id', $alert->id)->update($location);
    }

    public static function invalidRows(): array
    {
        $gps = ['latitude' => 15.25, 'longitude' => 120.57, 'location_source' => 'gps'];

        return [
            'latitude too low' => [['latitude' => -91] + $gps],
            'latitude too high' => [['latitude' => 91] + $gps],
            'longitude too low' => [['longitude' => -181] + $gps],
            'longitude too high' => [['longitude' => 181] + $gps],
            'latitude missing' => [['latitude' => null] + $gps],
            'longitude missing' => [['longitude' => null] + $gps],
            'accuracy alone' => [['location_accuracy' => 5]],
            'source alone' => [['location_source' => 'gps']],
            'zero accuracy' => [['location_accuracy' => 0] + $gps],
            'negative accuracy' => [['location_accuracy' => -1] + $gps],
            'infinite accuracy' => [['location_accuracy' => INF] + $gps],
            'unknown source' => [['location_source' => 'other'] + $gps],
            'manual accuracy' => [['location_source' => 'manual_pin', 'location_accuracy' => 5] + $gps],
            'source missing for pair' => [['location_source' => null] + $gps],
        ];
    }
}
