<?php

namespace Tests\Feature;

use App\Models\PaOrder;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_pa_master_has_no_upload_button_only_excel_export(): void
    {
        $admin = $this->userWithRole('admin');

        $this->actingAs($admin)
            ->get(route('admin.pa.index'))
            ->assertOk()
            ->assertSee('Export Excel')
            ->assertDontSee('Upload Data');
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
