<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        // Batch Generate sebelum penanda batch_key ada (termasuk yang
        // masuk lewat daftar PA, bukan upload file) belum tertandai.
        // Tandai kelompok assignment paling baru: berurutan, admin sama,
        // jeda antar-assignment maks. 15 detik (satu proses Generate).
        $latest = DB::table('assignments')->orderByDesc('id')->first();
        if (! $latest) {
            return;
        }

        $rows = DB::table('assignments')
            ->where('assigned_by', $latest->assigned_by)
            ->orderByDesc('id')
            ->get(['id', 'created_at']);

        $ids = [];
        $previousTime = null;
        foreach ($rows as $row) {
            $time = strtotime($row->created_at);
            if ($previousTime !== null && $previousTime - $time > 15) {
                break;
            }
            $ids[] = $row->id;
            $previousTime = $time;
        }

        DB::table('assignments')->whereNotNull('batch_key')->update(['batch_key' => null]);
        DB::table('assignments')->whereIn('id', $ids)->update(['batch_key' => (string) Str::uuid()]);
    }

    public function down(): void
    {
        // Penanda batch tidak dikembalikan.
    }
};
