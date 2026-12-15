<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sla_settings')) {
            DB::table('sla_settings')->update([
                'sla_days' => 7,
                'aging_green_max' => 2,
                'aging_yellow_max' => 6,
                'aging_orange_max' => 7,
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sla_settings')) {
            DB::table('sla_settings')->update([
                'sla_days' => 14,
                'aging_green_max' => 2,
                'aging_yellow_max' => 6,
                'aging_orange_max' => 13,
                'updated_at' => now(),
            ]);
        }
    }
};
