<?php

namespace Tests\Feature;

use App\Models\KantorPerwakilan;
use App\Models\PaOrder;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\KantorPerwakilanDemoSeeder;
use Database\Seeders\RegionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegionOfficeHierarchyTest extends TestCase
{
    use RefreshDatabase;

    public function test_region_seeder_includes_all_west_java_cities_and_regencies_idempotently(): void
    {
        $this->seed(RegionSeeder::class);
        $this->seed(RegionSeeder::class);

        $this->assertSame(27, Region::query()->count());
        $this->assertSame(3, KantorPerwakilan::query()->count());
        $this->assertDatabaseHas('regions', ['kabupaten_kota' => 'Kab. Pangandaran']);
        $this->assertDatabaseHas('regions', ['kabupaten_kota' => 'Kota Depok']);
        $this->assertDatabaseHas('regions', ['kabupaten_kota' => 'Kab. Bekasi']);

        $expectedGroups = [
            'KP Bandung' => [
                'Kab. Bandung',
                'Kab. Bandung Barat',
                'Kab. Bogor',
                'Kab. Cianjur',
                'Kab. Karawang',
                'Kab. Purwakarta',
                'Kab. Subang',
                'Kab. Sukabumi',
                'Kota Bandung',
                'Kota Bogor',
                'Kota Cimahi',
                'Kota Sukabumi',
            ],
            'KP Cirebon' => [
                'Kab. Cirebon',
                'Kab. Indramayu',
                'Kab. Kuningan',
                'Kab. Majalengka',
                'Kab. Sumedang',
                'Kota Cirebon',
            ],
            'KP Tasikmalaya' => [
                'Kab. Bekasi',
                'Kab. Ciamis',
                'Kab. Garut',
                'Kab. Pangandaran',
                'Kab. Tasikmalaya',
                'Kota Banjar',
                'Kota Bekasi',
                'Kota Depok',
                'Kota Tasikmalaya',
            ],
        ];

        foreach ($expectedGroups as $kpName => $expectedRegions) {
            $kp = KantorPerwakilan::where('nama', $kpName)->firstOrFail();

            $this->assertSame(
                $expectedRegions,
                Region::where('kantor_perwakilan_id', $kp->id)->orderBy('kabupaten_kota')->pluck('kabupaten_kota')->all()
            );
        }
    }

    public function test_region_seeder_corrects_existing_kp_link_without_changing_region(): void
    {
        $office = KantorPerwakilan::create([
            'nama' => 'KP Karawang',
            'kode' => 'KRG',
        ]);
        $region = Region::create([
            'kabupaten_kota' => 'Kab. Karawang',
            'kantor_perwakilan_id' => $office->id,
        ]);

        $this->seed(RegionSeeder::class);

        $this->assertSame(
            KantorPerwakilan::where('nama', 'KP Bandung')->value('id'),
            $region->fresh()->kantor_perwakilan_id
        );
    }

    public function test_demo_kp_seeder_consolidates_legacy_dummy_offices_and_preserves_pa_links(): void
    {
        $this->seed(RegionSeeder::class);

        $legacyOffices = [
            'DUMMY-BDG' => 'Kab. Bandung',
            'DUMMY-BGR' => 'Kab. Bogor',
            'DUMMY-BKS' => 'Kab. Bekasi',
            'DUMMY-PWK' => 'Kab. Karawang',
            'DUMMY-CRB' => 'Kab. Cirebon',
            'DUMMY-TSM' => 'Kab. Tasikmalaya',
            'DUMMY-SKB' => 'Kab. Cianjur',
        ];
        $legacyPaIds = [];

        foreach ($legacyOffices as $code => $regionName) {
            $office = KantorPerwakilan::create([
                'nama' => 'Dummy '.$code,
                'kode' => $code,
            ]);
            $region = Region::where('kabupaten_kota', $regionName)->firstOrFail();
            $region->update(['kantor_perwakilan_id' => $office->id]);
            $legacyPaIds[] = PaOrder::factory()->create([
                'region_id' => $region->id,
                'kantor_perwakilan_id' => $office->id,
            ])->id;
        }

        $this->seed(KantorPerwakilanDemoSeeder::class);
        $this->seed(KantorPerwakilanDemoSeeder::class);

        $this->assertSame(3, KantorPerwakilan::count());
        $this->assertSame(
            ['KP Bandung', 'KP Cirebon', 'KP Tasikmalaya'],
            KantorPerwakilan::orderBy('nama')->pluck('nama')->all()
        );
        $this->assertSame(0, KantorPerwakilan::where('nama', 'like', '%dummy%')->count());
        $this->assertSame(0, KantorPerwakilan::where('kode', 'like', 'DUMMY-%')->count());
        $this->assertSame(7, PaOrder::whereIn('id', $legacyPaIds)->whereNotNull('kantor_perwakilan_id')->count());
        $this->assertSame(
            KantorPerwakilan::where('kode', 'BDG')->value('id'),
            PaOrder::where('id', $legacyPaIds[1])->value('kantor_perwakilan_id')
        );
        $this->assertSame(
            KantorPerwakilan::where('kode', 'TSM')->value('id'),
            PaOrder::where('id', $legacyPaIds[2])->value('kantor_perwakilan_id')
        );

        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
        $this->actingAs($admin)
            ->getJson(route('admin.map.summary'))
            ->assertOk()
            ->assertJsonPath('clusters.0.name', 'KP Bandung')
            ->assertJsonPath('clusters.1.name', 'KP Cirebon')
            ->assertJsonPath('clusters.2.name', 'KP Tasikmalaya')
            ->assertJsonCount(3, 'clusters');
    }

    public function test_region_stores_kecamatan_kelurahan_within_kp(): void
    {
        $kp = KantorPerwakilan::create([
            'nama' => 'KP Tasikmalaya',
            'kode' => 'TSM',
        ]);

        $region = Region::create([
            'kabupaten_kota' => 'Kota Tasikmalaya',
            'kecamatan' => 'Cipedes',
            'kelurahan' => 'Indihiang',
            'kantor_perwakilan_id' => $kp->id,
        ]);

        $this->assertDatabaseHas('regions', [
            'id' => $region->id,
            'kabupaten_kota' => 'Kota Tasikmalaya',
            'kecamatan' => 'Cipedes',
            'kelurahan' => 'Indihiang',
            'kantor_perwakilan_id' => $kp->id,
        ]);
        $this->assertSame('KP Tasikmalaya', $region->fresh()->kantorPerwakilan->nama);
    }

    public function test_admin_can_assign_kp_to_region(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => 'admin'])->id,
            'is_active' => true,
        ]);
        $tasikmalaya = KantorPerwakilan::create(['nama' => 'KP Tasikmalaya', 'kode' => 'TSM']);

        $this->actingAs($admin)
            ->post(route('admin.regions.store'), [
                'kabupaten_kota' => 'Kab. Garut',
                'kantor_perwakilan_id' => $tasikmalaya->id,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('regions', [
            'kabupaten_kota' => 'Kab. Garut',
            'kantor_perwakilan_id' => $tasikmalaya->id,
        ]);

        $region = Region::where('kabupaten_kota', 'Kab. Garut')->firstOrFail();
        $bandung = KantorPerwakilan::create(['nama' => 'KP Bandung', 'kode' => 'BDG']);

        $this->actingAs($admin)
            ->patch(route('admin.regions.update', $region), [
                'kantor_perwakilan_id' => $bandung->id,
            ])
            ->assertRedirect();

        $this->assertSame($bandung->id, $region->fresh()->kantor_perwakilan_id);

        $this->actingAs($admin)
            ->get(route('admin.regions.index'))
            ->assertOk()
            ->assertSee('Kab. Garut')
            ->assertSee('KP Bandung');
    }
}
