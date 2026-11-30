<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Wilayah PA kini diisi manual sebagai teks di PA itu sendiri
     * (wilayah/kecamatan/kelurahan), bukan lagi menunjuk baris Region.
     * Kolom region_id tetap ada untuk data lama.
     */
    public function up(): void
    {
        Schema::table('pa_orders', function (Blueprint $table) {
            $table->string('wilayah')->nullable()->after('region_id');
            $table->string('kecamatan')->nullable()->after('wilayah');
            $table->string('kelurahan')->nullable()->after('kecamatan');
        });
    }

    public function down(): void
    {
        Schema::table('pa_orders', function (Blueprint $table) {
            $table->dropColumn(['wilayah', 'kecamatan', 'kelurahan']);
        });
    }
};
