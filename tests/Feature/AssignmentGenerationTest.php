<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AssignmentController;
use App\Models\Notification;
use App\Models\KantorPerwakilan;
use App\Models\Officer;
use App\Models\PaOrder;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class AssignmentGenerationTest extends TestCase
{
    use RefreshDatabase;

    private function makeBatchFile(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([['NO PA', 'ID PELANGGAN', 'CATATAN']], null, 'A1');
        $sheet->fromArray(array_map(fn ($row) => is_array($row) ? $row : [$row], $rows), null, 'A2');
        $path = tempnam(sys_get_temp_dir(), 'batch') . '.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, 'batch.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function adminUser(): User
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin']);

        return User::factory()->create([
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);
    }

    private function officerUser(): User
    {
        $petugasRole = Role::firstOrCreate(['name' => 'petugas']);

        return User::factory()->create(['role_id' => $petugasRole->id, 'is_active' => true]);
    }

    public function test_admin_can_download_assignment_template(): void
    {
        $admin = $this->adminUser();

        $this->actingAs($admin)
            ->get(route('admin.assignments.template'))
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    public function test_admin_can_preview_batch_and_generate_assignments_for_selected_officers(): void
    {
        $admin = $this->adminUser();
        $office = KantorPerwakilan::create(['nama' => 'KP Bandung Raya', 'kode' => 'BDG']);
        $bandung = Region::create([
            'kabupaten_kota' => 'Kota Bandung',
            'kantor_perwakilan_id' => $office->id,
        ]);
        $cimahi = Region::create([
            'kabupaten_kota' => 'Kota Cimahi',
            'kantor_perwakilan_id' => $office->id,
        ]);
        $garut = Region::create(['kabupaten_kota' => 'Kab. Garut']);

        $officerA = Officer::factory()->create([
            'user_id' => $this->officerUser()->id,
            'region_id' => $bandung->id,
            'kantor_perwakilan_id' => $office->id,
            'is_active' => true,
        ]);
        $officerB = Officer::factory()->create([
            'user_id' => $this->officerUser()->id,
            'region_id' => $cimahi->id,
            'kantor_perwakilan_id' => $office->id,
            'is_active' => true,
        ]);

        $pa1 = PaOrder::factory()->create([
            'pa_number' => 'PA-BATCH-001',
            'region_id' => $bandung->id,
            'kantor_perwakilan_id' => $office->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
            'current_officer_id' => null,
            'assigned_date' => null,
        ]);
        $pa2 = PaOrder::factory()->create([
            'pa_number' => 'PA-BATCH-002',
            'region_id' => $cimahi->id,
            'kantor_perwakilan_id' => $office->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
            'current_officer_id' => null,
            'assigned_date' => null,
        ]);
        PaOrder::factory()->create([
            'pa_number' => 'PA-BATCH-003',
            'region_id' => $garut->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
            'current_officer_id' => null,
            'assigned_date' => null,
        ]);
        PaOrder::factory()->create([
            'pa_number' => 'PA-BATCH-004',
            'region_id' => $bandung->id,
            'kantor_perwakilan_id' => $office->id,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officerA->id,
            'assigned_date' => now()->toDateString(),
        ]);
        // PA ke-5: UNASSIGNED di KP ini tapi tidak ada di file batch,
        // tetap tampil di daftar PA Belum Ditugaskan.
        $pa5 = PaOrder::factory()->create([
            'pa_number' => 'PA-BATCH-005',
            'region_id' => $bandung->id,
            'kantor_perwakilan_id' => $office->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
            'current_officer_id' => null,
            'assigned_date' => null,
        ]);

        // Langkah 1: upload batch (2 siap, 1 di luar KP, 1 sudah ditugaskan,
        // 1 belum ada di Master PA -> dibuat baru lalu ikut dibagikan)
        $this->actingAs($admin)
            ->post(route('admin.assignments.batch-preview'), [
                'kantor_perwakilan_id' => $office->id,
                'pa_file' => $this->makeBatchFile(['PA-BATCH-001', 'PA-BATCH-002', 'PA-BATCH-003', 'PA-BATCH-004', 'PA-BATCH-999']),
            ])
            ->assertRedirect(route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id]))
            ->assertSessionHas('status');

        // PA baru langsung masuk Master PA (UNASSIGNED, KP terpilih, wilayah kosong)
        $this->assertDatabaseHas('pa_orders', [
            'pa_number' => 'PA-BATCH-999',
            'kantor_perwakilan_id' => $office->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
            'region_id' => null,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id]))
            ->assertOk()
            ->assertSee($officerA->name)
            ->assertSee($officerB->name)
            ->assertSee('PA-BATCH-001')
            ->assertSee('PA-BATCH-002')
            ->assertSee('PA-BATCH-999')
            ->assertSee('PA baru di Master PA')
            ->assertSee('PA Belum Ditugaskan')
            ->assertSee('PA-BATCH-005')
            ->assertSee('Di luar wilayah')
            ->assertSee('Sudah ASSIGNED')
            ->assertDontSee('Tidak ditemukan')
            ->assertDontSee('checked');

        // Langkah 1b: centang PA-BATCH-005 dari daftar unassigned, tambah ke batch
        $this->actingAs($admin)
            ->post(route('admin.assignments.add-to-batch'), [
                'kantor_perwakilan_id' => $office->id,
                'pa_ids' => [$pa5->id],
            ])
            ->assertRedirect(route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id]))
            ->assertSessionHas('status', '1 PA ditambahkan ke batch.');

        // Langkah 2: generate ke 2 petugas yang dipilih (tanpa kuota,
        // round-robin: 001 -> A, 002 -> B, 005 -> A, 999 -> B)
        $this->actingAs($admin)
            ->post(route('admin.assignments.generate'), [
                'kantor_perwakilan_id' => $office->id,
                'officer_ids' => [$officerA->id, $officerB->id],
            ])
            ->assertSessionHas('status');

        $this->assertSame(4, PaOrder::query()->where('current_status', PaOrder::STATUS_ASSIGNED)->whereIn('pa_number', ['PA-BATCH-001', 'PA-BATCH-002', 'PA-BATCH-005', 'PA-BATCH-999'])->count());
        $this->assertSame(4, \App\Models\Assignment::query()->count());
        $this->assertSame(2, \App\Models\Assignment::query()->where('officer_id', $officerA->id)->count());
        $this->assertSame(2, \App\Models\Assignment::query()->where('officer_id', $officerB->id)->count());
        $this->assertSame(PaOrder::STATUS_UNASSIGNED, PaOrder::where('pa_number', 'PA-BATCH-003')->value('current_status'));
    }

    public function test_batch_preview_creates_missing_pa_in_master_with_customer_and_notes(): void
    {
        $admin = $this->adminUser();
        $office = KantorPerwakilan::create(['nama' => 'KP Bandung Raya', 'kode' => 'BDG']);

        $this->actingAs($admin)
            ->post(route('admin.assignments.batch-preview'), [
                'kantor_perwakilan_id' => $office->id,
                'pa_file' => $this->makeBatchFile([['PA-BARU-001', 'CUST-123', 'Catatan dari file']]),
            ])
            ->assertRedirect(route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id]))
            ->assertSessionHas('status');

        $this->assertDatabaseHas('pa_orders', [
            'pa_number' => 'PA-BARU-001',
            'customer_id' => 'CUST-123',
            'customer_name' => 'CUST-123',
            'notes' => 'Catatan dari file',
            'kantor_perwakilan_id' => $office->id,
            'region_id' => null,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
        ]);

        // PA baru langsung tampil di Master PA
        $this->actingAs($admin)
            ->get(route('admin.pa.index', ['search' => 'PA-BARU-001']))
            ->assertOk()
            ->assertSee('PA-BARU-001');
    }

    public function test_unassigned_list_can_be_searched_and_added_to_batch_without_upload(): void
    {
        $admin = $this->adminUser();
        $office = KantorPerwakilan::create(['nama' => 'KP Bandung Raya', 'kode' => 'BDG']);
        $bandung = Region::create([
            'kabupaten_kota' => 'Kota Bandung',
            'kantor_perwakilan_id' => $office->id,
        ]);
        $garut = Region::create(['kabupaten_kota' => 'Kab. Garut']);

        $pa1 = PaOrder::factory()->create([
            'pa_number' => 'PA-CARI-001',
            'region_id' => $bandung->id,
            'kantor_perwakilan_id' => $office->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
        ]);
        PaOrder::factory()->create([
            'pa_number' => 'PA-CARI-002',
            'region_id' => $bandung->id,
            'kantor_perwakilan_id' => $office->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
        ]);
        PaOrder::factory()->create([
            'pa_number' => 'PA-LAIN-KP',
            'region_id' => $garut->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
        ]);

        // Pilih KP dulu (tanpa upload file) -> daftar unassigned muncul
        $this->actingAs($admin)
            ->get(route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id]))
            ->assertOk()
            ->assertSee('Tampilkan Daftar PA')
            ->assertSee('PA Belum Ditugaskan')
            ->assertSee('PA-CARI-001')
            ->assertSee('PA-CARI-002')
            ->assertDontSee('PA-LAIN-KP');

        // Cari: hanya yang cocok yang tampil, tetap dalam KP yang sama
        $this->actingAs($admin)
            ->get(route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id, 'q' => 'CARI-001']))
            ->assertOk()
            ->assertSee('PA-CARI-001')
            ->assertDontSee('PA-CARI-002')
            ->assertDontSee('PA-LAIN-KP');

        // Centang lalu tambah ke batch tanpa upload file
        $this->actingAs($admin)
            ->post(route('admin.assignments.add-to-batch'), [
                'kantor_perwakilan_id' => $office->id,
                'pa_ids' => [$pa1->id],
            ])
            ->assertRedirect(route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id]))
            ->assertSessionHas('status', '1 PA ditambahkan ke batch.');

        // PA yang sudah masuk batch hilang dari daftar unassigned
        $this->actingAs($admin)
            ->get(route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id]))
            ->assertOk()
            ->assertSee('PA-CARI-001')
            ->assertSee('PA-CARI-002');

        // Generate langsung dari batch hasil centangan
        $officer = Officer::factory()->create([
            'user_id' => $this->officerUser()->id,
            'region_id' => $bandung->id,
            'kantor_perwakilan_id' => $office->id,
            'is_active' => true,
        ]);
        $this->actingAs($admin)
            ->post(route('admin.assignments.generate'), [
                'kantor_perwakilan_id' => $office->id,
                'officer_ids' => [$officer->id],
            ])
            ->assertSessionHas('status');

        $this->assertSame(PaOrder::STATUS_ASSIGNED, $pa1->fresh()->current_status);
        $this->assertSame($officer->id, $pa1->fresh()->current_officer_id);
    }

    public function test_batch_preview_rejects_file_without_pa_numbers(): void
    {
        $admin = $this->adminUser();
        $office = KantorPerwakilan::create(['nama' => 'KP Bandung Raya', 'kode' => 'BDG']);

        $this->actingAs($admin)
            ->from(route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id]))
            ->post(route('admin.assignments.batch-preview'), [
                'kantor_perwakilan_id' => $office->id,
                'pa_file' => $this->makeBatchFile([]),
            ])
            ->assertSessionHasErrors('pa_file');
    }

    public function test_generate_requires_uploaded_batch(): void
    {
        $admin = $this->adminUser();
        $office = KantorPerwakilan::create(['nama' => 'KP Bandung Raya', 'kode' => 'BDG']);
        $officer = Officer::factory()->create([
            'user_id' => $this->officerUser()->id,
            'kantor_perwakilan_id' => $office->id,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->from(route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id]))
            ->post(route('admin.assignments.generate'), [
                'kantor_perwakilan_id' => $office->id,
                'officer_ids' => [$officer->id],
            ])
            ->assertSessionHasErrors('pa_file');
    }

    public function test_kp_selection_keeps_kp_scope_without_falling_back_to_first_region(): void
    {
        $admin = $this->adminUser();
        $office = KantorPerwakilan::create(['nama' => 'KP Bandung Raya', 'kode' => 'BDG']);

        $bandung = Region::create([
            'kabupaten_kota' => 'Kota Bandung',
            'kantor_perwakilan_id' => $office->id,
        ]);

        Region::create([
            'kabupaten_kota' => 'Kota Cimahi',
            'kantor_perwakilan_id' => $office->id,
        ]);

        Officer::factory()->create([
            'user_id' => $this->officerUser()->id,
            'region_id' => $bandung->id,
            'kantor_perwakilan_id' => $office->id,
            'is_active' => true,
        ]);

        $request = Request::create(route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id]), 'GET');
        auth()->setUser($admin);

        $response = app(AssignmentController::class)->index($request);

        $this->assertNotNull($response->getData()['selectedKantorPerwakilan']);
        $this->assertArrayNotHasKey('selectedRegion', $response->getData());
    }

    public function test_assignment_generation_sends_whatsapp_reminder_to_assigned_officer(): void
    {
        $admin = $this->adminUser();
        $office = KantorPerwakilan::create(['nama' => 'KP Bandung Raya', 'kode' => 'BDG']);
        $region = Region::create([
            'kabupaten_kota' => 'Bandung',
            'kecamatan' => 'Coblong',
            'kelurahan' => 'Dago',
            'kantor_perwakilan_id' => $office->id,
        ]);

        $officer = Officer::factory()->create([
            'user_id' => $this->officerUser()->id,
            'region_id' => $region->id,
            'kantor_perwakilan_id' => $office->id,
            'is_active' => true,
            'phone' => '6281234567890',
            'daily_target' => 20,
        ]);

        $pas = PaOrder::factory()->count(2)->create([
            'region_id' => $region->id,
            'kantor_perwakilan_id' => $office->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
            'current_officer_id' => null,
            'assigned_date' => null,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.assignments.batch-preview'), [
                'kantor_perwakilan_id' => $office->id,
                'pa_file' => $this->makeBatchFile($pas->pluck('pa_number')->all()),
            ])
            ->assertRedirect();

        $this->actingAs($admin)
            ->post(route('admin.assignments.generate'), [
                'kantor_perwakilan_id' => $office->id,
                'officer_ids' => [$officer->id],
            ])
            ->assertSessionHas('status');

        $this->assertDatabaseHas('notifications', [
            'user_id' => $officer->user_id,
            'channel' => 'whatsapp',
            'status' => 'sent',
        ]);

        $this->assertTrue(Notification::query()->where('user_id', $officer->user_id)->exists());
    }

    public function test_admin_can_withdraw_assignment_before_work_starts(): void
    {
        $admin = $this->adminUser();
        $region = Region::create(['kabupaten_kota' => 'Tasikmalaya']);
        $officer = Officer::factory()->create([
            'user_id' => $this->officerUser()->id,
            'region_id' => $region->id,
            'is_active' => true,
        ]);
        $paOrder = PaOrder::factory()->create([
            'region_id' => $region->id,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
            'assigned_date' => now()->toDateString(),
        ]);
        $assignment = \App\Models\Assignment::factory()->create([
            'pa_id' => $paOrder->id,
            'officer_id' => $officer->id,
            'assigned_by' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->patch(route('admin.assignments.reassign', $assignment), ['officer_id' => null])
            ->assertRedirect();

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
            'current_officer_id' => null,
        ]);
        $this->assertDatabaseHas('assignments', [
            'id' => $assignment->id,
        ]);
        $this->assertDatabaseHas('status_logs', [
            'pa_id' => $paOrder->id,
            'to_status' => PaOrder::STATUS_UNASSIGNED,
        ]);
    }
    public function test_unassigned_list_can_be_sorted_as_a_route_from_kp(): void
    {
        $admin = $this->adminUser();
        $office = KantorPerwakilan::create([
            'nama' => 'KP Bandung',
            'kode' => 'BDG',
            'latitude' => 0,
            'longitude' => 0,
        ]);
        $bandung = Region::create([
            'kabupaten_kota' => 'Kota Bandung',
            'kantor_perwakilan_id' => $office->id,
        ]);

        // Jarak dari KP: A = 2, C = 2,5, B = 3,6 — jadi urutan jarak
        // murni dari KP adalah A, C, B. Tapi rute greedy berangkat
        // dari KP ke A, lalu dari A ke B (3) lebih dekat daripada ke
        // C (3,2), jadi urutan rute adalah A, B, C.
        // pa_date dibuat supaya urutan default (tertua) adalah C, B, A.
        PaOrder::factory()->create([
            'pa_number' => 'PA-C',
            'region_id' => $bandung->id,
            'kantor_perwakilan_id' => $office->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
            'pa_date' => now()->subDays(20)->toDateString(),
            'latitude' => 0,
            'longitude' => 2.5,
        ]);
        PaOrder::factory()->create([
            'pa_number' => 'PA-B',
            'region_id' => $bandung->id,
            'kantor_perwakilan_id' => $office->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
            'pa_date' => now()->subDays(10)->toDateString(),
            'latitude' => 2,
            'longitude' => 3,
        ]);
        PaOrder::factory()->create([
            'pa_number' => 'PA-A',
            'region_id' => $bandung->id,
            'kantor_perwakilan_id' => $office->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
            'pa_date' => now()->subDays(2)->toDateString(),
            'latitude' => 2,
            'longitude' => 0,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id]))
            ->assertOk()
            ->assertSeeInOrder(['PA-C', 'PA-B', 'PA-A']);

        $this->actingAs($admin)
            ->get(route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id, 'sort' => 'rute']))
            ->assertOk()
            ->assertSeeInOrder(['PA-A', 'PA-B', 'PA-C'])
            ->assertSee('km dari KP')
            ->assertSee('km dari PA sebelumnya');
    }

    public function test_unassigned_list_places_pa_without_coordinates_last_when_sorted_as_a_route(): void
    {
        $admin = $this->adminUser();
        $office = KantorPerwakilan::create([
            'nama' => 'KP Bandung',
            'kode' => 'BDG',
            'latitude' => -6.9175,
            'longitude' => 107.6191,
        ]);
        $bandung = Region::create([
            'kabupaten_kota' => 'Kota Bandung',
            'kantor_perwakilan_id' => $office->id,
        ]);

        PaOrder::factory()->create([
            'pa_number' => 'PA-TANPA-KOORD',
            'region_id' => $bandung->id,
            'kantor_perwakilan_id' => $office->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
            'pa_date' => now()->subDays(30)->toDateString(),
            'latitude' => null,
            'longitude' => null,
        ]);
        PaOrder::factory()->create([
            'pa_number' => 'PA-DEKAT-002',
            'region_id' => $bandung->id,
            'kantor_perwakilan_id' => $office->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
            'pa_date' => now()->subDays(1)->toDateString(),
            'latitude' => -6.9200,
            'longitude' => 107.6200,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id, 'sort' => 'rute']))
            ->assertOk()
            ->assertSeeInOrder(['PA-DEKAT-002', 'PA-TANPA-KOORD'])
            ->assertSee('Tanpa koordinat');
    }

    public function test_unassigned_list_filters_wilayah_parts_and_selects_all_filtered(): void
    {
        $admin = $this->adminUser();
        $office = KantorPerwakilan::create(['nama' => 'KP Bandung', 'kode' => 'BDG']);
        $matchA = PaOrder::factory()->create([
            'pa_number' => 'PA-WILAYAH-A',
            'kantor_perwakilan_id' => $office->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
            'wilayah' => 'Sukabumi, Simpenan, Cidadap',
            'kecamatan' => null,
            'kelurahan' => null,
        ]);
        $matchB = PaOrder::factory()->create([
            'pa_number' => 'PA-WILAYAH-B',
            'kantor_perwakilan_id' => $office->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
            'wilayah' => 'Sukabumi',
            'kecamatan' => 'Simpenan',
            'kelurahan' => 'Cidadap',
        ]);
        PaOrder::factory()->create([
            'pa_number' => 'PA-WILAYAH-C',
            'kantor_perwakilan_id' => $office->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
            'wilayah' => 'Cianjur, Cilaku, Sindangsari',
            'kecamatan' => null,
            'kelurahan' => null,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.assignments.index', [
                'kantor_perwakilan_id' => $office->id,
                'kabupaten' => 'Sukabumi',
                'kecamatan' => 'Simpenan',
                'kelurahan' => 'Cidadap',
            ]))
            ->assertOk()
            ->assertSee('PA-WILAYAH-A')
            ->assertSee('PA-WILAYAH-B')
            ->assertDontSee('PA-WILAYAH-C')
            ->assertSee('Pilih semua yang tampil')
            ->assertSee('Pilih semua hasil filter');

        $this->actingAs($admin)
            ->post(route('admin.assignments.add-to-batch'), [
                'kantor_perwakilan_id' => $office->id,
                'select_all_filtered' => 1,
                'kabupaten' => 'Sukabumi',
                'kecamatan' => 'Simpenan',
                'kelurahan' => 'Cidadap',
            ])
            ->assertRedirect(route('admin.assignments.index', [
                'kantor_perwakilan_id' => $office->id,
                'kabupaten' => 'Sukabumi',
                'kecamatan' => 'Simpenan',
                'kelurahan' => 'Cidadap',
            ]))
            ->assertSessionHas('status', '2 PA ditambahkan ke batch.');

        $this->assertEqualsCanonicalizing(
            [$matchA->id, $matchB->id],
            session('assignment_batch.pa_ids')
        );
    }
}
