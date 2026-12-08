<?php

namespace Tests\Feature;

use App\Models\KantorPerwakilan;
use App\Models\Officer;
use App\Models\PaOrder;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KantorPerwakilanBlueprintTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_kp_seeder_links_unassigned_west_java_data_idempotently(): void
    {
        $this->seed(\Database\Seeders\RegionSeeder::class);
        $officeRegion = Region::where('kabupaten_kota', 'Kota Bandung')->firstOrFail();
        $role = Role::firstOrCreate(['name' => 'petugas']);
        $user = User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
        $officer = Officer::factory()->create([
            'user_id' => $user->id,
            'region_id' => $officeRegion->id,
            'is_active' => true,
        ]);
        $paOrder = PaOrder::factory()->create([
            'region_id' => $officeRegion->id,
            'current_officer_id' => $officer->id,
        ]);

        $this->seed(\Database\Seeders\KantorPerwakilanDemoSeeder::class);
        $this->seed(\Database\Seeders\KantorPerwakilanDemoSeeder::class);

        $this->assertSame(3, KantorPerwakilan::count());
        $office = KantorPerwakilan::where('kode', 'BDG')->firstOrFail();
        $this->assertSame($office->id, $officeRegion->fresh()->kantor_perwakilan_id);
        $this->assertSame($office->id, $officer->fresh()->kantor_perwakilan_id);
        $this->assertSame($office->id, $paOrder->fresh()->kantor_perwakilan_id);
    }

    public function test_legacy_kp_migration_consolidates_records_used_by_auto_assignment(): void
    {
        $this->seed(\Database\Seeders\RegionSeeder::class);

        $legacyOffices = [
            'DUMMY-BDG' => 'Kab. Bandung',
            'DUMMY-BGR' => 'Kab. Bogor',
            'DUMMY-BKS' => 'Kab. Bekasi',
            'DUMMY-PWK' => 'Kab. Karawang',
            'DUMMY-CRB' => 'Kab. Cirebon',
            'DUMMY-TSM' => 'Kab. Tasikmalaya',
            'DUMMY-SKB' => 'Kab. Cianjur',
        ];
        $paIds = [];

        foreach ($legacyOffices as $code => $regionName) {
            $office = KantorPerwakilan::create([
                'nama' => 'Dummy '.$code,
                'kode' => $code,
            ]);
            $region = Region::where('kabupaten_kota', $regionName)->firstOrFail();
            $region->update(['kantor_perwakilan_id' => $office->id]);
            $paIds[$code] = PaOrder::factory()->create([
                'region_id' => $region->id,
                'kantor_perwakilan_id' => $office->id,
            ])->id;
        }

        $migration = require database_path('migrations/2026_11_19_000001_consolidate_legacy_kantor_perwakilan.php');
        $migration->up();

        $this->assertSame(
            ['KP Bandung', 'KP Cirebon', 'KP Tasikmalaya'],
            KantorPerwakilan::orderBy('nama')->pluck('nama')->all()
        );
        $this->assertSame(
            KantorPerwakilan::where('kode', 'BDG')->value('id'),
            PaOrder::where('id', $paIds['DUMMY-PWK'])->value('kantor_perwakilan_id')
        );
        $this->assertSame(
            KantorPerwakilan::where('kode', 'CRB')->value('id'),
            PaOrder::where('id', $paIds['DUMMY-CRB'])->value('kantor_perwakilan_id')
        );
        $this->assertSame(
            KantorPerwakilan::where('kode', 'TSM')->value('id'),
            PaOrder::where('id', $paIds['DUMMY-BKS'])->value('kantor_perwakilan_id')
        );

        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
        $this->actingAs($admin)
            ->get(route('admin.assignments.index'))
            ->assertOk()
            ->assertSee('KP Bandung')
            ->assertSee('KP Cirebon')
            ->assertSee('KP Tasikmalaya')
            ->assertDontSee('Dummy KP');
    }

    public function test_kantor_perwakilan_is_a_formal_entity_with_region_and_officer_links(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);

        $kantor = KantorPerwakilan::create([
            'nama' => 'Kantor Perwakilan Tasikmalaya',
            'alamat' => 'Jl. Cikurubuk No. 1',
            'latitude' => -7.3274,
            'longitude' => 108.2207,
            'pic_nama' => 'Yuniar',
            'pic_unit' => 'Inventory KP Tasikmalaya',
        ]);

        $region = Region::create([
            'kabupaten_kota' => 'Tasikmalaya',
            'kecamatan' => 'Cipedes',
            'kelurahan' => 'Indihiang',
            'kantor_perwakilan_id' => $kantor->id,
        ]);

        $officer = Officer::factory()->create([
            'name' => 'Petugas Tasikmalaya',
            'kantor_perwakilan_id' => $kantor->id,
            'region_id' => $region->id,
            'is_active' => true,
        ]);

        $this->assertSame($kantor->id, $region->kantorPerwakilan->id);
        $this->assertSame($kantor->id, $officer->kantorPerwakilan->id);
        $this->assertDatabaseHas('kantor_perwakilan', ['nama' => 'Kantor Perwakilan Tasikmalaya']);

        $this->actingAs($admin)
            ->get(route('admin.kantor-perwakilan.index'))
            ->assertOk()
            ->assertSee('Kode KP')
            ->assertSee('TSM');
    }

    public function test_admin_can_edit_kp_address_and_location(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
        $kantor = KantorPerwakilan::create([
            'nama' => 'KP Bandung',
            'kode' => 'BDG',
            'alamat' => 'Alamat lama',
            'latitude' => -6.9175,
            'longitude' => 107.6191,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.kantor-perwakilan.index'))
            ->assertOk()
            ->assertSee('name="alamat"', false)
            ->assertSee('name="latitude"', false)
            ->assertSee('name="longitude"', false);

        $this->actingAs($admin)
            ->patch(route('admin.kantor-perwakilan.update', $kantor), [
                'nama' => 'KP Bandung',
                'kode' => 'BDG',
                'alamat' => 'Jl. Asia Afrika No. 1, Kota Bandung',
                'latitude' => -6.9219,
                'longitude' => 107.6071,
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('kantor_perwakilan', [
            'id' => $kantor->id,
            'alamat' => 'Jl. Asia Afrika No. 1, Kota Bandung',
            'latitude' => -6.9219,
            'longitude' => 107.6071,
        ]);
    }
}
