<?php

namespace Database\Seeders;

use App\Models\Evidence;
use App\Models\PaOrder;
use Illuminate\Database\Seeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Fills missing photo evidence on existing non-kendala PAs with marked
 * placeholders. Run only on a local/test prototype database.
 */
class PopulateMissingPaEvidenceSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local') && ! app()->environment('testing')) {
            throw new RuntimeException('Placeholder evidence may only be created locally or in tests.');
        }

        $disk = Storage::disk('public');

        PaOrder::query()
            ->where('current_status', '!=', PaOrder::STATUS_KENDALA)
            ->chunkById(100, function (Collection $paOrders) use ($disk): void {
                foreach ($paOrders as $paOrder) {
                    $existingEvidence = $paOrder->evidences()->get()->keyBy('type');

                    foreach (PaOrder::requiredEvidenceLabels() as $type => $label) {
                        $evidence = $existingEvidence->get($type);
                        if ($evidence && $disk->exists($evidence->file_path)) {
                            continue;
                        }

                        $filePath = \sprintf(
                            'evidence/pa-%d/dummy-%s.svg',
                            $paOrder->getKey(),
                            Str::slug($type)
                        );

                        if ($disk->exists($filePath)) {
                            if (! str_contains($disk->get($filePath), 'DUMMY - NOT REAL EVIDENCE')) {
                                throw new RuntimeException("Refusing to overwrite non-dummy file {$filePath}.");
                            }
                        } elseif (! $disk->put($filePath, $this->dummyEvidenceSvg($label, (int) $paOrder->getKey()))) {
                            throw new RuntimeException("Unable to write placeholder evidence for PA {$paOrder->getKey()}.");
                        }

                        if ($evidence) {
                            $evidence->update(['file_path' => $filePath]);
                        } else {
                            $evidence = Evidence::create([
                                'pa_id' => $paOrder->getKey(),
                                'type' => $type,
                                'file_path' => $filePath,
                                'uploaded_by' => null,
                                'uploaded_at' => now(),
                            ]);
                        }

                        $existingEvidence->put($type, $evidence);
                    }
                }
            });
    }

    private function dummyEvidenceSvg(string $label, int $paId): string
    {
        $safeLabel = htmlspecialchars($label, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="900" viewBox="0 0 1200 900" role="img" aria-label="DUMMY - NOT REAL EVIDENCE: {$safeLabel}">
  <rect width="1200" height="900" fill="#e0f2fe"/>
  <rect x="70" y="70" width="1060" height="760" rx="32" fill="#ffffff"/>
  <rect x="110" y="110" width="980" height="680" rx="24" fill="#dbeafe"/>
  <text x="600" y="290" text-anchor="middle" fill="#b91c1c" font-size="82" font-family="Arial" font-weight="800">DUMMY</text>
  <text x="600" y="360" text-anchor="middle" fill="#991b1b" font-size="34" font-family="Arial" font-weight="700">NOT REAL EVIDENCE - PROTOTYPE ONLY</text>
  <text x="600" y="500" text-anchor="middle" fill="#0f172a" font-size="38" font-family="Arial" font-weight="700">{$safeLabel}</text>
  <text x="600" y="570" text-anchor="middle" fill="#475569" font-size="25" font-family="Arial">PA ID {$paId}</text>
  <text x="600" y="700" text-anchor="middle" fill="#b91c1c" font-size="25" font-family="Arial" font-weight="700">DUMMY - NOT FOR CUSTOMER OR BAST USE</text>
</svg>
SVG;
    }
}
