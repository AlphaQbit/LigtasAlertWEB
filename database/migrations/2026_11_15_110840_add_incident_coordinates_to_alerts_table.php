<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['pgsql', 'sqlite'], true)) {
            throw new LogicException('Incident coordinate constraints require PostgreSQL or SQLite.');
        }

        Schema::table('alerts', function (Blueprint $table) {
            $table->double('latitude')->nullable();
            $table->double('longitude')->nullable();
            $table->double('location_accuracy')->nullable();
            $table->string('location_source', 20)->nullable();
        });

        $row = $driver === 'sqlite' ? 'NEW.' : '';
        $valid = <<<SQL
            (
                {$row}latitude IS NULL AND {$row}longitude IS NULL
                AND {$row}location_accuracy IS NULL AND {$row}location_source IS NULL
            ) OR (
                {$row}latitude IS NOT NULL AND {$row}longitude IS NOT NULL
                AND {$row}latitude BETWEEN -90 AND 90
                AND {$row}longitude BETWEEN -180 AND 180
                AND {$row}location_source IS NOT NULL
                AND {$row}location_source IN ('gps', 'manual_pin')
                AND (
                    {$row}location_accuracy IS NULL OR (
                        {$row}location_source = 'gps'
                        AND {$row}location_accuracy > 0
                        AND {$row}location_accuracy <= 1.7976931348623157e308
                    )
                )
            )
            SQL;

        if ($driver === 'pgsql') {
            DB::statement("ALTER TABLE alerts ADD CONSTRAINT alerts_location_valid CHECK ({$valid})");
        } else {
            // SQLite cannot add table CHECK constraints without rebuilding existing data.
            foreach (['INSERT', 'UPDATE'] as $event) {
                DB::unprepared('CREATE TRIGGER alerts_location_'.strtolower($event)."
                    BEFORE {$event} ON alerts
                    WHEN NOT ({$valid})
                    BEGIN SELECT RAISE(ABORT, 'Invalid incident coordinates'); END");
            }
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE alerts DROP CONSTRAINT alerts_location_valid');
        } else {
            DB::unprepared('DROP TRIGGER IF EXISTS alerts_location_insert');
            DB::unprepared('DROP TRIGGER IF EXISTS alerts_location_update');
        }

        Schema::table('alerts', function (Blueprint $table) {
            $table->dropColumn(['latitude', 'longitude', 'location_accuracy', 'location_source']);
        });
    }
};
