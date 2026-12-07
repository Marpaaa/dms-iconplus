<?php

namespace Tests\Feature;

use App\Models\Officer;
use App\Models\BastDocument;
use App\Models\PaOrder;
use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class PaymentAndMonitoringFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_invalid_payment_batch_rolls_back(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => 'admin'])->id,
            'is_active' => true,
        ]);
        $officer = Officer::factory()->create(['is_active' => true]);
        $paOrder = PaOrder::factory()->create([
            'current_status' => PaOrder::STATUS_DONE,
            'current_officer_id' => $officer->id,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
            'payment_status' => 'BAST_CREATED',
        ]);

        $this->actingAs($admin)
            ->from(route('admin.payments.index'))
            ->post(route('admin.payments.batches.store'), [
                'officer_id' => $officer->id,
                'pa_ids' => [$paOrder->id],
            ])
            ->assertRedirect(route('admin.payments.index'))
            ->assertSessionHasErrors('pa_ids');

        $this->assertDatabaseCount('payment_batches', 0);
        $this->assertDatabaseCount('payment_items', 0);
    }

    public function test_legacy_status_form_cannot_mark_payment_paid_without_payment_batch(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => 'admin'])->id,
            'is_active' => true,
        ]);
        $paOrder = PaOrder::factory()->create([
            'current_status' => PaOrder::STATUS_DONE,
            'payment_status' => 'BAST_CREATED',
        ]);

        $this->actingAs($admin)
            ->from(route('admin.payments.index'))
            ->post(route('admin.payments.update', $paOrder), ['payment_status' => 'PAID'])
            ->assertRedirect(route('admin.payments.index'))
            ->assertSessionHasErrors('payment_status');

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'payment_status' => 'BAST_CREATED',
            'current_status' => PaOrder::STATUS_DONE,
        ]);
        $this->assertDatabaseCount('payment_batches', 0);
    }

    public function test_legacy_payment_status_correction_creates_audit_log(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::firstOrCreate(['name' => 'admin'])->id,
            'is_active' => true,
        ]);
        $paOrder = PaOrder::factory()->create([
            'current_status' => PaOrder::STATUS_DONE,
            'payment_status' => 'BAST_CREATED',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.payments.update', $paOrder), [
                'payment_status' => 'REJECTED',
                'payment_note' => 'Bukti transaksi perlu diverifikasi.',
            ])
            ->assertRedirect(route('admin.payments.index'));

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'payment_status_updated',
            'entity' => 'PaOrder',
            'entity_id' => $paOrder->id,
        ]);
    }

    public function test_admin_can_manage_payment_and_monitoring(): void
    {
        Storage::fake('local');
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $petugasRole = Role::firstOrCreate(['name' => 'petugas']);

        $admin = User::factory()->create([
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);

        $region = Region::create([
            'kabupaten_kota' => 'Garut',
            'kecamatan' => 'Tarogong',
            'kelurahan' => 'Tarogong Kidul',
        ]);

        $officer = Officer::factory()->create([
            'user_id' => User::factory()->create(['role_id' => $petugasRole->id, 'is_active' => true])->id,
            'region_id' => $region->id,
            'is_active' => true,
        ]);
        $bastDocument = BastDocument::create([
            'nomor_bast' => '0001/BAST/GARUT/' . now()->year,
            'region_id' => $region->id,
            'created_by' => $admin->id,
            'tanggal' => now()->toDateString(),
            'status' => 'FINAL',
        ]);

        $paOrder = PaOrder::factory()->create([
            'pa_number' => 'PA-PAY-001',
            'customer_id' => 'CUST-PAY-001',
            'customer_name' => 'Customer Payment',
            'region_id' => $region->id,
            'current_status' => PaOrder::QC_STATUS_PASSED,
            'current_officer_id' => $officer->id,
            'qc_status' => 'PASSED',
            'payment_status' => null,
            'bast_document_id' => null,
        ]);
        $secondPaOrder = PaOrder::factory()->create([
            'pa_number' => 'PA-PAY-002',
            'customer_id' => 'CUST-PAY-002',
            'customer_name' => 'Customer Payment 2',
            'region_id' => $region->id,
            'current_status' => PaOrder::QC_STATUS_PASSED,
            'current_officer_id' => $officer->id,
            'qc_status' => 'PASSED',
            'payment_status' => null,
            'bast_document_id' => null,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.payments.index', ['officer_id' => $officer->id]))
            ->assertOk()
            ->assertSee('Pembayaran per Petugas')
            ->assertSee('CUST-PAY-001')
            ->assertSee('CUST-PAY-002')
            ->assertSee('Rp 80.000')
            ->assertSee('Export Petugas')
            ->assertDontSee('Riwayat dari tanggal')
            ->assertDontSee('Sampai tanggal')
            ->assertDontSee('per halaman')
            ->assertDontSee('Tanggal pembayaran')
            ->assertDontSee('Referensi transaksi')
            ->assertDontSee('Bukti transfer')
            ->assertDontSee('Catatan batch')
            ->assertDontSee('Riwayat pembayaran lunas');

        $unpaidExport = $this->actingAs($admin)
            ->get(route('admin.payments.export', ['officer_id' => $officer->id]))
            ->assertOk();
        $exportPath = tempnam(sys_get_temp_dir(), 'payment-export') . '.xlsx';
        file_put_contents($exportPath, $unpaidExport->streamedContent());
        $workbook = IOFactory::load($exportPath);
        $this->assertSame(['Detail PA', 'Rekap Pembayaran'], $workbook->getSheetNames());

        $detailSheet = $workbook->getSheetByName('Detail PA');
        $this->assertSame(2, $detailSheet->getCell('B3')->getValue());
        $this->assertSame(40000, $detailSheet->getCell('D3')->getValue());
        $this->assertSame('=B3*D3', $detailSheet->getCell('F3')->getValue());
        $this->assertSame('PA-PAY-001', $detailSheet->getCell('A6')->getValue());
        $this->assertSame('CUST-PAY-001', $detailSheet->getCell('B6')->getValue());
        $this->assertSame('Customer Payment', $detailSheet->getCell('C6')->getValue());
        $this->assertSame('PA-PAY-002', $detailSheet->getCell('A7')->getValue());

        $summarySheet = $workbook->getSheetByName('Rekap Pembayaran');
        $this->assertStringContainsString('Pembayaran Freelance Dismantle', $summarySheet->getCell('A1')->getValue());
        $this->assertStringContainsString('2 ONT + Dus', $summarySheet->getCell('A1')->getValue());
        $this->assertSame('AREA', $summarySheet->getCell('A2')->getValue());
        $this->assertSame('NO. REKENING', $summarySheet->getCell('F2')->getValue());
        $this->assertSame('BANK', $summarySheet->getCell('G2')->getValue());
        $this->assertSame('PEMILIK REKENING', $summarySheet->getCell('H2')->getValue());
        $this->assertSame('GARUT', $summarySheet->getCell('A3')->getValue());
        $this->assertSame($officer->name, $summarySheet->getCell('B3')->getValue());
        $this->assertSame(2, $summarySheet->getCell('C3')->getValue());
        $this->assertSame(40000, $summarySheet->getCell('D3')->getValue());
        $this->assertSame('=C3*D3', $summarySheet->getCell('E3')->getValue());
        $this->assertNull($summarySheet->getCell('F3')->getValue());
        $this->assertNull($summarySheet->getCell('G3')->getValue());
        $this->assertNull($summarySheet->getCell('H3')->getValue());
        $this->assertSame('Garut Total', $summarySheet->getCell('B4')->getValue());
        $this->assertSame('Grand Total', $summarySheet->getCell('A5')->getValue());
        $this->assertSame('=C4', $summarySheet->getCell('C5')->getValue());
        $this->assertSame('=E4', $summarySheet->getCell('E5')->getValue());
        $workbook->disconnectWorksheets();
        @unlink($exportPath);

        $this->actingAs($admin)
            ->post(route('admin.payments.batches.store'), [
                'officer_id' => $officer->id,
                'pa_ids' => [$paOrder->id, $secondPaOrder->id],
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('pa_orders', [
            'id' => $paOrder->id,
            'payment_status' => 'PAID',
            'current_status' => PaOrder::QC_STATUS_PASSED,
        ]);
        $this->assertDatabaseHas('payment_batches', [
            'payment_date' => now()->toDateString(),
            'method' => 'OTHER',
            'reference_no' => null,
            'proof_path' => '',
            'notes' => null,
            'created_by' => $admin->id,
        ]);
        $this->assertDatabaseHas('payment_items', [
            'pa_id' => $paOrder->id,
            'amount' => '40000.00',
        ]);
        $this->assertDatabaseHas('payment_items', [
            'pa_id' => $secondPaOrder->id,
            'amount' => '40000.00',
        ]);
        $this->assertDatabaseHas('status_logs', [
            'pa_id' => $paOrder->id,
            'to_status' => PaOrder::QC_STATUS_PASSED,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'payment_batch_created',
            'entity' => 'PaymentBatch',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.payments.index', ['officer_id' => $officer->id]))
            ->assertOk()
            ->assertDontSee('PA-PAY-001')
            ->assertDontSee('CUST-PAY-001');

        $this->actingAs($admin)
            ->get(route('admin.monitoring.index'))
            ->assertOk()
            ->assertSee('Control Tower')
            ->assertSee('Sudah dibayar')
            ->assertSee('BAST diterbitkan');
    }
}
