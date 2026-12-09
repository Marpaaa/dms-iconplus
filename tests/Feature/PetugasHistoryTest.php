<?php

namespace Tests\Feature;

use App\Models\PaOrder;
use App\Models\Officer;
use App\Models\QcRejectReason;
use App\Models\KendalaReason;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PetugasHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_petugas_without_officer_profile_sees_empty_history(): void
    {
        Role::query()->create(['name' => 'petugas']);

        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);

        PaOrder::factory()->create([
            'current_status' => PaOrder::STATUS_DONE,
            'current_officer_id' => null,
            'completed_at' => now(),
        ]);

        $dashboardResponse = $this->actingAs($user)->get(route('petugas.tasks.index'));
        $dashboardResponse->assertOk();
        $dashboardResponse->assertViewHas('tasks', fn ($tasks) => $tasks->isEmpty());
        $dashboardResponse->assertViewHas('workRouteUrl', null);

        $response = $this->actingAs($user)->get(route('petugas.tasks.history'));

        $response->assertOk();
        $response->assertViewHas('history', function ($history) {
            return $history->count() === 0;
        });
    }

    public function test_petugas_dashboard_orders_tasks_by_nearest_route_from_current_location(): void
    {
        Role::query()->create(['name' => 'petugas']);

        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);

        $officer = \App\Models\Officer::factory()->create([
            'user_id' => $user->id,
            'is_active' => true,
        ]);

        $near = Region::create(['kabupaten_kota' => 'Bandung']);
        $mid = Region::create(['kabupaten_kota' => 'Bandung Barat']);
        $far = Region::create(['kabupaten_kota' => 'Cimahi']);

        // Koordinat langsung di PA (regions sudah tidak punya lat/lng).
        $nearestPa = PaOrder::factory()->create([
            'pa_number' => 'PA-ROUTE-NEAR',
            'region_id' => $near->id,
            'latitude' => -6.900,
            'longitude' => 107.620,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);
        $middlePa = PaOrder::factory()->create([
            'pa_number' => 'PA-ROUTE-MID',
            'region_id' => $mid->id,
            'latitude' => -6.900,
            'longitude' => 107.630,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);
        $farthestPa = PaOrder::factory()->create([
            'pa_number' => 'PA-ROUTE-FAR',
            'region_id' => $far->id,
            'latitude' => -6.900,
            'longitude' => 107.600,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);
        $completedPa = PaOrder::factory()->create([
            'pa_number' => 'PA-ROUTE-DONE',
            'region_id' => $near->id,
            'current_status' => PaOrder::STATUS_DONE,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);

        $response = $this->actingAs($user)->get(route('petugas.tasks.index', ['lat' => -6.900, 'lng' => 107.610]));

        $response->assertOk();
        $response->assertViewHas('tasks', function ($tasks) use ($nearestPa, $middlePa, $farthestPa, $completedPa) {
            $numbers = $tasks->pluck('pa_number')->all();

            return $numbers[0] === $nearestPa->pa_number
                && $numbers[1] === $middlePa->pa_number
            && $numbers[2] === $farthestPa->pa_number
            && $numbers[3] === $completedPa->pa_number;
        });
        $response->assertViewHas('routeOrigin', 'lokasi');
        $response->assertViewHas('routeData', function ($routeData) use ($nearestPa, $middlePa, $farthestPa) {
            return $routeData[$nearestPa->id]['order'] === 1
            && $routeData[$middlePa->id]['order'] === 2
            && $routeData[$farthestPa->id]['order'] === 3
            && $routeData[$nearestPa->id]['distance'] === '±1,1 km dari lokasimu'
            && $routeData[$middlePa->id]['distance'] === '±1,1 km dari tugas sebelumnya';
        });
        $response->assertSee('Buka rute lengkap (3 stop)');
        $response->assertSee('waypoints=', false);
    }

    public function test_petugas_dashboard_orders_tasks_as_greedy_route_not_pure_distance_from_origin(): void
    {
        Role::query()->create(['name' => 'petugas']);

        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);

        $officer = \App\Models\Officer::factory()->create([
            'user_id' => $user->id,
            'is_active' => true,
        ]);

        $region = Region::create(['kabupaten_kota' => 'Bandung']);

        // Jarak dari titik awal (0,0): A = 222 km, C = 278 km, B = 401 km,
        // jadi urutan jarak murni adalah A, C, B. Tapi rute greedy
        // berangkat ke A, lalu dari A ke B (334 km) lebih dekat daripada
        // ke C (352 km), jadi urutan rute adalah A, B, C.
        $paA = PaOrder::factory()->create([
            'pa_number' => 'PA-RUTE-A',
            'region_id' => $region->id,
            'latitude' => 2,
            'longitude' => 0,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);
        $paB = PaOrder::factory()->create([
            'pa_number' => 'PA-RUTE-B',
            'region_id' => $region->id,
            'latitude' => 2,
            'longitude' => 3,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);
        $paC = PaOrder::factory()->create([
            'pa_number' => 'PA-RUTE-C',
            'region_id' => $region->id,
            'latitude' => 0,
            'longitude' => 2.5,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);

        $response = $this->actingAs($user)->get(route('petugas.tasks.index', ['lat' => 0, 'lng' => 0]));

        $response->assertOk();
        $response->assertViewHas('routeOrigin', 'lokasi');
        $response->assertViewHas('tasks', function ($tasks) use ($paA, $paB, $paC) {
            return $tasks->pluck('pa_number')->all() === [$paA->pa_number, $paB->pa_number, $paC->pa_number];
        });
        $response->assertViewHas('routeData', function ($routeData) use ($paA, $paB) {
            return $routeData[$paA->id]['order'] === 1
                && str_contains($routeData[$paA->id]['distance'], 'dari lokasimu')
                && $routeData[$paB->id]['order'] === 2
                && str_contains($routeData[$paB->id]['distance'], 'dari tugas sebelumnya');
        });
        $response->assertSee('Diurutkan sebagai rute dari lokasimu');
    }

    public function test_petugas_dashboard_falls_back_to_kantor_kp_as_route_origin_without_location(): void
    {
        Role::query()->create(['name' => 'petugas']);

        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);

        $office = \App\Models\KantorPerwakilan::create([
            'nama' => 'KP Bandung',
            'kode' => 'BDG',
            'latitude' => 0,
            'longitude' => 0,
        ]);
        $officer = \App\Models\Officer::factory()->create([
            'user_id' => $user->id,
            'kantor_perwakilan_id' => $office->id,
            'is_active' => true,
        ]);

        $region = Region::create([
            'kabupaten_kota' => 'Bandung',
            'kantor_perwakilan_id' => $office->id,
        ]);

        // Titik awal = kantor KP (0,0): urutan rute sama seperti dari
        // lokasi (0,0), yaitu A, B, C — bukan jarak murni A, C, B.
        $paA = PaOrder::factory()->create([
            'pa_number' => 'PA-KP-A',
            'region_id' => $region->id,
            'latitude' => 2,
            'longitude' => 0,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);
        $paB = PaOrder::factory()->create([
            'pa_number' => 'PA-KP-B',
            'region_id' => $region->id,
            'latitude' => 2,
            'longitude' => 3,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);
        $paC = PaOrder::factory()->create([
            'pa_number' => 'PA-KP-C',
            'region_id' => $region->id,
            'latitude' => 0,
            'longitude' => 2.5,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);

        // Tanpa query lat/lng: titik awal harus jatuh ke kantor KP.
        $response = $this->actingAs($user)->get(route('petugas.tasks.index'));

        $response->assertOk();
        $response->assertViewHas('routeOrigin', 'kp');
        $response->assertViewHas('tasks', function ($tasks) use ($paA, $paB, $paC) {
            return $tasks->pluck('pa_number')->all() === [$paA->pa_number, $paB->pa_number, $paC->pa_number];
        });
        $response->assertViewHas('routeData', function ($routeData) use ($paA) {
            return str_contains($routeData[$paA->id]['distance'], 'dari KP');
        });
        $response->assertSee('Diurutkan sebagai rute dari kantor KP Bandung');
    }

    public function test_petugas_dashboard_places_task_without_coordinates_last_in_route(): void
    {
        Role::query()->create(['name' => 'petugas']);

        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);

        $officer = \App\Models\Officer::factory()->create([
            'user_id' => $user->id,
            'is_active' => true,
        ]);

        $region = Region::create(['kabupaten_kota' => 'Bandung']);

        $withCoordinates = PaOrder::factory()->create([
            'pa_number' => 'PA-RUTE-KOORD',
            'region_id' => $region->id,
            'latitude' => 2,
            'longitude' => 0,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);
        $withoutCoordinates = PaOrder::factory()->create([
            'pa_number' => 'PA-RUTE-TANPA-KOORD',
            'region_id' => $region->id,
            'latitude' => null,
            'longitude' => null,
            'kantor_perwakilan_id' => null,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);

        $response = $this->actingAs($user)->get(route('petugas.tasks.index', ['lat' => 0, 'lng' => 0]));

        $response->assertOk();
        $response->assertViewHas('tasks', function ($tasks) use ($withCoordinates, $withoutCoordinates) {
            return $tasks->pluck('pa_number')->all() === [$withCoordinates->pa_number, $withoutCoordinates->pa_number];
        });
        $response->assertViewHas('routeData', function ($routeData) use ($withoutCoordinates) {
            return $routeData[$withoutCoordinates->id]['distance'] === 'Tanpa koordinat';
        });
    }

    public function test_petugas_dashboard_includes_active_carry_over_but_not_old_completed_tasks(): void
    {
        Role::query()->create(['name' => 'petugas']);
        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);
        $officer = Officer::factory()->create(['user_id' => $user->id, 'is_active' => true]);
        $yesterday = now()->subDay()->toDateString();

        $carryOverAssigned = PaOrder::factory()->create([
            'pa_number' => 'PA-CARRY-ASSIGNED',
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => $yesterday,
        ]);
        $carryOverProgress = PaOrder::factory()->create([
            'pa_number' => 'PA-CARRY-PROGRESS',
            'current_status' => PaOrder::STATUS_ON_PROGRESS,
            'current_officer_id' => $officer->id,
            'assigned_date' => $yesterday,
        ]);
        PaOrder::factory()->create([
            'pa_number' => 'PA-CARRY-DONE',
            'current_status' => PaOrder::STATUS_DONE,
            'current_officer_id' => $officer->id,
            'assigned_date' => $yesterday,
        ]);

        $this->actingAs($user)
            ->get(route('petugas.tasks.index'))
            ->assertOk()
            ->assertViewHas('tasks', function ($tasks) use ($carryOverAssigned, $carryOverProgress) {
                return $tasks->pluck('id')->all() === [$carryOverAssigned->id, $carryOverProgress->id];
            });
    }

    public function test_qc_rejection_resets_progress_and_returns_pa_to_assigned_officer(): void
    {
        $adminRole = Role::query()->create(['name' => 'admin']);
        $petugasRole = Role::query()->create(['name' => 'petugas']);
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
        $petugas = User::factory()->create(['role_id' => $petugasRole->id, 'is_active' => true]);
        $officer = Officer::factory()->create(['user_id' => $petugas->id, 'is_active' => true]);
        $reason = QcRejectReason::create(['code' => 'qc_rework', 'label' => 'Perlu perbaikan']);
        $paOrder = PaOrder::factory()->create([
            'current_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->subDay()->toDateString(),
            'close_icrm_step' => 'STEP_6',
            'started_at' => now()->subDays(2),
            'completed_at' => now()->subDay(),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.qc.review', $paOrder), [
                'decision' => 'reject',
                'reason_id' => $reason->id,
                'qc_checks' => array_fill_keys(array_keys(PaOrder::blueprintQcChecklist()), true),
            ])
            ->assertRedirect(route('admin.qc.show', $paOrder));

        $paOrder->refresh();
        $this->assertSame(PaOrder::QC_STATUS_REJECTED, $paOrder->current_status);
        $this->assertSame(PaOrder::QC_STATUS_REJECTED, $paOrder->qc_status);
        $this->assertSame($officer->id, $paOrder->current_officer_id);
        $this->assertNull($paOrder->close_icrm_step);
        $this->assertNull($paOrder->started_at);
        $this->assertNull($paOrder->completed_at);

        $this->actingAs($petugas)
            ->get(route('petugas.tasks.index'))
            ->assertOk()
            ->assertSee('Revisi QC')
            ->assertSee('Perlu perbaikan')
            ->assertSee('Kerjakan Revisi')
            ->assertViewHas('tasks', fn ($tasks) => $tasks->contains('id', $paOrder->id));

        $this->actingAs($petugas)
            ->get(route('petugas.tasks.show', $paOrder))
            ->assertOk()
            ->assertSee('Revisi QC')
            ->assertSee('Perlu perbaikan')
            ->assertSee('Mulai Revisi');

        $this->actingAs($petugas)
            ->post(route('petugas.tasks.start', $paOrder))
            ->assertRedirect();

        $this->assertSame(PaOrder::STATUS_ON_PROGRESS, $paOrder->fresh()->current_status);
        $this->assertDatabaseHas('status_logs', [
            'pa_id' => $paOrder->id,
            'from_status' => PaOrder::QC_STATUS_REJECTED,
            'to_status' => PaOrder::STATUS_ON_PROGRESS,
        ]);
    }

    public function test_petugas_dashboard_displays_next_task_navigation_to_google_maps(): void
    {
        Role::query()->create(['name' => 'petugas']);

        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);

        $officer = \App\Models\Officer::factory()->create([
            'user_id' => $user->id,
            'is_active' => true,
        ]);

        $region = Region::create([
            'kabupaten_kota' => 'Bandung',
            'lat' => -6.896,
            'lng' => 107.611,
        ]);

        $paOrder = PaOrder::factory()->create([
            'pa_number' => 'PA-ROUTE-NEXT',
            'region_id' => $region->id,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);

        $response = $this->actingAs($user)->get(route('petugas.tasks.index', ['lat' => -6.900, 'lng' => 107.610]));

        $response->assertOk();
        $response->assertSee('Lanjut ke PA Terdekat');
        $response->assertSee('https://www.google.com/maps/dir/');
        $response->assertSee($paOrder->pa_number);
    }

    public function test_petugas_detail_page_displays_next_task_navigation_button(): void
    {
        Role::query()->create(['name' => 'petugas']);

        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);

        $officer = \App\Models\Officer::factory()->create([
            'user_id' => $user->id,
            'is_active' => true,
        ]);

        $near = Region::create([
            'kabupaten_kota' => 'Bandung',
            'lat' => -6.896,
            'lng' => 107.611,
        ]);
        $far = Region::create([
            'kabupaten_kota' => 'Cimahi',
            'lat' => -6.950,
            'lng' => 107.680,
        ]);

        $currentPa = PaOrder::factory()->create([
            'pa_number' => 'PA-DETAIL-CURRENT',
            'region_id' => $near->id,
            'current_status' => PaOrder::STATUS_ON_PROGRESS,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);
        $nextPa = PaOrder::factory()->create([
            'pa_number' => 'PA-DETAIL-NEXT',
            'region_id' => $far->id,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);

        $response = $this->actingAs($user)->get(route('petugas.tasks.show', $currentPa) . '?lat=-6.900&lng=107.610&accuracy=14.2');

        $response->assertOk();
        $response->assertSee('Lanjut ke PA Terdekat');
        $response->assertSee('Ke Lokasi via Google Maps');
        $response->assertSee('Gunakan lokasi saya');
        $response->assertSee('akurasi ±14 m');
        $response->assertSee('name="lat" value="-6.9"', false);
        $response->assertSee('name="lng" value="107.61"', false);
        $response->assertSee('name="accuracy" value="14.2"', false);
        $response->assertSee(route('petugas.tasks.show', $nextPa));
        $response->assertSee('https://www.google.com/maps/dir/');
    }

    public function test_petugas_navigation_uses_full_address_when_pa_has_no_coordinates(): void
    {
        Role::query()->create(['name' => 'petugas']);
        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);
        $kantor = \App\Models\KantorPerwakilan::create([
            'nama' => 'KP Bandung',
            'kode' => 'BDG',
            'latitude' => -6.9175,
            'longitude' => 107.6191,
        ]);
        $officer = \App\Models\Officer::factory()->create([
            'user_id' => $user->id,
            'kantor_perwakilan_id' => $kantor->id,
            'is_active' => true,
        ]);
        $paOrder = PaOrder::factory()->create([
            'pa_number' => 'PA-TANPA-KOORDINAT',
            'address' => 'Jalan Asia Afrika Nomor 1',
            'wilayah' => 'Kota Bandung',
            'kecamatan' => 'Sumur Bandung',
            'kelurahan' => 'Braga',
            'latitude' => null,
            'longitude' => null,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);

        $response = $this->actingAs($user)->get(route('petugas.tasks.show', $paOrder) . '?lat=-6.9&lng=107.6');

        $destination = urlencode('Jalan Asia Afrika Nomor 1, Braga, Sumur Bandung, Kota Bandung, Indonesia');
        $response->assertOk()
            ->assertSee('Belum ada koordinat — navigasi memakai alamat PA di Google Maps.')
            ->assertSee('destination=' . $destination, false)
            ->assertDontSee('destination=-6.9175,107.6191', false);
    }

    public function test_petugas_navigation_cleans_dirty_address_without_changing_original(): void
    {
        Role::query()->create(['name' => 'petugas']);
        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);
        $officer = \App\Models\Officer::factory()->create([
            'user_id' => $user->id,
            'is_active' => true,
        ]);
        $dirtyAddress = 'REFF_CONTOH AE SALES/SMB KP.CONTOH RT 001 RW 002 DS.SUKAMAJU KEC.CILAKU';
        $paOrder = PaOrder::factory()->create([
            'pa_number' => 'PA-ALAMAT-KOTOR',
            'address' => $dirtyAddress,
            'wilayah' => 'Kabupaten Cianjur',
            'kecamatan' => 'Cilaku',
            'kelurahan' => 'Sukamaju',
            'latitude' => null,
            'longitude' => null,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);

        $response = $this->actingAs($user)->get(route('petugas.tasks.show', $paOrder));

        $destination = urlencode('Kampung Contoh RT 001 RW 002 Desa Sukamaju Kecamatan Cilaku, Kabupaten Cianjur, Indonesia');
        $response->assertOk()
            ->assertSee('Close PA')
            ->assertDontSee('Close ICRM')
            ->assertSee('Ambil Foto')
            ->assertSee('Pilih File')
            ->assertSee('capture="environment"', false)
            ->assertSee('data-camera-open', false)
            ->assertSee('data-camera-modal', false)
            ->assertSee('Jepret Foto')
            ->assertSee($dirtyAddress)
            ->assertSee('query=' . $destination, false)
            ->assertDontSee('query=' . urlencode($dirtyAddress), false);
        $this->assertSame($dirtyAddress, $paOrder->fresh()->address);
    }

    public function test_petugas_cannot_complete_pa_that_belongs_to_another_officer(): void
    {
        Role::query()->create(['name' => 'petugas']);

        $owner = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);

        $otherUser = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);

        \App\Models\Officer::factory()->create([
            'user_id' => $owner->id,
            'is_active' => true,
        ]);

        $otherOfficer = \App\Models\Officer::factory()->create([
            'user_id' => $otherUser->id,
            'is_active' => true,
        ]);

        $paOrder = PaOrder::factory()->create([
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $otherOfficer->id,
            'assigned_date' => now()->toDateString(),
        ]);

        $response = $this->actingAs($owner)->post(route('petugas.tasks.complete', $paOrder), []);

        $response->assertForbidden();
    }

    public function test_petugas_compliance_report_page_shows_daily_summary(): void
    {
        Role::query()->create(['name' => 'petugas']);

        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);

        $officer = \App\Models\Officer::factory()->create([
            'user_id' => $user->id,
            'is_active' => true,
        ]);

        $donePa = PaOrder::factory()->create([
            'current_status' => PaOrder::STATUS_DONE,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);
        $pendingQcPa = PaOrder::factory()->create([
            'current_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);
        $kendalaPa = PaOrder::factory()->create([
            'current_status' => PaOrder::STATUS_KENDALA,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);

        $response = $this->actingAs($user)->get(route('petugas.tasks.report'));

        $response->assertOk();
        $response->assertViewHas('summary', function ($summary) use ($donePa, $pendingQcPa, $kendalaPa) {
            return $summary['total_tasks'] === 3
                && $summary['completed_tasks'] === 2
                && $summary['pending_qc'] === 1
                && $summary['kendala_tasks'] === 1
                && $summary['completion_rate'] === 67;
        });
        $response->assertSee('Laporan Kepatuhan Harian');
        $response->assertSee($donePa->pa_number);
        $response->assertSee($pendingQcPa->pa_number);
        $response->assertSee($kendalaPa->pa_number);
    }

    public function test_petugas_profile_page_is_accessible(): void
    {
        Role::query()->create(['name' => 'petugas']);

        $user = User::factory()->create([
            'name' => 'Petugas Profil',
            'email' => 'profil@idms.test',
            'password' => bcrypt('password'),
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);

        $officer = \App\Models\Officer::factory()->create([
            'user_id' => $user->id,
            'name' => 'Petugas Profil',
            'employee_code' => 'PTG-001',
            'phone' => '081234567890',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)->get(route('petugas.profile'));

        $response->assertOk();
        $response->assertSee('Petugas Profil');
        $response->assertSee('PTG-001');
        $response->assertSee($officer->region?->kabupaten_kota ?? 'Wilayah');
    }

    public function test_petugas_is_redirected_to_their_task_dashboard_after_login(): void
    {
        Role::query()->create(['name' => 'petugas']);

        $user = User::factory()->create([
            'email' => 'petugas@idms.test',
            'password' => bcrypt('password'),
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);

        \App\Models\Officer::factory()->create([
            'user_id' => $user->id,
            'is_active' => true,
        ]);

        $response = $this->withSession(['url.intended' => route('admin.accounts.index')])
            ->from(route('login'))
            ->post(route('login.submit'), [
            'identifier' => 'petugas@idms.test',
            'password' => 'password',
        ]);

        $response->assertRedirect(route('petugas.tasks.index'));
    }

    public function test_authenticated_petugas_reopening_root_or_login_returns_to_tasks(): void
    {
        Role::query()->firstOrCreate(['name' => 'petugas']);
        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);

        \App\Models\Officer::factory()->create([
            'user_id' => $user->id,
            'is_active' => true,
        ]);

        $this->actingAs($user)->get('/')->assertRedirect(route('petugas.tasks.index'));
        $this->get(route('login'))->assertRedirect(route('petugas.tasks.index'));
    }

    public function test_inactive_user_cannot_login(): void
    {
        Role::query()->create(['name' => 'petugas']);

        $user = User::factory()->create([
            'email' => 'inactive@idms.test',
            'password' => bcrypt('password'),
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => false,
        ]);

        $response = $this->from(route('login'))->post(route('login.submit'), [
            'identifier' => $user->email,
            'password' => 'password',
        ]);

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors('identifier');
        $this->assertGuest();
    }

    public function test_login_is_rate_limited_after_five_attempts(): void
    {
        $identifier = 'rate-limit-'.uniqid().'@idms.test';

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->from(route('login'))
                ->post(route('login.submit'), [
                    'identifier' => $identifier,
                    'password' => 'wrong-password',
                ])
                ->assertRedirect(route('login'));
        }

        $this->from(route('login'))
            ->post(route('login.submit'), [
                'identifier' => $identifier,
                'password' => 'wrong-password',
            ])
            ->assertTooManyRequests();
    }

    public function test_petugas_cannot_complete_task_before_close_icrm_checklist(): void
    {
        Storage::fake('public');
        Role::query()->create(['name' => 'petugas']);
        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);
        $officer = \App\Models\Officer::factory()->create([
            'user_id' => $user->id,
            'is_active' => true,
        ]);
        $paOrder = PaOrder::factory()->create([
            'current_status' => PaOrder::STATUS_ON_PROGRESS,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);

        $this->actingAs($user)
            ->from(route('petugas.tasks.show', $paOrder))
            ->post(route('petugas.tasks.complete', $paOrder), [
                'receiver_name' => 'Penerima Test',
            ])
            ->assertRedirect(route('petugas.tasks.show', $paOrder))
            ->assertSessionHasErrors('close_icrm_step');

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'current_status' => PaOrder::STATUS_ON_PROGRESS,
        ]);
        $this->assertDatabaseCount('evidences', 0);
    }

    public function test_petugas_can_record_close_icrm_wizard_progress(): void
    {
        Storage::fake('public');
        Role::query()->create(['name' => 'petugas']);
        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);
        $officer = \App\Models\Officer::factory()->create(['user_id' => $user->id, 'is_active' => true]);
        $paOrder = PaOrder::factory()->create([
            'current_status' => PaOrder::STATUS_ON_PROGRESS,
            'current_officer_id' => $officer->id,
        ]);

        $this->actingAs($user)
            ->get(route('petugas.tasks.show', $paOrder))
            ->assertOk()
            ->assertSee('Langkah 1 dari 6')
            ->assertSee('Foto APD lengkap sebelum bekerja')
            ->assertSee('K3 Safety Final')
            ->assertSee('BA Pengambilan Perangkat');

        $this->actingAs($user)
            ->from(route('petugas.tasks.show', $paOrder))
            ->post(route('petugas.tasks.close-icrm', $paOrder), [
                'step_number' => 1,
                'foto_k3_awal' => UploadedFile::fake()->create('k3-awal.jpg', 10, 'image/jpeg'),
            ])
            ->assertRedirect(route('petugas.tasks.show', $paOrder));

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'close_icrm_step' => 'STEP_1',
            'current_status' => PaOrder::STATUS_ON_PROGRESS,
        ]);
        $this->assertDatabaseHas('evidences', [
            'pa_id' => $paOrder->id,
            'type' => 'k3_awal',
        ]);

        $this->actingAs($user)
            ->from(route('petugas.tasks.show', $paOrder))
            ->post(route('petugas.tasks.close-icrm', $paOrder), ['step_number' => 3])
            ->assertRedirect(route('petugas.tasks.show', $paOrder))
            ->assertSessionHasErrors('step_number');
    }

    public function test_qc_approval_blocked_when_sn_check_fails_after_ont_photos_uploaded(): void
    {
        Storage::fake('public');
        $adminRole = Role::query()->create(['name' => 'admin']);
        $petugasRole = Role::query()->create(['name' => 'petugas']);
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
        $petugas = User::factory()->create(['role_id' => $petugasRole->id, 'is_active' => true]);
        $reason = QcRejectReason::create([
            'code' => 'sn_ont_tidak_terbaca',
            'label' => 'SN ONT tidak terbaca',
        ]);
        $region = \App\Models\Region::create([
            'kabupaten_kota' => 'Bandung',
            'kecamatan' => 'Coblong',
            'kelurahan' => 'Dago',
        ]);
        $officer = \App\Models\Officer::factory()->create(['user_id' => $petugas->id, 'region_id' => $region->id, 'is_active' => true]);
        $paOrder = PaOrder::factory()->create([
            'region_id' => $region->id,
            'current_officer_id' => $officer->id,
            'current_status' => PaOrder::STATUS_ON_PROGRESS,
            'close_icrm_step' => 'STEP_1',
        ]);

        $this->actingAs($petugas)
            ->post(route('petugas.tasks.close-icrm', $paOrder), [
                'step_number' => 2,
                'foto_ont_depan' => UploadedFile::fake()->create('ont-depan.jpg', 10, 'image/jpeg'),
                'foto_ont_belakang_sn' => UploadedFile::fake()->create('ont-sn.jpg', 10, 'image/jpeg'),
                'sn_ont_readable' => '1',
            ])
            ->assertRedirect(route('petugas.tasks.show', $paOrder));

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'serial_number_ont' => null,
        ]);
        $this->assertDatabaseHas('evidences', ['pa_id' => $paOrder->id, 'type' => 'ont_belakang_sn']);

        $paOrder->update([
            'current_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
        ]);

        $this->actingAs($admin)
            ->from(route('admin.qc.show', $paOrder))
            ->followingRedirects()
            ->post(route('admin.qc.review', $paOrder), [
                'decision' => 'approve',
                'reason_id' => $reason->id,
                'qc_checks' => array_merge(
                    array_fill_keys(array_keys(PaOrder::blueprintQcChecklist()), true),
                    ['sn_ont' => '0'],
                ),
            ])
            ->assertOk()
            ->assertSee('Checklist berikut belum lolos')
            ->assertSee('SN ONT terbaca');

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
            'current_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
        ]);
        $this->assertDatabaseMissing('status_logs', [
            'pa_id' => $paOrder->id,
            'to_status' => PaOrder::QC_STATUS_PASSED,
        ]);
    }

    public function test_missing_kwh_requires_note_without_photo(): void
    {
        Storage::fake('public');
        Role::query()->create(['name' => 'petugas']);
        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);
        $officer = \App\Models\Officer::factory()->create(['user_id' => $user->id, 'is_active' => true]);
        $region = \App\Models\Region::create([
            'kabupaten_kota' => 'Bandung',
            'kecamatan' => 'Coblong',
            'kelurahan' => 'Dago',
        ]);
        $paOrder = PaOrder::factory()->create([
            'region_id' => $region->id,
            'id_pln' => 'PLN-TEST-004',
            'current_officer_id' => $officer->id,
            'current_status' => PaOrder::STATUS_ON_PROGRESS,
            'close_icrm_step' => 'STEP_3',
        ]);

        $this->actingAs($user)
            ->from(route('petugas.tasks.show', $paOrder))
            ->post(route('petugas.tasks.close-icrm', $paOrder), [
                'step_number' => 4,
                'id_pln_confirmed' => '1',
                'kwh_status' => 'TIDAK_DITEMUKAN',
            ])
            ->assertRedirect(route('petugas.tasks.show', $paOrder))
            ->assertSessionHasErrors('kwh_note');

        $this->assertDatabaseMissing('pa_orders', [
            'id' => $paOrder->id,
            'close_icrm_step' => 'STEP_4',
        ]);

        $this->actingAs($user)
            ->post(route('petugas.tasks.close-icrm', $paOrder), [
                'step_number' => 4,
                'id_pln_confirmed' => '1',
                'kwh_status' => 'TIDAK_DITEMUKAN',
                'kwh_note' => 'Tidak ditemukan pada lokasi meter.',
            ])
            ->assertRedirect(route('petugas.tasks.show', $paOrder));

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'id_pln_confirmed' => 1,
            'kwh_status' => 'TIDAK_DITEMUKAN',
            'kwh_note' => 'Tidak ditemukan pada lokasi meter.',
            'close_icrm_step' => 'STEP_4',
        ]);
        $this->assertDatabaseMissing('evidences', ['pa_id' => $paOrder->id, 'type' => 'kwh_meter']);
    }

    public function test_cable_step_saves_without_fat_or_splitter(): void
    {
        Storage::fake('public');
        Role::query()->create(['name' => 'petugas']);
        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);
        $officer = \App\Models\Officer::factory()->create(['user_id' => $user->id, 'is_active' => true]);
        $paOrder = PaOrder::factory()->create([
            'current_officer_id' => $officer->id,
            'current_status' => PaOrder::STATUS_ON_PROGRESS,
            'close_icrm_step' => 'STEP_2',
        ]);

        $this->actingAs($user)
            ->post(route('petugas.tasks.close-icrm', $paOrder), [
                'step_number' => 3,
                'kabel_panjang_meter' => '12.5',
                'foto_fat_terdekat' => UploadedFile::fake()->create('kabel.jpg', 10, 'image/jpeg'),
            ])
            ->assertRedirect(route('petugas.tasks.show', $paOrder));

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'kabel_panjang_meter' => '12.50',
            'close_icrm_step' => 'STEP_3',
        ]);
        $this->assertDatabaseHas('evidences', [
            'pa_id' => $paOrder->id,
            'type' => 'fat_terdekat',
        ]);
    }

    public function test_pa_cannot_be_completed_without_signed_pickup_document(): void
    {
        Role::query()->create(['name' => 'petugas']);
        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);
        $officer = \App\Models\Officer::factory()->create(['user_id' => $user->id, 'is_active' => true]);
        $paOrder = PaOrder::factory()->create([
            'current_status' => PaOrder::STATUS_ON_PROGRESS,
            'current_officer_id' => $officer->id,
            'close_icrm_step' => 'STEP_5',
        ]);

        $this->actingAs($user)
            ->from(route('petugas.tasks.show', $paOrder))
            ->post(route('petugas.tasks.complete', $paOrder), ['receiver_name' => 'Penerima Test'])
            ->assertRedirect(route('petugas.tasks.show', $paOrder))
            ->assertSessionHasErrors('ba_pengambilan_perangkat');

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'current_status' => PaOrder::STATUS_ON_PROGRESS,
            'close_icrm_step' => 'STEP_5',
        ]);
    }

    public function test_signed_pickup_document_completes_pa_and_returns_to_task_list_for_manual_next_selection(): void
    {
        Storage::fake('public');
        Role::query()->create(['name' => 'petugas']);
        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);
        $officer = \App\Models\Officer::factory()->create(['user_id' => $user->id, 'is_active' => true]);
        $region = Region::create(['kabupaten_kota' => 'Bandung', 'lat' => -6.9, 'lng' => 107.62]);
        $currentPa = PaOrder::factory()->create([
            'pa_number' => 'PA-CURRENT-ROUTE',
            'region_id' => $region->id,
            'latitude' => -6.9,
            'longitude' => 107.62,
            'current_status' => PaOrder::STATUS_ON_PROGRESS,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
            'close_icrm_step' => 'STEP_5',
        ]);
        $nextPa = PaOrder::factory()->create([
            'pa_number' => 'PA-NEXT-ROUTE',
            'region_id' => $region->id,
            'latitude' => -6.9,
            'longitude' => 107.621,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);
        PaOrder::factory()->create([
            'pa_number' => 'PA-NEAR-ORIGINAL-GPS',
            'region_id' => $region->id,
            'latitude' => -6.9,
            'longitude' => 107.601,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);

        $this->actingAs($user)
            ->from(route('petugas.tasks.show', $currentPa) . '?lat=-6.900&lng=107.610&accuracy=14.2')
            ->post(route('petugas.tasks.complete', $currentPa), [
                'lat' => -6.900,
                'lng' => 107.610,
                'accuracy' => 14.2,
                'receiver_name' => 'Pelanggan Penerima',
                'ba_pengambilan_perangkat' => UploadedFile::fake()->create('ba-pengambilan.pdf', 20, 'application/pdf'),
            ])
            ->assertRedirect(route('petugas.tasks.index') . '?lat=-6.9&lng=107.62');

        $this->assertDatabaseHas('pa_orders', [
            'id' => $currentPa->id,
            'current_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
            'close_icrm_step' => 'STEP_6',
        ]);
        $this->assertDatabaseHas('evidences', [
            'pa_id' => $currentPa->id,
            'type' => 'ba_pengambilan_perangkat',
            'receiver_name' => 'Pelanggan Penerima',
        ]);
    }

    public function test_reporting_kendala_returns_to_task_list_for_manual_next_selection(): void
    {
        Role::query()->create(['name' => 'petugas']);
        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);
        $officer = \App\Models\Officer::factory()->create(['user_id' => $user->id, 'is_active' => true]);
        $reason = KendalaReason::create(['label' => 'Kendala teknis', 'is_active' => true]);
        $region = Region::create(['kabupaten_kota' => 'Bandung', 'lat' => -6.9, 'lng' => 107.62]);
        $blockedPa = PaOrder::factory()->create([
            'pa_number' => 'PA-BLOCKED-ROUTE',
            'region_id' => $region->id,
            'latitude' => -6.9,
            'longitude' => 107.62,
            'current_status' => PaOrder::STATUS_ON_PROGRESS,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);
        $nextPa = PaOrder::factory()->create([
            'pa_number' => 'PA-AFTER-BLOCKED',
            'region_id' => $region->id,
            'latitude' => -6.9,
            'longitude' => 107.621,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);
        PaOrder::factory()->create([
            'pa_number' => 'PA-NEAR-START-POINT',
            'region_id' => $region->id,
            'latitude' => -6.9,
            'longitude' => 107.601,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);

        $this->actingAs($user)
            ->post(route('petugas.tasks.kendala', $blockedPa), [
                'kendala_reason_id' => $reason->id,
                'notes' => 'Akses lokasi terhalang.',
                'lat' => -6.9,
                'lng' => 107.61,
                'accuracy' => 12,
            ])
            ->assertRedirect(route('petugas.tasks.index') . '?lat=-6.9&lng=107.62');

        $this->assertDatabaseHas('pa_orders', [
            'id' => $blockedPa->id,
            'current_status' => PaOrder::STATUS_KENDALA,
        ]);
    }

    public function test_kendala_notes_are_required_only_for_lainnya(): void
    {
        Role::query()->create(['name' => 'petugas']);
        $user = User::factory()->create([
            'role_id' => Role::where('name', 'petugas')->value('id'),
            'is_active' => true,
        ]);
        $officer = \App\Models\Officer::factory()->create(['user_id' => $user->id, 'is_active' => true]);
        $paOrder = PaOrder::factory()->create([
            'current_status' => PaOrder::STATUS_ON_PROGRESS,
            'current_officer_id' => $officer->id,
        ]);
        $reason = KendalaReason::create(['label' => 'Lainnya', 'is_active' => true]);

        $this->actingAs($user)
            ->post(route('petugas.tasks.kendala', $paOrder), [
                'kendala_reason_id' => $reason->id,
            ])
            ->assertSessionHasErrors('notes');

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'current_status' => PaOrder::STATUS_ON_PROGRESS,
        ]);
    }
}
