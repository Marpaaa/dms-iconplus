<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Wilayah ada di dalam KP tapi entitasnya beda: hanya untuk grouping
        // PA dan petugas. Kolom kantor_perwakilan_id ditambahkan oleh
        // migration create_kantor_perwakilan_and_link_tables.
        Schema::create('regions', function (Blueprint $table) {
            $table->id();
            $table->string('kabupaten_kota');
            $table->string('kecamatan')->nullable();
            $table->string('kelurahan')->nullable();
            $table->timestamps();

            $table->index('kabupaten_kota');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('regions');
    }
};
