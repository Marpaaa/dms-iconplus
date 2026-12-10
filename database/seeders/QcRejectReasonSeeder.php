<?php

namespace Database\Seeders;

use App\Models\PaOrder;
use App\Models\QcRejectReason;
use Illuminate\Database\Seeder;

class QcRejectReasonSeeder extends Seeder
{
    public function run(): void
    {
        $codes = [];

        foreach (PaOrder::blueprintQcCategories() as $category => $details) {
            foreach ($details['reasons'] as $code => $label) {
                $codes[] = $code;
                QcRejectReason::updateOrCreate(
                    ['code' => $code],
                    ['category' => $category, 'label' => $label, 'is_active' => true]
                );
            }
        }

        QcRejectReason::query()->whereNotIn('code', $codes)->update(['is_active' => false]);
    }
}
