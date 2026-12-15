<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('kendala_reasons')
            ->whereIn('label', [
                'Perangkat tidak tersedia',
                'Pelanggan menolak',
                'Kendala teknis',
            ])
            ->delete();

        foreach ([
            'Perangkat hilang',
            'Tidak terdaftar di WA',
            'Perangkat sudah diambil oknum',
            'Pelanggan sudah pindah',
            'Pelanggan sudah pindah dan tidak bisa dihubungi',
            'Pelanggan masih aktif berlangganan',
        ] as $label) {
            DB::table('kendala_reasons')->updateOrInsert(
                ['label' => $label],
                ['is_active' => true, 'updated_at' => now(), 'created_at' => now()]
            );
        }
    }

    public function down(): void
    {
        DB::table('kendala_reasons')
            ->whereIn('label', [
                'Perangkat hilang',
                'Tidak terdaftar di WA',
                'Perangkat sudah diambil oknum',
                'Pelanggan sudah pindah',
                'Pelanggan sudah pindah dan tidak bisa dihubungi',
                'Pelanggan masih aktif berlangganan',
            ])
            ->delete();

        foreach ([
            'Perangkat tidak tersedia',
            'Pelanggan menolak',
            'Kendala teknis',
        ] as $label) {
            DB::table('kendala_reasons')->updateOrInsert(
                ['label' => $label],
                ['is_active' => true, 'updated_at' => now(), 'created_at' => now()]
            );
        }
    }
};
