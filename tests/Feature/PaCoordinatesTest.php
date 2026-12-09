<?php

namespace Tests\Feature;

use App\Models\Officer;
use App\Models\PaOrder;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaCoordinatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_save_manual_coordinates_but_petugas_cannot(): void
    {
        $admin = $this->userWithRole('admin');
        $petugas = $this->userWithRole('petugas');
        $paOrder = PaOrder::factory()->create([
            'latitude' => null,
            'longitude' => null,
            'geocode_status' => null,
        ]);

        $this->actingAs($admin)
            ->patch(route('admin.pa.coordinates', $paOrder), ['latitude' => -6.9, 'longitude' => 107.6])
            ->assertRedirect()
            ->assertSessionHas('status', 'Koordinat pelanggan berhasil disimpan.');

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'latitude' => -6.9,
            'longitude' => 107.6,
            'geocode_status' => PaOrder::GEOCODE_STATUS_OK,
            'geocode_error' => null,
        ]);

        $this->actingAs($petugas)
            ->patch(route('admin.pa.coordinates', $paOrder), ['latitude' => -6.8, 'longitude' => 107.5])
            ->assertForbidden();
    }

    public function test_invalid_manual_coordinates_are_rejected(): void
    {
        $admin = $this->userWithRole('admin');
        $paOrder = PaOrder::factory()->create();

        $this->actingAs($admin)
            ->from(route('admin.pa.show', $paOrder))
            ->patch(route('admin.pa.coordinates', $paOrder), ['latitude' => -91, 'longitude' => 181])
            ->assertRedirect(route('admin.pa.show', $paOrder))
            ->assertSessionHasErrors(['latitude', 'longitude']);
    }

    public function test_petugas_route_uses_customer_coordinates_before_region_fallback(): void
    {
        $petugasRole = Role::firstOrCreate(['name' => 'petugas']);
        $user = User::factory()->create(['role_id' => $petugasRole->id, 'is_active' => true]);
        $officer = Officer::factory()->create(['user_id' => $user->id, 'is_active' => true]);
        $region = Region::create(['kabupaten_kota' => 'Bandung', 'lat' => -6.9, 'lng' => 107.6]);
        $nearPa = PaOrder::factory()->create([
            'pa_number' => 'PA-COORD-NEAR',
            'region_id' => $region->id,
            'latitude' => -6.9001,
            'longitude' => 107.6,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);
        PaOrder::factory()->create([
            'pa_number' => 'PA-COORD-FAR',
            'region_id' => $region->id,
            'latitude' => -6.95,
            'longitude' => 107.6,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);

        $this->actingAs($user)
            ->get(route('petugas.tasks.index', ['lat' => -6.9, 'lng' => 107.6]))
            ->assertOk()
            ->assertViewHas('tasks', fn ($tasks) => $tasks->first()?->is($nearPa));
    }

    private function userWithRole(string $roleName): User
    {
        $role = Role::firstOrCreate(['name' => $roleName]);

        return User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    }
}
