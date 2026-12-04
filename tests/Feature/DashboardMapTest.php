<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardMapTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_renders_the_incident_map_and_leaflet_assets(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/admin')
            ->assertOk()
            ->assertSee('Live Incident Map')
            ->assertSee('id="incidentMap"', false)
            ->assertSee('id="mapTileStatus"', false)
            ->assertSee('role="status" aria-live="polite" aria-atomic="true"', false)
            ->assertSee('data-tile-url="https://tile.openstreetmap.org/{z}/{x}/{y}.png"', false)
            ->assertSee('id="adminStyles"', false)
            ->assertSee('js/admin.js', false)
            ->assertSee('js/ui-enhancements.js', false)
            ->assertDontSee('href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"', false)
            ->assertDontSee('src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"', false)
            ->assertSee('id="alertsGrid"', false);
    }
}
