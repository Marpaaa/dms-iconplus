<?php

use App\Models\PaOrder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('qc_reject_reasons', 'category')) {
            Schema::table('qc_reject_reasons', function (Blueprint $table) {
                $table->string('category', 1)->nullable()->after('id')->index();
            });
        }

        if (! Schema::hasColumn('pa_orders', 'qc_reject_details')) {
            Schema::table('pa_orders', function (Blueprint $table) {
                $table->json('qc_reject_details')->nullable()->after('qc_checklist');
            });
        }

        $codes = [];
        foreach (PaOrder::blueprintQcCategories() as $category => $details) {
            foreach ($details['reasons'] as $code => $label) {
                $codes[] = $code;
                DB::table('qc_reject_reasons')->updateOrInsert(
                    ['code' => $code],
                    [
                        'category' => $category,
                        'label' => $label,
                        'is_active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]
                );
            }
        }

        DB::table('qc_reject_reasons')->whereNotIn('code', $codes)->update(['is_active' => false]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('pa_orders', 'qc_reject_details')) {
            Schema::table('pa_orders', function (Blueprint $table) {
                $table->dropColumn('qc_reject_details');
            });
        }

        if (Schema::hasColumn('qc_reject_reasons', 'category')) {
            Schema::table('qc_reject_reasons', function (Blueprint $table) {
                $table->dropIndex(['category']);
                $table->dropColumn('category');
            });
        }
    }
};
