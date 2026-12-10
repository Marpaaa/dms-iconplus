<?php

namespace Tests\Feature;

use App\Models\PaOrder;
use App\Models\Evidence;
use App\Models\QcRejectReason;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BlueprintQcChecklistTest extends TestCase
{
    use RefreshDatabase;

    public function test_qc_blueprint_checklist_is_available_and_persists_values(): void
    {
        $checklist = PaOrder::blueprintQcChecklist();

        $this->assertSame(['A', 'B', 'C', 'D', 'E', 'F'], array_keys(PaOrder::blueprintQcCategories()));
        $this->assertArrayHasKey('ont', $checklist);
        $this->assertSame('ONT', $checklist['ont']);
        $this->assertArrayNotHasKey('port_lock', $checklist);
        $this->assertArrayNotHasKey('fat', $checklist);
        $this->assertArrayNotHasKey('splitter', $checklist);

        $normalized = PaOrder::normalizeQcChecklist([
            'ont' => true,
            'kabel' => '0',
        ]);

        $this->assertTrue($normalized['ont']);
        $this->assertFalse($normalized['kabel']);
    }

    public function test_admin_can_submit_qc_checklist_and_reject_when_required_item_fails(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $petugasRole = Role::firstOrCreate(['name' => 'petugas']);

        $admin = User::factory()->create([
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);

        $region = Region::create([
            'kabupaten_kota' => 'Tasikmalaya',
            'kecamatan' => 'Cipedes',
            'kelurahan' => 'Indihiang',
        ]);

        $paOrder = PaOrder::factory()->create([
            'pa_number' => 'PA-QC-CHECK-001',
            'region_id' => $region->id,
            'current_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
            'qc_status' => null,
        ]);
        $reasons = collect(['A', 'B', 'C'])->mapWithKeys(fn ($category) => [
            $category => QcRejectReason::create([
                'category' => $category,
                'code' => strtolower($category) . '_test',
                'label' => "Alasan {$category}",
            ]),
        ]);

        $response = $this->actingAs($admin)->post(route('admin.qc.review', $paOrder), [
            'decision' => 'reject',
            'qc_failures' => [
                'A' => ['reason_id' => $reasons['A']->id, 'note' => 'Helm tidak terlihat'],
                'B' => ['reason_id' => $reasons['B']->id, 'note' => 'SN buram'],
                'C' => ['reason_id' => $reasons['C']->id, 'note' => 'Panjang salah'],
            ],
            'qc_checks' => array_merge(
                array_fill_keys(array_keys(PaOrder::blueprintQcChecklist()), true),
                ['k3_awal' => false, 'ont' => false, 'kabel' => false],
            ),
        ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'qc_status' => PaOrder::QC_STATUS_REJECTED,
        ]);
        $this->assertDatabaseHas('status_logs', [
            'pa_id' => $paOrder->id,
            'to_status' => PaOrder::QC_STATUS_REJECTED,
        ]);

        $qcLog = $paOrder->fresh()->statusLogs()->latest('id')->firstOrFail();
        $this->assertStringContainsString('B. ONT: Alasan B', $qcLog->note);
        $this->assertStringContainsString('A. K3 awal: Alasan A', $qcLog->note);

        $this->assertNotNull($paOrder->fresh()->qc_checklist);
    }

    public function test_qc_approval_is_blocked_when_a_checklist_item_fails(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
        $paOrder = PaOrder::factory()->create([
            'current_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
            'sn_ont_readable' => false,
        ]);
        $checks = array_fill_keys(array_keys(PaOrder::blueprintQcChecklist()), true);
        $checks['ont'] = false;

        $this->actingAs($admin)
            ->from(route('admin.qc.show', $paOrder))
            ->followingRedirects()
            ->post(route('admin.qc.review', $paOrder), [
                'decision' => 'approve',
                'qc_checks' => $checks,
            ])
            ->assertOk()
            ->assertSee('Checklist berikut belum lolos')
            ->assertSee('B. ONT');

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
            'current_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
        ]);
    }

    public function test_qc_approval_is_blocked_when_required_photos_are_missing(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
        $paOrder = PaOrder::factory()->create([
            'current_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
        ]);

        Evidence::create([
            'pa_id' => $paOrder->id,
            'type' => 'k3_awal',
            'file_path' => "evidence/{$paOrder->pa_number}/k3_awal.jpg",
            'uploaded_by' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.qc.show', $paOrder))
            ->assertOk()
            ->assertSee('Foto wajib belum lengkap')
            ->assertSee('Foto ONT belakang (SN)');

        $this->actingAs($admin)
            ->from(route('admin.qc.show', $paOrder))
            ->followingRedirects()
            ->post(route('admin.qc.review', $paOrder), [
                'decision' => 'approve',
                'qc_checks' => array_fill_keys(array_keys(PaOrder::blueprintQcChecklist()), true),
            ])
            ->assertOk()
            ->assertSee('Foto wajib berikut belum ada')
            ->assertSee('Foto ONT belakang (SN)');

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
            'current_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
        ]);
    }

    public function test_qc_approval_requires_kwh_photo_when_kwh_status_is_ada(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
        $paOrder = PaOrder::factory()->create([
            'current_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
            'kwh_status' => 'ADA',
        ]);

        foreach (['k3_awal', 'ont_belakang_sn', 'fat_terdekat', 'k3_akhir', 'ba_pengambilan_perangkat'] as $type) {
            Evidence::create([
                'pa_id' => $paOrder->id,
                'type' => $type,
                'file_path' => "evidence/{$paOrder->pa_number}/{$type}.jpg",
                'uploaded_by' => $admin->id,
            ]);
        }

        $this->actingAs($admin)
            ->from(route('admin.qc.show', $paOrder))
            ->followingRedirects()
            ->post(route('admin.qc.review', $paOrder), [
                'decision' => 'approve',
                'qc_checks' => array_fill_keys(array_keys(PaOrder::blueprintQcChecklist()), true),
            ])
            ->assertOk()
            ->assertSee('Foto KWH meter');

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
        ]);

        Evidence::create([
            'pa_id' => $paOrder->id,
            'type' => 'kwh_meter',
            'file_path' => "evidence/{$paOrder->pa_number}/kwh_meter.jpg",
            'uploaded_by' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.qc.review', $paOrder), [
                'decision' => 'approve',
                'qc_checks' => array_fill_keys(array_keys(PaOrder::blueprintQcChecklist()), true),
            ])
            ->assertRedirect(route('admin.qc.show', $paOrder))
            ->assertSessionHas('success', 'PA telah lolos QC.');

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'qc_status' => PaOrder::QC_STATUS_PASSED,
        ]);
    }

    public function test_admin_can_approve_done_pa_after_qc_checks_pass(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => 'admin'])->id,
            'is_active' => true,
        ]);
        $paOrder = PaOrder::factory()->create([
            'pa_number' => 'PA-QC-DONE-APPROVAL',
            'current_status' => PaOrder::STATUS_DONE,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
            'kwh_status' => 'ADA',
            'sn_ont_readable' => true,
        ]);

        foreach (array_keys(PaOrder::requiredEvidenceLabels()) as $type) {
            Evidence::create([
                'pa_id' => $paOrder->id,
                'type' => $type,
                'file_path' => "evidence/{$paOrder->pa_number}/{$type}.svg",
                'uploaded_by' => $admin->id,
            ]);
        }

        $this->actingAs($admin)
            ->post(route('admin.qc.review', $paOrder), [
                'decision' => 'approve',
                'qc_checks' => array_fill_keys(array_keys(PaOrder::blueprintQcChecklist()), true),
            ])
            ->assertRedirect(route('admin.qc.show', $paOrder))
            ->assertSessionHas('success', 'PA telah lolos QC.');

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'current_status' => PaOrder::QC_STATUS_PASSED,
            'qc_status' => PaOrder::QC_STATUS_PASSED,
        ]);
    }

    public function test_qc_index_searches_by_customer_id_and_show_renders_detail(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
        $paOrder = PaOrder::factory()->create([
            'pa_number' => 'PA-QC-SEARCH-001',
            'customer_id' => 'CUST-SEARCH-001',
            'current_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
            'sn_ont_readable' => false,
        ]);

        foreach (['k3_awal', 'ont_belakang_sn', 'fat_terdekat', 'k3_akhir', 'ba_pengambilan_perangkat'] as $type) {
            Evidence::create([
                'pa_id' => $paOrder->id,
                'type' => $type,
                'file_path' => "evidence/{$paOrder->pa_number}/{$type}.jpg",
                'uploaded_by' => $admin->id,
            ]);
        }

        $this->actingAs($admin)
            ->get(route('admin.qc.index', ['q' => 'CUST-SEARCH-001']))
            ->assertOk()
            ->assertSee('PA-QC-SEARCH-001')
            ->assertSee('Mulai QC')
            ->assertDontSee('QC massal');

        $checks = array_fill_keys(array_keys(PaOrder::blueprintQcChecklist()), true);

        $this->actingAs($admin)
            ->get(route('admin.qc.show', $paOrder))
            ->assertOk()
            ->assertSee('PA-QC-SEARCH-001')
            ->assertSee('CUST-SEARCH-001')
            ->assertSee('Bukti Foto')
            ->assertSee('A. K3 awal')
            ->assertDontSee('Foto wajib belum lengkap');

        $this->actingAs($admin)
            ->post(route('admin.qc.review', $paOrder), [
                'decision' => 'approve',
                'qc_checks' => $checks,
            ])
            ->assertRedirect(route('admin.qc.show', $paOrder))
            ->assertSessionHas('success', 'PA telah lolos QC.');

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'qc_status' => PaOrder::QC_STATUS_PASSED,
            'current_status' => PaOrder::QC_STATUS_PASSED,
        ]);
        $this->assertTrue($paOrder->fresh()->qc_checklist['ont']);
    }

    public function test_qc_index_separates_ready_kendala_revisi_and_reviewed_pa_without_loading_evidence(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => 'admin'])->id,
            'is_active' => true,
        ]);
        $ready = PaOrder::factory()->create([
            'pa_number' => 'PA-QC-LIST-READY',
            'current_status' => PaOrder::STATUS_DONE,
            'qc_status' => null,
        ]);
        Evidence::create([
            'pa_id' => $ready->id,
            'type' => 'k3_awal',
            'file_path' => "evidence/{$ready->pa_number}/k3_awal.jpg",
            'uploaded_by' => $admin->id,
        ]);
        $kendala = PaOrder::factory()->create([
            'pa_number' => 'PA-QC-LIST-KENDALA',
            'current_status' => PaOrder::STATUS_KENDALA,
            'qc_status' => null,
        ]);
        $passed = PaOrder::factory()->create([
            'pa_number' => 'PA-QC-LIST-PASSED',
            'current_status' => PaOrder::QC_STATUS_PASSED,
            'qc_status' => PaOrder::QC_STATUS_PASSED,
        ]);
        $rejected = PaOrder::factory()->create([
            'pa_number' => 'PA-QC-LIST-REJECTED',
            'current_status' => PaOrder::QC_STATUS_REJECTED,
            'qc_status' => PaOrder::QC_STATUS_REJECTED,
        ]);
        $revisiBerjalan = PaOrder::factory()->create([
            'pa_number' => 'PA-QC-LIST-REVISI-BERJALAN',
            'current_status' => PaOrder::STATUS_ON_PROGRESS,
            'qc_status' => PaOrder::QC_STATUS_REJECTED,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.qc.index'))
            ->assertOk()
            ->assertSee('Siap QC')
            ->assertSee('Revisi QC')
            ->assertSee('PA-QC-LIST-READY')
            ->assertDontSee('PA-QC-LIST-KENDALA')
            ->assertDontSee('PA-QC-LIST-PASSED')
            ->assertDontSee('PA-QC-LIST-REJECTED')
            ->assertDontSee('<img')
            ->assertViewHas('results', function ($results) use ($ready) {
                return $results->total() === 1
                    && ! $results->first()->relationLoaded('evidences');
            });

        $this->actingAs($admin)
            ->get(route('admin.qc.index', ['filter' => 'kendala']))
            ->assertOk()
            ->assertSee('PA-QC-LIST-KENDALA')
            ->assertDontSee('PA-QC-LIST-READY');

        $this->actingAs($admin)
            ->get(route('admin.qc.index', ['filter' => 'revisi']))
            ->assertOk()
            ->assertSee('PA-QC-LIST-REJECTED')
            ->assertSee('PA-QC-LIST-REVISI-BERJALAN')
            ->assertDontSee('PA-QC-LIST-PASSED')
            ->assertSee('Lihat Revisi');

        $this->actingAs($admin)
            ->get(route('admin.qc.index', ['filter' => 'reviewed']))
            ->assertOk()
            ->assertSee('PA-QC-LIST-PASSED')
            ->assertDontSee('PA-QC-LIST-REJECTED')
            ->assertDontSee('PA-QC-LIST-REVISI-BERJALAN');
    }

    public function test_qc_index_paginates_with_allowed_page_sizes_and_keeps_filters(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => 'admin'])->id,
            'is_active' => true,
        ]);
        PaOrder::factory()->count(11)->create([
            'current_status' => PaOrder::STATUS_DONE,
            'qc_status' => null,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.qc.index', ['filter' => 'ready', 'per_page' => 10]))
            ->assertOk()
            ->assertViewHas('results', function ($results) {
                return $results->perPage() === 10
                    && $results->total() === 11
                    && $results->count() === 10
                    && str_contains($results->nextPageUrl(), 'per_page=10');
            });

        $this->actingAs($admin)
            ->get(route('admin.qc.index', ['filter' => 'ready', 'per_page' => 25]))
            ->assertOk()
            ->assertViewHas('results', function ($results) {
                return $results->perPage() === 25
                    && $results->total() === 11
                    && $results->count() === 11;
            });

        $this->actingAs($admin)
            ->get(route('admin.qc.index', ['filter' => 'ready', 'per_page' => 50]))
            ->assertViewHas('results', function ($results) {
                return $results->perPage() === 50
                    && $results->total() === 11
                    && $results->count() === 11;
            });

        $this->actingAs($admin)
            ->get(route('admin.qc.index', ['filter' => 'ready', 'per_page' => 100]))
            ->assertViewHas('results', function ($results) {
                return $results->perPage() === 100
                    && $results->total() === 11
                    && $results->count() === 11;
            });
    }

    public function test_qc_index_shows_search_form_without_bulk_list(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
        $region = Region::create([
            'kabupaten_kota' => 'Bandung',
            'kecamatan' => 'Coblong',
            'kelurahan' => 'Dago',
        ]);

        PaOrder::factory()->count(2)->create([
            'region_id' => $region->id,
            'current_status' => PaOrder::STATUS_DONE,
            'qc_status' => null,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.qc.index'))
            ->assertOk()
            ->assertSee('Cari ID pelanggan')
            ->assertSee('Siap QC')
            ->assertSee('PA-')
            ->assertDontSee('QC massal')
            ->assertDontSee('pa_ids[]');
    }
    public function test_qc_approval_is_blocked_when_checklist_categories_are_missing(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
        $region = Region::create([
            'kabupaten_kota' => 'Bandung',
            'kecamatan' => 'Coblong',
            'kelurahan' => 'Dago',
        ]);
        $paOrder = PaOrder::factory()->create([
            'region_id' => $region->id,
            'current_status' => PaOrder::STATUS_DONE,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
        ]);

        $this->actingAs($admin)
            ->from(route('admin.qc.index'))
            ->post(route('admin.qc.review', $paOrder), ['decision' => 'approve'])
            ->assertRedirect(route('admin.qc.index'))
            ->assertSessionHasErrors('qc_checks');

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'current_status' => PaOrder::STATUS_DONE,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
        ]);
    }

    public function test_qc_rejection_requires_a_reason(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
        $paOrder = PaOrder::factory()->create([
            'current_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
        ]);
        $checks = array_fill_keys(array_keys(PaOrder::blueprintQcChecklist()), true);
        $checks['kabel'] = false;

        $this->actingAs($admin)
            ->from(route('admin.qc.index'))
            ->post(route('admin.qc.review', $paOrder), [
                'decision' => 'reject',
                'qc_checks' => $checks,
            ])
            ->assertRedirect(route('admin.qc.index'))
            ->assertSessionHasErrors('qc_failures.C.reason_id');

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'current_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
        ]);
    }
}
