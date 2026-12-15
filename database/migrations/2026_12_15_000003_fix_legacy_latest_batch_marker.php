<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        // Perbaikan penanda batch lama: assignment tunggal sesudah batch
        // besar sempat terdeteksi sebagai batch terakhir, padahal yang
        // dimaksud File Batch besar sebelumnya. Hanya jalan bila penanda
        // lama memang cuma berisi 1 assignment.
        $marked = DB::table('assignments')->whereNotNull('batch_key')->get();
        if ($marked->count() !== 1) {
            return;
        }

        $single = $marked->first();
        $rows = DB::table('assignments')
            ->where('assigned_by', $single->assigned_by)
            ->where('id', '<', $single->id)
            ->orderBy('id')
            ->get(['id', 'created_at']);

        // Kelompokkan assignment yang berurutan dengan jeda maks. 10 menit,
        // lalu ambil kelompok terbesar sebagai File Batch lama terakhir.
        $clusters = [];
        $current = [];
        $previousTime = null;
        foreach ($rows as $row) {
            $time = strtotime($row->created_at);
            if ($previousTime !== null && $time - $previousTime > 600) {
                $clusters[] = $current;
                $current = [];
            }
            $current[] = $row->id;
            $previousTime = $time;
        }
        if ($current !== []) {
            $clusters[] = $current;
        }
        if ($clusters === []) {
            return;
        }

        usort($clusters, fn ($a, $b) => count($b) <=> count($a));
        $largest = $clusters[0];
        if (count($largest) <= 1) {
            return;
        }

        DB::table('assignments')->where('id', $single->id)->update(['batch_key' => null]);
        DB::table('assignments')->whereIn('id', $largest)->update(['batch_key' => (string) Str::uuid()]);
    }

    public function down(): void
    {
        // Penanda batch lama tidak dikembalikan; batch baru tetap memakai
        // batch_key masing-masing saat Generate.
    }
};
