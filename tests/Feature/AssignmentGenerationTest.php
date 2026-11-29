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

    private function makeBatchFile(array $paNumbers): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([['NO PA', 'ID PELANGGAN', 'CATATAN']], null, 'A1');
        $sheet->fromArray(array_map(fn ($number) => [$number], $paNumbers), null, 'A2');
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
            'parent_group' => 'Bandung Raya',
            'kantor_perwakilan_id' => $office->id,
        ]);
        $cimahi = Region::create([
            'kabupaten_kota' => 'Kota Cimahi',
            'parent_group' => 'Bandung Raya',
            'kantor_perwakilan_id' => $office->id,
        ]);
        $garut = Region::create(['kabupaten_kota' => 'Kab. Garut', 'parent_group' => 'Tasikmalaya']);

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

        // Langkah 1: upload batch (2 siap, 1 di luar KP, 1 sudah ditugaskan, 1 tidak ditemukan)
        $this->actingAs($admin)
            ->post(route('admin.assignments.batch-preview'), [
                'kantor_perwakilan_id' => $office->id,
                'pa_file' => $this->makeBatchFile(['PA-BATCH-001', 'PA-BATCH-002', 'PA-BATCH-003', 'PA-BATCH-004', 'PA-BATCH-999']),
            ])
            ->assertRedirect(route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id]))
            ->assertSessionHas('status');

        $this->actingAs($admin)
            ->get(route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id]))
            ->assertOk()
            ->assertSee($officerA->name)
            ->assertSee($officerB->name)
            ->assertSee('PA-BATCH-001')
            ->assertSee('PA-BATCH-002')
            ->assertSee('PA-BATCH-999')
            ->assertSee('Di luar wilayah')
            ->assertSee('Sudah ASSIGNED')
            ->assertSee('Tidak ditemukan');

        // Langkah 2: generate ke 2 petugas yang dipilih
        $this->actingAs($admin)
            ->post(route('admin.assignments.generate'), [
                'kantor_perwakilan_id' => $office->id,
                'officer_ids' => [$officerA->id, $officerB->id],
                'target_per_officer' => 2,
            ])
            ->assertSessionHas('status');

        $this->assertSame(2, PaOrder::query()->where('current_status', PaOrder::STATUS_ASSIGNED)->whereIn('id', [$pa1->id, $pa2->id])->count());
        $this->assertSame(2, \App\Models\Assignment::query()->count());
        $this->assertSame(1, \App\Models\Assignment::query()->where('officer_id', $officerA->id)->count());
        $this->assertSame(1, \App\Models\Assignment::query()->where('officer_id', $officerB->id)->count());
        $this->assertSame(PaOrder::STATUS_UNASSIGNED, PaOrder::where('pa_number', 'PA-BATCH-003')->value('current_status'));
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
                'target_per_officer' => 2,
            ])
            ->assertSessionHasErrors('pa_file');
    }

    public function test_kp_selection_keeps_kp_scope_without_falling_back_to_first_region(): void
    {
        $admin = $this->adminUser();
        $office = KantorPerwakilan::create(['nama' => 'KP Bandung Raya', 'kode' => 'BDG']);

        $bandung = Region::create([
            'kabupaten_kota' => 'Kota Bandung',
            'parent_group' => 'Bandung Raya',
            'kantor_perwakilan_id' => $office->id,
        ]);

        Region::create([
            'kabupaten_kota' => 'Kota Cimahi',
            'parent_group' => 'Bandung Raya',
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
            'parent_group' => 'Bandung',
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
                'target_per_officer' => 2,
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
}
