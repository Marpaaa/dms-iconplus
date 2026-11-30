<?php

namespace Tests\Feature;

use App\Models\PaOrder;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class PaMasterTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_filter_pa_master_and_view_detail(): void
    {
        $admin = $this->userWithRole('admin');
        $region = Region::create([
            'kabupaten_kota' => 'Bandung',
            'kecamatan' => 'Coblong',
            'kelurahan' => 'Dago',
        ]);
        $paOrder = PaOrder::factory()->create([
            'pa_number' => 'PA-FILTER-001',
            'customer_name' => 'Pelanggan Filter',
            'region_id' => $region->id,
            'current_status' => PaOrder::STATUS_ASSIGNED,
        ]);
        PaOrder::factory()->create([
            'pa_number' => 'PA-OTHER-001',
            'region_id' => $region->id,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.pa.index', ['search' => 'PA-FILTER-001']))
            ->assertOk()
            ->assertSee('PA-FILTER-001')
            ->assertDontSee('PA-OTHER-001');

        $this->actingAs($admin)
            ->get(route('admin.pa.show', $paOrder))
            ->assertOk()
            ->assertSee('Pelanggan Filter')
            ->assertSee('ASSIGNED');
    }

    private function makeImportFile(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([['NO PA', 'ID PELANGGAN', 'WILAYAH', 'CATATAN']], null, 'A1');
        $sheet->fromArray($rows, null, 'A2');
        $path = tempnam(sys_get_temp_dir(), 'import-pa') . '.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, 'import-pa.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public function test_pa_master_shows_excel_export_upload_and_manual_form(): void
    {
        $admin = $this->userWithRole('admin');

        $this->actingAs($admin)
            ->get(route('admin.pa.index'))
            ->assertOk()
            ->assertSee('Export Excel')
            ->assertSee('Upload Excel')
            ->assertSee('Unduh Template Excel')
            ->assertSee('Tambah PA Manual');
    }

    public function test_admin_can_download_pa_import_template(): void
    {
        $admin = $this->userWithRole('admin');

        $this->actingAs($admin)
            ->get(route('admin.pa.template'))
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    public function test_admin_can_import_pa_from_excel(): void
    {
        $admin = $this->userWithRole('admin');
        $region = Region::create(['kabupaten_kota' => 'Kota Bandung']);
        PaOrder::factory()->create(['pa_number' => 'PA-IMP-ADA']);

        $this->actingAs($admin)
            ->post(route('admin.pa.import'), [
                'pa_file' => $this->makeImportFile([
                    ['PA-IMP-001', 'CUST-001', 'Kota Bandung', 'Catatan import'],
                    ['PA-IMP-ADA', 'CUST-002', 'Kota Bandung', ''],
                    ['PA-IMP-002', 'CUST-003', 'Kota Tidak Ada', ''],
                    ['PA-IMP-003', '', '', ''],
                ]),
            ])
            ->assertRedirect()
            ->assertSessionHas('status', '2 PA baru masuk Master Data PA. 2 dilewati.');

        $this->assertDatabaseHas('pa_orders', [
            'pa_number' => 'PA-IMP-001',
            'customer_id' => 'CUST-001',
            'region_id' => $region->id,
            'notes' => 'Catatan import',
            'current_status' => PaOrder::STATUS_UNASSIGNED,
        ]);
        $this->assertDatabaseHas('pa_orders', [
            'pa_number' => 'PA-IMP-003',
            'customer_id' => null,
            'region_id' => null,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
        ]);
        $this->assertSame(1, PaOrder::query()->where('pa_number', 'PA-IMP-ADA')->count());
        $this->assertFalse(PaOrder::query()->where('pa_number', 'PA-IMP-002')->exists());
    }

    public function test_admin_can_add_pa_manually(): void
    {
        $admin = $this->userWithRole('admin');
        $region = Region::create(['kabupaten_kota' => 'Kota Bandung']);

        $this->actingAs($admin)
            ->post(route('admin.pa.store'), [
                'pa_number' => 'PA-MANUAL-001',
                'customer_id' => 'CUST-MANUAL',
                'region_id' => $region->id,
                'pa_date' => now()->toDateString(),
                'notes' => 'Input manual',
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'PA PA-MANUAL-001 berhasil ditambahkan ke Master Data PA.');

        $this->assertDatabaseHas('pa_orders', [
            'pa_number' => 'PA-MANUAL-001',
            'customer_id' => 'CUST-MANUAL',
            'region_id' => $region->id,
            'notes' => 'Input manual',
            'current_status' => PaOrder::STATUS_UNASSIGNED,
        ]);
    }

    public function test_manual_pa_with_phone_address_and_kecamatan(): void
    {
        $admin = $this->userWithRole('admin');
        $kp = \App\Models\KantorPerwakilan::create([
            'kode' => 'TSM',
            'nama' => 'KP Tasikmalaya',
        ]);
        $region = Region::create([
            'kabupaten_kota' => 'Kab. Garut',
            'kantor_perwakilan_id' => $kp->id,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.pa.store'), [
                'pa_number' => 'PA-LENGKAP-001',
                'customer_id' => 'CUST-LENGKAP',
                'contact_phone' => '081234567890',
                'address' => 'Jl. Merdeka No. 1',
                'region_id' => $region->id,
                'kecamatan' => 'Garut Kota',
                'kelurahan' => 'Sukagalih',
                'pa_date' => now()->toDateString(),
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'PA PA-LENGKAP-001 berhasil ditambahkan ke Master Data PA.');

        $child = Region::query()
            ->where('kabupaten_kota', 'Kab. Garut')
            ->where('kecamatan', 'Garut Kota')
            ->where('kelurahan', 'Sukagalih')
            ->first();
        $this->assertNotNull($child);
        $this->assertSame($kp->id, $child->kantor_perwakilan_id);

        $this->assertDatabaseHas('pa_orders', [
            'pa_number' => 'PA-LENGKAP-001',
            'contact_phone' => '081234567890',
            'address' => 'Jl. Merdeka No. 1',
            'region_id' => $child->id,
            'kantor_perwakilan_id' => $kp->id,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
        ]);
    }

    public function test_manual_pa_kecamatan_requires_wilayah(): void
    {
        $admin = $this->userWithRole('admin');

        $this->actingAs($admin)
            ->from(route('admin.pa.index'))
            ->post(route('admin.pa.store'), [
                'pa_number' => 'PA-TANPA-WILAYAH',
                'kecamatan' => 'Garut Kota',
                'pa_date' => now()->toDateString(),
            ])
            ->assertSessionHasErrors('region_id');
    }
    public function test_manual_pa_requires_unique_pa_number(): void
    {
        $admin = $this->userWithRole('admin');
        PaOrder::factory()->create(['pa_number' => 'PA-DUPLIKAT']);

        $this->actingAs($admin)
            ->from(route('admin.pa.index'))
            ->post(route('admin.pa.store'), [
                'pa_number' => 'PA-DUPLIKAT',
                'pa_date' => now()->toDateString(),
            ])
            ->assertSessionHasErrors('pa_number');
    }

    public function test_admin_can_export_filtered_pa_data(): void
    {
        $admin = $this->userWithRole('admin');
        $region = Region::create(['kabupaten_kota' => 'Bandung']);
        PaOrder::factory()->create([
            'pa_number' => 'PA-EXPORT-MATCH',
            'customer_name' => 'Pelanggan Export',
            'region_id' => $region->id,
        ]);
        PaOrder::factory()->create([
            'pa_number' => 'PA-EXPORT-OTHER',
            'region_id' => $region->id,
        ]);

        $response = $this->actingAs($admin)
            ->get(route('reports.export', ['search' => 'PA-EXPORT-MATCH']))
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $content = $response->streamedContent();
        $tmp = tempnam(sys_get_temp_dir(), 'pa-export') . '.xlsx';
        file_put_contents($tmp, $content);
        $rows = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet()->toArray();
        unlink($tmp);
        $flat = json_encode($rows);
        $this->assertStringContainsString('PA-EXPORT-MATCH', $flat);
        $this->assertStringNotContainsString('PA-EXPORT-OTHER', $flat);
    }

    private function userWithRole(string $roleName): User
    {
        $role = Role::create(['name' => $roleName]);

        return User::factory()->create([
            'role_id' => $role->id,
            'is_active' => true,
        ]);
    }
}
