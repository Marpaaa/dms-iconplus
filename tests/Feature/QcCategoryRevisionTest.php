<?php

namespace Tests\Feature;

use App\Models\Officer;
use App\Models\PaOrder;
use App\Models\QcRejectReason;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class QcCategoryRevisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_rejected_categories_are_the_only_steps_officer_can_revise(): void
    {
        Storage::fake('evidence');
        $adminRole = Role::create(['name' => 'admin']);
        $petugasRole = Role::create(['name' => 'petugas']);
        $admin = User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
        $petugas = User::factory()->create(['role_id' => $petugasRole->id, 'is_active' => true]);
        $officer = Officer::factory()->create(['user_id' => $petugas->id, 'is_active' => true]);
        $reasonA = QcRejectReason::where('code', 'a_apd_tidak_lengkap')->firstOrFail();
        $reasonC = QcRejectReason::where('code', 'c_panjang_tidak_sesuai')->firstOrFail();
        $paOrder = PaOrder::factory()->create([
            'current_officer_id' => $officer->id,
            'current_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
            'close_icrm_step' => 'STEP_6',
        ]);
        $checks = array_fill_keys(array_keys(PaOrder::blueprintQcChecklist()), true);
        $checks['k3_awal'] = false;
        $checks['kabel'] = false;

        $this->actingAs($admin)->post(route('admin.qc.review', $paOrder), [
            'decision' => 'reject',
            'qc_checks' => $checks,
            'qc_failures' => [
                'A' => ['reason_id' => $reasonA->id, 'note' => 'Sepatu tidak terlihat'],
                'C' => ['reason_id' => $reasonC->id, 'note' => 'Panjang kabel salah'],
            ],
        ])->assertRedirect(route('admin.qc.show', $paOrder));

        $paOrder->refresh();
        $this->assertSame(['A', 'C'], $paOrder->failedQcCategories());
        $this->assertSame([1, 3], $paOrder->qcRevisionSteps());

        $this->actingAs($petugas)->post(route('petugas.tasks.start', $paOrder))->assertRedirect();
        $this->actingAs($petugas)
            ->from(route('petugas.tasks.show', $paOrder))
            ->post(route('petugas.tasks.close-icrm', $paOrder), [
                'step_number' => 2,
                'foto_ont_belakang_sn' => UploadedFile::fake()->image('ont.jpg'),
                'serial_number_ont' => 'SN-BARU',
            ])
            ->assertSessionHasErrors('step_number');

        $this->actingAs($petugas)->post(route('petugas.tasks.close-icrm', $paOrder), [
            'step_number' => 1,
            'foto_k3_awal' => UploadedFile::fake()->image('k3.jpg'),
        ])->assertRedirect(route('petugas.tasks.show', $paOrder));

        $this->actingAs($petugas)
            ->from(route('petugas.tasks.show', $paOrder))
            ->post(route('petugas.tasks.close-icrm', $paOrder), [
                'step_number' => 2,
                'foto_ont_belakang_sn' => UploadedFile::fake()->image('ont.jpg'),
                'serial_number_ont' => 'SN-BARU',
            ])
            ->assertSessionHasErrors('step_number');

        $this->actingAs($petugas)->post(route('petugas.tasks.close-icrm', $paOrder), [
            'step_number' => 3,
            'kabel_panjang_meter' => 25,
            'foto_fat_terdekat' => UploadedFile::fake()->image('fat.jpg'),
        ])->assertRedirect(route('petugas.tasks.index'));

        $paOrder->refresh();
        $this->assertSame(PaOrder::BLUEPRINT_STATUS_PENDING_QC, $paOrder->current_status);
        $this->assertSame(PaOrder::QC_STATUS_PENDING, $paOrder->qc_status);
        $this->assertNull($paOrder->qc_reject_details);
    }
}
