<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kendala_reasons', function (Blueprint $table) {
            $table->string('kategori', 20)->default('Kendala')->index()->after('label');
        });

        DB::table('kendala_reasons')
            ->whereIn('label', ['Perangkat hilang', 'Perangkat sudah diambil oknum'])
            ->update(['kategori' => 'Anomali']);
    }

    public function down(): void
    {
        Schema::table('kendala_reasons', function (Blueprint $table) {
            $table->dropColumn('kategori');
        });
    }
};
