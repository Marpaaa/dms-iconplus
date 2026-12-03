<?php

namespace Tests\Feature;

use App\Models\Evidence;
use App\Models\PaOrder;
use Database\Seeders\PopulateMissingPaEvidenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PopulateMissingPaEvidenceSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_fills_existing_non_kendala_pas_without_overwriting_existing_photos(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('evidence/existing.jpg', 'existing photo');

        $readyPa = PaOrder::factory()->create([
            'current_status' => PaOrder::STATUS_DONE,
            'qc_status' => PaOrder::QC_STATUS_PENDING,
            'kwh_status' => 'ADA',
        ]);
        Evidence::create([
            'pa_id' => $readyPa->id,
            'type' => 'k3_awal',
            'file_path' => 'evidence/existing.jpg',
            'uploaded_at' => now(),
        ]);
        $approvedPa = PaOrder::factory()->create([
            'current_status' => PaOrder::QC_STATUS_PASSED,
            'qc_status' => PaOrder::QC_STATUS_PASSED,
            'kwh_status' => 'TIDAK_DITEMUKAN',
        ]);
        $kendalaPa = PaOrder::factory()->create([
            'current_status' => PaOrder::STATUS_KENDALA,
            'qc_status' => null,
        ]);

        $this->seed(PopulateMissingPaEvidenceSeeder::class);
        $this->seed(PopulateMissingPaEvidenceSeeder::class);

        foreach ([$readyPa, $approvedPa] as $paOrder) {
            $paOrder->refresh();
            $this->assertSame([], $paOrder->missingRequiredEvidence());
            $this->assertSame(count(PaOrder::requiredEvidenceLabels()), $paOrder->evidences()->count());

            foreach ($paOrder->evidences as $evidence) {
                Storage::disk('public')->assertExists($evidence->file_path);
                $contents = Storage::disk('public')->get($evidence->file_path);
                if ($evidence->file_path === 'evidence/existing.jpg') {
                    $this->assertSame('existing photo', $contents);
                } else {
                    $this->assertStringContainsString('DUMMY - NOT REAL EVIDENCE', $contents);
                }
            }
        }

        $this->assertSame('existing photo', Storage::disk('public')->get('evidence/existing.jpg'));
        $this->assertSame(0, $kendalaPa->evidences()->count());
        $this->assertSame(3, PaOrder::count());
    }
}
