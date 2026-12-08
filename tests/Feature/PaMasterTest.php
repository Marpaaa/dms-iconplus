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
            ->get(route('admin.pa.index', ['search' => 'Pelanggan Filter']))
            ->assertOk()
            ->assertSee('Nama Pelanggan')
            ->assertSee('Pelanggan Filter')
            ->assertSee('PA-FILTER-001')
            ->assertDontSee('PA-OTHER-001')
            ->assertDontSee('Semua status lokasi')
            ->assertDontSee('Semua petugas')
            ->assertDontSee('per halaman')
            ->assertDontSee('master-kabupaten-options');

        $this->actingAs($admin)
            ->get(route('admin.pa.show', $paOrder))
            ->assertOk()
            ->assertSee('Pelanggan Filter')
            ->assertSee('ASSIGNED');
    }

    public function test_pa_master_warns_when_geocoding_quota_is_reached(): void
    {
        $admin = $this->userWithRole('admin');
        PaOrder::factory()->create([
            'geocode_status' => PaOrder::GEOCODE_STATUS_PENDING,
            'geocode_error' => 'Batas geocoding harian aplikasi sudah tercapai; antrean dilanjutkan besok.',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.pa.index'))
            ->assertOk()
            ->assertSee('Batas geocoding tercapai, proses dimatikan sementara supaya tidak berbayar.');
    }

    public function test_admin_can_search_pa_by_wilayah_and_filter_by_kp(): void
    {
        $admin = $this->userWithRole('admin');
        $kpBandung = \App\Models\KantorPerwakilan::create(['kode' => 'BDG', 'nama' => 'KP Bandung']);
        $kpCirebon = \App\Models\KantorPerwakilan::create(['kode' => 'CRB', 'nama' => 'KP Cirebon']);
        $region = Region::create(['kabupaten_kota' => 'Kab. Garut']);

        // PA baru: wilayah ketik manual, region_id kosong.
        PaOrder::factory()->create([
            'pa_number' => 'PA-FILTER-WILAYAH',
            'wilayah' => 'Kota Bandung',
            'kantor_perwakilan_id' => $kpBandung->id,
            'region_id' => null,
        ]);
        // PA lama: wilayah kosong, wilayahnya dari region.
        PaOrder::factory()->create([
            'pa_number' => 'PA-FILTER-LAMA',
            'wilayah' => null,
            'region_id' => $region->id,
            'kantor_perwakilan_id' => $kpCirebon->id,
        ]);
        // PA lain di KP Bandung tapi wilayah berbeda.
        PaOrder::factory()->create([
            'pa_number' => 'PA-FILTER-LAIN',
            'wilayah' => 'Kab. Tasikmalaya',
            'kantor_perwakilan_id' => $kpBandung->id,
            'region_id' => null,
        ]);

        // Search bar: wilayah manual PA baru ketemu.
        $this->actingAs($admin)
            ->get(route('admin.pa.index', ['search' => 'Kota Bandung']))
            ->assertOk()
            ->assertSee('PA-FILTER-WILAYAH')
            ->assertDontSee('PA-FILTER-LAMA')
            ->assertDontSee('PA-FILTER-LAIN');

        // Search bar: PA lama ketemu lewat kabupaten_kota region-nya.
        $this->actingAs($admin)
            ->get(route('admin.pa.index', ['search' => 'Kab. Garut']))
            ->assertOk()
            ->assertSee('PA-FILTER-LAMA')
            ->assertDontSee('PA-FILTER-WILAYAH')
            ->assertDontSee('PA-FILTER-LAIN');

        // Filter KP: hanya PA di KP Bandung.
        $this->actingAs($admin)
            ->get(route('admin.pa.index', ['kantor_perwakilan_id' => $kpBandung->id]))
            ->assertOk()
            ->assertSee('PA-FILTER-WILAYAH')
            ->assertSee('PA-FILTER-LAIN')
            ->assertDontSee('PA-FILTER-LAMA');
    }

    private function makeImportFile(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([['NO PA', 'ID PELANGGAN', 'WILAYAH', 'KP', 'CATATAN']], null, 'A1');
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
            ->assertSee('Tambah PA Manual')
            ->assertSee('Kantor Perwakilan (KP)');
    }

    public function test_admin_can_download_pa_import_template(): void
    {
        $admin = $this->userWithRole('admin');

        $response = $this->actingAs($admin)
            ->get(route('admin.pa.template'))
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $tmp = tempnam(sys_get_temp_dir(), 'pa-template') . '.xlsx';
        file_put_contents($tmp, $response->streamedContent());
        $header = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet()->rangeToArray('A1:L1')[0];
        unlink($tmp);
        $this->assertSame(['NO PA', 'ID PELANGGAN', 'NAMA PELANGGAN', 'ID PLN', 'TELEPON', 'ALAMAT', 'WILAYAH', 'KP', 'TANGGAL PA', 'CATATAN', 'LATITUDE', 'LONGITUDE'], $header);
    }

    public function test_admin_can_import_pa_from_excel(): void
    {
        config(['services.geoapify.key' => null, 'services.google_maps.key' => null]);
        $admin = $this->userWithRole('admin');
        $kpBandung = \App\Models\KantorPerwakilan::create(['kode' => 'BDG', 'nama' => 'KP Bandung']);
        PaOrder::factory()->create(['pa_number' => 'PA-IMP-ADA']);

        $this->actingAs($admin)
            ->post(route('admin.pa.import'), [
                'pa_file' => $this->makeImportFile([
                    ['PA-IMP-001', 'CUST-001', 'Kota Bandung', 'BDG', 'Catatan import'],
                    ['PA-IMP-ADA', 'CUST-002', 'Kota Bandung', 'BDG', ''],
                    ['PA-IMP-002', 'CUST-003', 'Kota Tidak Ada', 'XXX', ''],
                    ['PA-IMP-003', '', '', '', ''],
                ]),
            ])
            ->assertRedirect()
            ->assertSessionHas('status', '2 PA baru masuk Master Data PA. 1 PA lama dilengkapi nama pelanggan/koordinat/wilayahnya. 1 dilewati. Geocoding otomatis belum aktif karena API key belum dikonfigurasi.');

        $this->assertDatabaseHas('pa_orders', [
            'pa_number' => 'PA-IMP-001',
            'customer_id' => 'CUST-001',
            'wilayah' => 'Kota Bandung',
            'kantor_perwakilan_id' => $kpBandung->id,
            'region_id' => null,
            'notes' => 'Catatan import',
            'current_status' => PaOrder::STATUS_UNASSIGNED,
        ]);
        $this->assertDatabaseHas('pa_orders', [
            'pa_number' => 'PA-IMP-003',
            'customer_id' => null,
            'wilayah' => null,
            'kantor_perwakilan_id' => null,
            'region_id' => null,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
        ]);
        $this->assertSame(1, PaOrder::query()->where('pa_number', 'PA-IMP-ADA')->count());
        $this->assertFalse(PaOrder::query()->where('pa_number', 'PA-IMP-002')->exists());
    }


    public function test_import_splits_combined_wilayah_into_kabupaten_kecamatan_kelurahan(): void
    {
        $admin = $this->userWithRole('admin');
        \App\Models\KantorPerwakilan::create(['kode' => 'BDG', 'nama' => 'KP Bandung']);
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([
            ['NO PA', 'ID PELANGGAN', 'NAMA PELANGGAN', 'ID PLN', 'TELEPON', 'ALAMAT', 'WILAYAH', 'KP', 'TANGGAL PA', 'CATATAN', 'LATITUDE', 'LONGITUDE'],
            ['PA-WILAYAH-GABUNG', '121000000857', 'Nama Pelanggan Gabung', '536310864672', '6281384663981', 'Kp. Ranca Renghas', 'Sukabumi, Simpenan, Cidadap', 'BANDUNG', '2024-12-21', '', -6.98, 106.55],
        ], null, 'A1');
        $path = tempnam(sys_get_temp_dir(), 'import-wilayah') . '.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $file = new UploadedFile($path, 'template-import-pa.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $this->actingAs($admin)
            ->post(route('admin.pa.import'), ['pa_file' => $file])
            ->assertRedirect()
            ->assertSessionHas('status', '1 PA baru masuk Master Data PA.');

        $this->assertDatabaseHas('pa_orders', [
            'pa_number' => 'PA-WILAYAH-GABUNG',
            'customer_name' => 'Nama Pelanggan Gabung',
            'wilayah' => 'Sukabumi',
            'kecamatan' => 'Simpenan',
            'kelurahan' => 'Cidadap',
            'latitude' => -6.98,
            'longitude' => 106.55,
        ]);
        $this->actingAs($admin)
            ->get(route('admin.pa.index', ['search' => 'Cidadap']))
            ->assertOk()
            ->assertSee('PA-WILAYAH-GABUNG')
            ->assertSee('Sukabumi')
            ->assertSee('Simpenan')
            ->assertSee('Cidadap');
    }

    public function test_admin_can_add_pa_manually(): void
    {
        $admin = $this->userWithRole('admin');
        $kp = \App\Models\KantorPerwakilan::create(['kode' => 'BDG', 'nama' => 'KP Bandung']);

        $this->actingAs($admin)
            ->post(route('admin.pa.store'), [
                'pa_number' => 'PA-MANUAL-001',
                'customer_id' => 'CUST-MANUAL',
                'wilayah' => 'Kota Bandung',
                'kantor_perwakilan_id' => $kp->id,
                'pa_date' => now()->toDateString(),
                'notes' => 'Input manual',
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'PA PA-MANUAL-001 berhasil ditambahkan ke Master Data PA.');

        $this->assertDatabaseHas('pa_orders', [
            'pa_number' => 'PA-MANUAL-001',
            'customer_id' => 'CUST-MANUAL',
            'wilayah' => 'Kota Bandung',
            'kantor_perwakilan_id' => $kp->id,
            'region_id' => null,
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

        $this->actingAs($admin)
            ->post(route('admin.pa.store'), [
                'pa_number' => 'PA-LENGKAP-001',
                'customer_id' => 'CUST-LENGKAP',
                'contact_phone' => '081234567890',
                'address' => 'Jl. Merdeka No. 1',
                'wilayah' => 'Kab. Garut',
                'kecamatan' => 'Garut Kota',
                'kelurahan' => 'Sukagalih',
                'kantor_perwakilan_id' => $kp->id,
                'pa_date' => now()->toDateString(),
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'PA PA-LENGKAP-001 berhasil ditambahkan ke Master Data PA.');

        // Wilayah manual tidak membuat baris Region baru.
        $this->assertSame(0, Region::query()->count());

        $this->assertDatabaseHas('pa_orders', [
            'pa_number' => 'PA-LENGKAP-001',
            'contact_phone' => '081234567890',
            'address' => 'Jl. Merdeka No. 1',
            'wilayah' => 'Kab. Garut',
            'kecamatan' => 'Garut Kota',
            'kelurahan' => 'Sukagalih',
            'kantor_perwakilan_id' => $kp->id,
            'region_id' => null,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
        ]);
    }

    public function test_manual_pa_requires_kp(): void
    {
        $admin = $this->userWithRole('admin');

        $this->actingAs($admin)
            ->from(route('admin.pa.index'))
            ->post(route('admin.pa.store'), [
                'pa_number' => 'PA-TANPA-KP',
                'wilayah' => 'Kab. Garut',
                'kecamatan' => 'Garut Kota',
                'pa_date' => now()->toDateString(),
            ])
            ->assertSessionHasErrors('kantor_perwakilan_id');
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

    public function test_admin_can_update_pa_detail_except_officer(): void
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
        $officer = \App\Models\Officer::factory()->create([
            'region_id' => $region->id,
            'kantor_perwakilan_id' => $kp->id,
        ]);
        $paOrder = PaOrder::factory()->create([
            'pa_number' => 'PA-EDIT-001',
            'customer_name' => 'Nama Lama',
            'region_id' => $region->id,
            'kantor_perwakilan_id' => $kp->id,
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
        ]);

        $this->actingAs($admin)
            ->patch(route('admin.pa.update', $paOrder), [
                'pa_number' => 'PA-EDIT-001',
                'customer_id' => 'CUST-BARU',
                'customer_name' => 'Nama Baru',
                'contact_phone' => '081999888777',
                'address' => 'Jl. Baru No. 9',
                'wilayah' => 'Kab. Garut',
                'kecamatan' => 'Garut Kota',
                'kelurahan' => 'Sukagalih',
                'kantor_perwakilan_id' => $kp->id,
                'pa_date' => now()->toDateString(),
                'notes' => 'Diubah dari detail',
                'current_officer_id' => null,
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'PA PA-EDIT-001 berhasil diperbarui.');

        // Wilayah manual tidak membuat baris Region baru.
        $this->assertSame(1, Region::query()->count());

        // Petugas tidak berubah meski dikirim di body.
        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'customer_id' => 'CUST-BARU',
            'customer_name' => 'Nama Baru',
            'contact_phone' => '081999888777',
            'address' => 'Jl. Baru No. 9',
            'wilayah' => 'Kab. Garut',
            'kecamatan' => 'Garut Kota',
            'kelurahan' => 'Sukagalih',
            'kantor_perwakilan_id' => $kp->id,
            'current_officer_id' => $officer->id,
            'current_status' => PaOrder::STATUS_ASSIGNED,
        ]);
    }

    public function test_pa_update_rejects_duplicate_pa_number(): void
    {
        $admin = $this->userWithRole('admin');
        PaOrder::factory()->create(['pa_number' => 'PA-ADA']);
        $paOrder = PaOrder::factory()->create(['pa_number' => 'PA-EDIT-002']);

        $kp = \App\Models\KantorPerwakilan::create(['kode' => 'BDG', 'nama' => 'KP Bandung']);

        $this->actingAs($admin)
            ->from(route('admin.pa.show', $paOrder))
            ->patch(route('admin.pa.update', $paOrder), [
                'pa_number' => 'PA-ADA',
                'customer_name' => 'Nama',
                'kantor_perwakilan_id' => $kp->id,
                'pa_date' => now()->toDateString(),
            ])
            ->assertSessionHasErrors('pa_number');
    }

    public function test_officer_name_shown_only_when_pa_has_assignment(): void
    {
        $admin = $this->userWithRole('admin');
        $officer = \App\Models\Officer::factory()->create(['name' => 'Petugas Tampil']);
        $unassigned = PaOrder::factory()->create([
            'pa_number' => 'PA-TAMPIL-UNASSIGNED',
            'current_status' => PaOrder::STATUS_UNASSIGNED,
            'current_officer_id' => null,
        ]);
        $assigned = PaOrder::factory()->create([
            'pa_number' => 'PA-TAMPIL-ASSIGNED',
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officer->id,
        ]);
        $done = PaOrder::factory()->create([
            'pa_number' => 'PA-TAMPIL-DONE',
            'current_status' => PaOrder::STATUS_DONE,
            'current_officer_id' => $officer->id,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.pa.index', ['search' => 'PA-TAMPIL']));
        $response->assertOk()->assertSee('Petugas Tampil');

        $this->actingAs($admin)
            ->get(route('admin.pa.show', $unassigned))
            ->assertOk()
            ->assertDontSee('Petugas Tampil');

        $this->actingAs($admin)
            ->get(route('admin.pa.show', $assigned))
            ->assertOk()
            ->assertSee('Petugas Tampil');

        $this->actingAs($admin)
            ->get(route('admin.pa.show', $done))
            ->assertOk()
            ->assertSee('Petugas Tampil');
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
