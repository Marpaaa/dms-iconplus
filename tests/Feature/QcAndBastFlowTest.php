<?php

namespace Tests\Feature;

use App\Models\Officer;
use App\Models\Evidence;
use App\Models\KantorPerwakilan;
use App\Models\PaOrder;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class QcAndBastFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_bast_page_explains_empty_kp_master_and_links_to_configuration(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => 'admin'])->id,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.bast.index'))
            ->assertOk()
            ->assertSee('Master Kantor Perwakilan masih kosong.')
            ->assertSee(route('admin.kantor-perwakilan.index'));
    }

    public function test_bast_documents_are_paginated_five_per_page(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => 'admin'])->id,
            'is_active' => true,
        ]);
        $region = Region::create([
            'kabupaten_kota' => 'Bandung',
            'kecamatan' => 'Coblong',
            'kelurahan' => 'Dago',
        ]);

        foreach (range(1, 6) as $sequence) {
            $document = \App\Models\BastDocument::create([
                'nomor_bast' => sprintf('%04d/BAST/BDG/%d', $sequence, now()->year),
                'region_id' => $region->id,
                'created_by' => $admin->id,
                'tanggal' => now()->toDateString(),
                'status' => 'FINAL',
            ]);
            $document->forceFill([
                'created_at' => now()->subMinutes(6 - $sequence),
                'updated_at' => now()->subMinutes(6 - $sequence),
            ])->saveQuietly();
        }

        $this->actingAs($admin)
            ->get(route('admin.bast.index'))
            ->assertOk()
            ->assertSee('0006/BAST/BDG/' . now()->year)
            ->assertSee('0002/BAST/BDG/' . now()->year)
            ->assertDontSee('0001/BAST/BDG/' . now()->year);

        $this->actingAs($admin)
            ->get(route('admin.bast.index', ['page' => 2]))
            ->assertOk()
            ->assertSee('0001/BAST/BDG/' . now()->year)
            ->assertDontSee('0006/BAST/BDG/' . now()->year);
    }

    public function test_admin_can_review_qc_and_generate_bast(): void
    {
        Storage::fake('public');
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $petugasRole = Role::firstOrCreate(['name' => 'petugas']);

        $admin = User::factory()->create([
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);

        $kantor = KantorPerwakilan::create([
            'nama' => 'Kantor Perwakilan Tasikmalaya',
            'kode' => 'TSM',
        ]);

        $region = Region::create([
            'kabupaten_kota' => 'Tasikmalaya',
            'kecamatan' => 'Cipedes',
            'kelurahan' => 'Indihiang',
            'kantor_perwakilan_id' => $kantor->id,
        ]);

        $officer = Officer::factory()->create([
            'user_id' => User::factory()->create(['role_id' => $petugasRole->id, 'is_active' => true])->id,
            'region_id' => $region->id,
            'is_active' => true,
        ]);
        $paOrder = PaOrder::factory()->create([
            'pa_number' => 'PA-QC-001',
            'customer_id' => 'CUST-QC-001',
            'customer_name' => 'Pelanggan QC',
            'region_id' => $region->id,
            'current_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
            'current_officer_id' => $officer->id,
            'id_pln' => 'PLN-QC-001',
            'id_pln_confirmed' => true,
            'kwh_status' => 'TIDAK_DITEMUKAN',
            'kwh_note' => 'Tidak ditemukan saat pemeriksaan.',
        ]);
        foreach (['k3_awal', 'ont_depan', 'ont_belakang_sn', 'fat_terdekat', 'k3_akhir', 'ba_pengambilan_perangkat'] as $type) {
            Evidence::create([
                'pa_id' => $paOrder->id,
                'type' => $type,
                'file_path' => "evidence/{$paOrder->pa_number}/{$type}.jpg",
                'uploaded_by' => $admin->id,
            ]);
        }

        $this->actingAs($admin)
            ->get(route('admin.qc.index', ['q' => 'CUST-QC-001']))
            ->assertOk()
            ->assertSee('PA-QC-001')
            ->assertSee('Mulai QC');

        $this->actingAs($admin)
            ->get(route('admin.qc.show', $paOrder))
            ->assertOk()
            ->assertSee('A. K3 awal')
            ->assertSee('F. BA Pengambilan')
            ->assertSee('Bukti Foto');

        $this->actingAs($admin)
            ->post(route('admin.qc.review', $paOrder), [
                'decision' => 'approve',
                'qc_note' => 'Semua foto dan SN terbaca jelas.',
                'qc_checks' => array_fill_keys(array_keys(PaOrder::blueprintQcChecklist()), true),
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'qc_status' => 'PASSED',
            'current_status' => PaOrder::QC_STATUS_PASSED,
        ]);
        $this->assertDatabaseHas('status_logs', [
            'pa_id' => $paOrder->id,
            'to_status' => PaOrder::QC_STATUS_PASSED,
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.bast.generate'), [
                'kantor_perwakilan_id' => $kantor->id,
                'officer_id' => $officer->id,
                'pa_ids' => [$paOrder->id],
            ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('bast_documents', [
            'created_by' => $admin->id,
            'kantor_perwakilan_id' => $kantor->id,
            'nomor_bast' => '0001/BAST/TSM/' . now()->year,
        ]);
        $this->assertDatabaseHas('bast_items', [
            'pa_id' => $paOrder->id,
        ]);
        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'current_status' => PaOrder::BLUEPRINT_STATUS_BAST_ISSUED,
        ]);
        $this->assertDatabaseHas('status_logs', [
            'pa_id' => $paOrder->id,
            'from_status' => PaOrder::QC_STATUS_PASSED,
            'to_status' => PaOrder::BLUEPRINT_STATUS_BAST_ISSUED,
        ]);

        $document = \App\Models\BastDocument::where('kantor_perwakilan_id', $kantor->id)->firstOrFail();
        $this->actingAs($admin)
            ->from(route('admin.bast.index'))
            ->post(route('admin.bast.generate'), [
                'kantor_perwakilan_id' => $kantor->id,
                'officer_id' => $officer->id,
                'pa_ids' => [$paOrder->id],
            ])
            ->assertRedirect(route('admin.bast.index'))
            ->assertSessionHasErrors('pa_ids');
        $this->assertDatabaseCount('bast_documents', 1);

        $this->actingAs($admin)
            ->from(route('admin.bast.index'))
            ->post(route('admin.bast.void', $document), [])
            ->assertRedirect(route('admin.bast.index'))
            ->assertSessionHasErrors('void_reason');

        $this->actingAs($admin)
            ->post(route('admin.bast.void', $document), ['void_reason' => 'Nomor dokumen perlu dikoreksi.'])
            ->assertRedirect(route('admin.bast.index'));

        $this->assertDatabaseHas('bast_documents', [
            'id' => $document->id,
            'status' => 'VOID',
            'void_reason' => 'Nomor dokumen perlu dikoreksi.',
            'voided_by' => $admin->id,
        ]);
        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'current_status' => PaOrder::BLUEPRINT_STATUS_BAST_VOID,
            'bast_document_id' => null,
        ]);
        $this->assertDatabaseMissing('bast_items', ['bast_document_id' => $document->id, 'pa_id' => $paOrder->id]);
        $this->assertDatabaseHas('bast_item_archives', [
            'bast_document_id' => $document->id,
            'pa_id' => $paOrder->id,
            'archive_reason' => 'BAST dibatalkan: Nomor dokumen perlu dikoreksi.',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'bast_voided',
            'entity_id' => $document->id,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.bast.index', [
                'kantor_perwakilan_id' => $kantor->id,
                'officer_id' => $officer->id,
            ]))
            ->assertOk()
            ->assertSee($paOrder->pa_number)
            ->assertSee('Pernah BAST void · bisa dipilih lagi');

        $this->actingAs($admin)
            ->post(route('admin.bast.generate'), [
                'kantor_perwakilan_id' => $kantor->id,
                'officer_id' => $officer->id,
                'pa_ids' => [$paOrder->id],
            ])
            ->assertRedirect(route('admin.bast.index'));
        $this->assertDatabaseCount('bast_documents', 2);
        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'current_status' => PaOrder::BLUEPRINT_STATUS_BAST_ISSUED,
        ]);
        $this->assertNotSame($document->id, $paOrder->fresh()->bast_document_id);

        $this->actingAs($admin)->get(route('admin.bast.preview', $document))->assertOk();
        $voidPdfText = (new Parser())->parseContent(Storage::disk('public')->get($document->file_url))->getText();
        $this->assertStringContainsString('VOID', $voidPdfText);
    }

    public function test_bast_items_cannot_reference_the_same_pa_twice(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => 'admin'])->id,
            'is_active' => true,
        ]);
        $region = Region::create([
            'kabupaten_kota' => 'Bandung',
            'kecamatan' => 'Coblong',
            'kelurahan' => 'Dago',
        ]);
        $paOrder = PaOrder::factory()->create(['region_id' => $region->id]);
        $document = \App\Models\BastDocument::create([
            'nomor_bast' => '0001/BAST/TEST/' . now()->year,
            'region_id' => $region->id,
            'created_by' => $admin->id,
            'tanggal' => now()->toDateString(),
            'status' => 'FINAL',
        ]);
        \App\Models\BastItem::create([
            'bast_document_id' => $document->id,
            'pa_id' => $paOrder->id,
        ]);

        $this->expectException(QueryException::class);
        \App\Models\BastItem::create([
            'bast_document_id' => $document->id,
            'pa_id' => $paOrder->id,
        ]);
    }

    public function test_batch_generation_rejects_a_pa_from_another_kp(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => 'admin'])->id,
            'is_active' => true,
        ]);
        $selectedOffice = KantorPerwakilan::create(['nama' => 'KP Tasikmalaya', 'kode' => 'TSM']);
        $otherOffice = KantorPerwakilan::create(['nama' => 'KP Bandung', 'kode' => 'BDG']);
        $region = Region::create([
            'kabupaten_kota' => 'Bandung',
            'kecamatan' => 'Coblong',
            'kelurahan' => 'Dago',
            'kantor_perwakilan_id' => $otherOffice->id,
        ]);
        $officer = Officer::factory()->create([
            'kantor_perwakilan_id' => $selectedOffice->id,
            'is_active' => true,
        ]);
        $paOrder = PaOrder::factory()->create([
            'region_id' => $region->id,
            'kantor_perwakilan_id' => $otherOffice->id,
            'current_officer_id' => $officer->id,
            'current_status' => PaOrder::QC_STATUS_PASSED,
            'qc_status' => PaOrder::QC_STATUS_PASSED,
        ]);

        $this->actingAs($admin)
            ->from(route('admin.bast.index'))
            ->post(route('admin.bast.generate'), [
                'kantor_perwakilan_id' => $selectedOffice->id,
                'officer_id' => $officer->id,
                'pa_ids' => [$paOrder->id],
            ])
            ->assertRedirect(route('admin.bast.index'))
            ->assertSessionHasErrors('pa_ids');

        $this->assertDatabaseCount('bast_documents', 0);
        $this->assertDatabaseMissing('bast_items', ['pa_id' => $paOrder->id]);
    }

    public function test_archived_duplicate_bast_items_remain_in_historical_document_content(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => 'admin'])->id,
            'is_active' => true,
        ]);
        $region = Region::create([
            'kabupaten_kota' => 'Bandung',
            'kecamatan' => 'Coblong',
            'kelurahan' => 'Dago',
        ]);
        $paOrder = PaOrder::factory()->create([
            'pa_number' => 'PA-ARCHIVED-001',
            'region_id' => $region->id,
            'customer_id' => 'CUST-ARCHIVED-001',
        ]);
        $document = \App\Models\BastDocument::create([
            'nomor_bast' => '0001/BAST/OLD/2026',
            'region_id' => $region->id,
            'created_by' => $admin->id,
            'tanggal' => now()->toDateString(),
            'status' => 'VOID',
        ]);
        \App\Models\BastItemArchive::create([
            'original_item_id' => 999001,
            'bast_document_id' => $document->id,
            'pa_id' => $paOrder->id,
            'serial_number' => 'SN-ARCHIVED',
            'location' => 'Bandung',
            'archive_reason' => 'Duplikat historis',
            'archived_at' => now(),
        ]);

        $this->assertStringContainsString('PA-ARCHIVED-001', $document->toPdfText());
        $this->assertStringContainsString('Alasan pembatalan: -', $document->toPdfText());
        $this->assertSame(1, $document->allItems()->count());
    }

    public function test_admin_can_review_pa_one_by_one_from_detail_page(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
        $region = Region::create([
            'kabupaten_kota' => 'Bandung',
            'kecamatan' => 'Coblong',
            'kelurahan' => 'Dago',
        ]);
        $evidenceTypes = ['k3_awal', 'ont_depan', 'ont_belakang_sn', 'fat_terdekat', 'k3_akhir', 'ba_pengambilan_perangkat'];
        $paOrders = collect();

        foreach (['PA-QC-ONE-001', 'PA-QC-ONE-002', 'PA-QC-ONE-003'] as $paNumber) {
            $paOrder = PaOrder::factory()->create([
                'pa_number' => $paNumber,
                'region_id' => $region->id,
                'current_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
                'qc_status' => PaOrder::QC_STATUS_PENDING,
            ]);
            $paOrders->push($paOrder);

            foreach ($evidenceTypes as $type) {
                Evidence::create([
                    'pa_id' => $paOrder->id,
                    'type' => $type,
                    'file_path' => "evidence/{$paNumber}/{$type}.jpg",
                    'uploaded_by' => $admin->id,
                ]);
            }
        }

        foreach ($paOrders->take(2) as $paOrder) {
            $this->actingAs($admin)
                ->get(route('admin.qc.show', $paOrder))
                ->assertOk()
                ->assertSee($paOrder->pa_number);

            $this->actingAs($admin)
                ->post(route('admin.qc.review', $paOrder), [
                    'decision' => 'approve',
                    'qc_checks' => array_fill_keys(array_keys(PaOrder::blueprintQcChecklist()), true),
                ])
                ->assertRedirect(route('admin.qc.show', $paOrder))
                ->assertSessionHas('success', 'PA telah lolos QC.');
        }

        foreach ($paOrders->take(2) as $paOrder) {
            $this->assertDatabaseHas('pa_orders', [
                'id' => $paOrder->id,
                'current_status' => PaOrder::QC_STATUS_PASSED,
                'qc_status' => PaOrder::QC_STATUS_PASSED,
            ]);
        }

        $this->assertSame(PaOrder::QC_STATUS_PENDING, $paOrders[2]->fresh()->qc_status);
    }
    public function test_admin_can_fill_formal_bast_party_details(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $petugasRole = Role::firstOrCreate(['name' => 'petugas']);

        $admin = User::factory()->create([
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);

        $kantor = KantorPerwakilan::create([
            'nama' => 'Kantor Perwakilan Bandung',
            'kode' => 'BDG',
        ]);

        $region = Region::create([
            'kabupaten_kota' => 'Bandung',
            'kecamatan' => 'Bandung Wetan',
            'kelurahan' => 'Jawa Barat',
            'kantor_perwakilan_id' => $kantor->id,
        ]);

        $officer = Officer::factory()->create([
            'user_id' => User::factory()->create(['role_id' => $petugasRole->id, 'is_active' => true])->id,
            'region_id' => $region->id,
            'is_active' => true,
        ]);

        $paOrder = PaOrder::factory()->create([
            'pa_number' => 'PA-BAST-FORMAL-002',
            'customer_name' => 'Pelanggan Formal',
            'region_id' => $region->id,
            'current_status' => PaOrder::QC_STATUS_PASSED,
            'current_officer_id' => $officer->id,
            'qc_status' => 'PASSED',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.bast.index', ['kantor_perwakilan_id' => $kantor->id, 'officer_id' => $officer->id]))
            ->assertOk()
            ->assertSee('Pihak Yang Menyerahkan')
            ->assertSee('Pihak Yang Menerima')
            ->assertSee('Jabatan Penyerah');

        $this->actingAs($admin)
            ->post(route('admin.bast.generate'), [
                'kantor_perwakilan_id' => $kantor->id,
                'officer_id' => $officer->id,
                'pa_ids' => [$paOrder->id],
                'pihak_menyerahkan' => 'CV Icon Plus Bandung',
                'pihak_menerima' => 'PT PLN UID Bandung',
                'jabatan_menyerahkan' => 'Manager Operasional',
                'jabatan_menerima' => 'PIC Pelanggan',
                'lokasi' => 'Bandung',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('bast_documents', [
            'pihak_menyerahkan' => 'CV Icon Plus Bandung',
            'pihak_menerima' => 'PT PLN UID Bandung',
            'jabatan_menyerahkan' => 'Manager Operasional',
            'jabatan_menerima' => 'PIC Pelanggan',
            'lokasi' => 'Bandung',
        ]);
    }

    public function test_bast_template_pdf_support_is_available(): void
    {
        $this->assertFileExists(storage_path('app/templates/bast-template.pdf'));
        $this->assertTrue(class_exists(\setasign\Fpdi\Fpdi::class), 'FPDI library harus tersedia agar template PDF bisa dipakai untuk BAST.');
    }

    public function test_bast_document_regenerates_when_existing_pdf_is_stale(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $petugasRole = Role::firstOrCreate(['name' => 'petugas']);

        $admin = User::factory()->create([
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);

        $region = Region::create([
            'kabupaten_kota' => 'Bandung',
            'kecamatan' => 'Bandung Wetan',
            'kelurahan' => 'Jawa Barat',
        ]);

        $document = \App\Models\BastDocument::create([
            'nomor_bast' => '0001/BAST/BANDUNG/2026',
            'region_id' => $region->id,
            'created_by' => $admin->id,
            'tanggal' => now()->toDateString(),
            'status' => 'FINAL',
            'notes' => 'Legacy draft',
            'pihak_menyerahkan' => 'Legacy PT',
            'pihak_menerima' => 'Legacy Customer',
            'jabatan_menyerahkan' => 'Legacy Jabatan',
            'jabatan_menerima' => 'Legacy PIC',
            'lokasi' => 'Bandung',
        ]);

        $relativePath = 'bast/' . now()->format('Y') . '/' . \Str::slug($document->nomor_bast, '_') . '.pdf';
        Storage::disk('public')->makeDirectory(dirname($relativePath));

        $legacyPdf = new \setasign\Fpdi\Fpdi();
        $legacyPdf->AddPage();
        $legacyPdf->SetFont('Helvetica', '', 12);
        $legacyPdf->Text(10, 10, 'LEGACY PDF VERSION');
        Storage::disk('public')->put($relativePath, $legacyPdf->Output('S'));

        $document->update(['file_url' => $relativePath]);

        $controller = new \App\Http\Controllers\Admin\BastController();
        $method = new \ReflectionMethod($controller, 'ensurePdfExists');
        $method->setAccessible(true);
        $method->invoke($controller, $document);

        $content = Storage::disk('public')->get($relativePath);
        $pdfText = (new Parser())->parseContent($content)->getText();

        $this->assertStringContainsString('BERITA ACARA', $pdfText);
        $this->assertStringNotContainsString('LEGACY PDF VERSION', $pdfText);
    }

    public function test_admin_can_download_final_bast_pdf(): void
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $petugasRole = Role::firstOrCreate(['name' => 'petugas']);

        $admin = User::factory()->create([
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);

        $region = Region::create([
            'kabupaten_kota' => 'Bandung',
            'kecamatan' => 'Cibiru',
            'kelurahan' => 'Cisurupan',
        ]);

        $officer = Officer::factory()->create([
            'user_id' => User::factory()->create(['role_id' => $petugasRole->id, 'is_active' => true])->id,
            'region_id' => $region->id,
            'is_active' => true,
        ]);

        $paOrder = PaOrder::factory()->create([
            'pa_number' => 'PA-BAST-001',
            'customer_id' => 'CUST-BAST-TEST-001',
            'customer_name' => 'Pelanggan BAST',
            'region_id' => $region->id,
            'current_status' => PaOrder::STATUS_DONE,
            'current_officer_id' => $officer->id,
            'qc_status' => 'PASSED',
        ]);

        $document = \App\Models\BastDocument::create([
            'nomor_bast' => '0001/BAST/BANDUNG/2026',
            'region_id' => $region->id,
            'created_by' => $admin->id,
            'tanggal' => now()->toDateString(),
            'status' => 'FINAL',
            'notes' => 'BAST final',
        ]);

        \App\Models\BastItem::create([
            'bast_document_id' => $document->id,
            'pa_id' => $paOrder->id,
            'serial_number' => 'SN-123456',
            'location' => 'Bandung',
        ]);

        $response = $this->actingAs($admin)
            ->get(route('admin.bast.download', $document));

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Cache-Control', 'max-age=0, must-revalidate, no-cache, no-store, public')
            ->assertHeader('Pragma', 'no-cache')
            ->assertHeader('Expires', '0');

        $document->refresh();
        $this->assertNotEmpty($document->file_url);
        $this->assertTrue(Storage::disk('public')->exists($document->file_url));

        $downloadParser = new Parser();
        $downloadPdf = $downloadParser->parseContent(Storage::disk('public')->get($document->file_url));
        $downloadPdfText = $downloadPdf->getText();
        $this->assertCount(2, $downloadPdf->getPages());
        $this->assertStringContainsString('BERITA ACARA', $downloadPdfText);
        $this->assertStringContainsString('CUST-BAST-TEST-001', $downloadPdfText);
        $this->assertStringContainsString('SN-123456', $downloadPdfText);

        $contentDisposition = $response->headers->get('Content-Disposition');
        $this->assertStringContainsString('attachment; filename=', $contentDisposition ?? '');

        $preview = $this->actingAs($admin)
            ->get(route('admin.bast.preview', $document));

        $preview->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $previewPdfText = (new Parser())->parseContent(Storage::disk('public')->get($document->file_url))->getText();
        $this->assertStringContainsString('BERITA ACARA', $previewPdfText);

        $previewDisposition = $preview->headers->get('Content-Disposition');
        $this->assertStringContainsString('inline; filename=', $previewDisposition ?? '');
    }
    public function test_bast_rejects_done_pa_whose_qc_already_passed(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => 'admin'])->id,
            'is_active' => true,
        ]);
        $kantor = KantorPerwakilan::create(['nama' => 'KP Bandung', 'kode' => 'BDG']);
        $region = Region::create([
            'kabupaten_kota' => 'Kota Bandung',
            'kecamatan' => 'Coblong',
            'kelurahan' => 'Dago',
            'kantor_perwakilan_id' => $kantor->id,
        ]);
        $officer = Officer::factory()->create([
            'region_id' => $region->id,
            'kantor_perwakilan_id' => $kantor->id,
            'is_active' => true,
        ]);
        $paOrder = PaOrder::factory()->create([
            'pa_number' => 'PA-DONE-PASSED-001',
            'region_id' => $region->id,
            'kantor_perwakilan_id' => $kantor->id,
            'current_officer_id' => $officer->id,
            'current_status' => PaOrder::STATUS_DONE,
            'qc_status' => PaOrder::QC_STATUS_PASSED,
        ]);

        // Daftar BAST tidak menampilkan PA DONE + QC lolos.
        $this->actingAs($admin)
            ->get(route('admin.bast.index', ['kantor_perwakilan_id' => $kantor->id, 'officer_id' => $officer->id]))
            ->assertOk()
            ->assertDontSee('PA-DONE-PASSED-001');

        // Generate BAST ditolak dengan pesan eligibility yang sama.
        $this->actingAs($admin)
            ->from(route('admin.bast.index'))
            ->post(route('admin.bast.generate'), [
                'kantor_perwakilan_id' => $kantor->id,
                'officer_id' => $officer->id,
                'pa_ids' => [$paOrder->id],
            ])
            ->assertRedirect(route('admin.bast.index'))
            ->assertSessionHasErrors('pa_ids');

        $this->assertDatabaseCount('bast_documents', 0);
        $this->assertDatabaseMissing('bast_items', ['pa_id' => $paOrder->id]);
        $this->assertSame(PaOrder::STATUS_DONE, $paOrder->fresh()->current_status);
    }

    public function test_admin_can_export_only_qc_passed_data_per_officer_with_images(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => 'admin'])->id,
            'is_active' => true,
        ]);
        $petugasRole = Role::firstOrCreate(['name' => 'petugas']);
        $officer = Officer::factory()->create([
            'user_id' => User::factory()->create(['role_id' => $petugasRole->id, 'is_active' => true])->id,
            'name' => 'Petugas Export QC',
            'is_active' => true,
        ]);
        $otherOfficer = Officer::factory()->create([
            'user_id' => User::factory()->create(['role_id' => $petugasRole->id, 'is_active' => true])->id,
            'is_active' => true,
        ]);
        $paOrder = PaOrder::factory()->create([
            'pa_number' => 'PA-EXPORT-QC-001',
            'customer_id' => 'CUST-EXPORT-QC-001',
            'customer_name' => 'Pelanggan Export QC',
            'current_officer_id' => $officer->id,
            'current_status' => PaOrder::QC_STATUS_PASSED,
            'qc_status' => PaOrder::QC_STATUS_PASSED,
        ]);
        PaOrder::factory()->create([
            'pa_number' => 'PA-EXPORT-QC-PENDING',
            'current_officer_id' => $officer->id,
            'current_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
        ]);
        PaOrder::factory()->create([
            'pa_number' => 'PA-EXPORT-QC-REJECTED',
            'current_officer_id' => $officer->id,
            'current_status' => PaOrder::QC_STATUS_REJECTED,
            'qc_status' => PaOrder::QC_STATUS_REJECTED,
        ]);
        PaOrder::factory()->create([
            'pa_number' => 'PA-EXPORT-QC-LAIN',
            'current_officer_id' => $otherOfficer->id,
            'current_status' => PaOrder::QC_STATUS_PASSED,
            'qc_status' => PaOrder::QC_STATUS_PASSED,
        ]);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=');
        Storage::disk('public')->put('evidence/PA-EXPORT-QC-001/ont_depan.png', $png);
        Evidence::create([
            'pa_id' => $paOrder->id,
            'type' => 'ont_depan',
            'file_path' => 'evidence/PA-EXPORT-QC-001/ont_depan.png',
            'uploaded_by' => $admin->id,
        ]);

        $response = $this->actingAs($admin)
            ->get(route('admin.qc.export', ['officer_id' => $officer->id]))
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $path = tempnam(sys_get_temp_dir(), 'qc-export-test-') . '.xlsx';
        file_put_contents($path, $response->streamedContent());
        $sheet = IOFactory::load($path)->getActiveSheet();

        $this->assertSame('No PA', $sheet->getCell('A4')->getValue());
        $this->assertSame('ID Pelanggan', $sheet->getCell('B4')->getValue());
        $this->assertSame('Nama Pelanggan', $sheet->getCell('C4')->getValue());
        $this->assertSame('PA-EXPORT-QC-001', $sheet->getCell('A5')->getValue());
        $this->assertSame('CUST-EXPORT-QC-001', $sheet->getCell('B5')->getValue());
        $this->assertSame('Pelanggan Export QC', $sheet->getCell('C5')->getValue());
        $this->assertCount(1, $sheet->getDrawings());
        $this->assertStringContainsString('Total PA lolos QC: 1', $sheet->getCell('A2')->getValue() ?? '');
        $this->assertNull($sheet->getCell('A6')->getValue());
        @unlink($path);
    }
}
