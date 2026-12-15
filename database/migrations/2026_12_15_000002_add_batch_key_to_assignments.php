<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assignments', function (Blueprint $table) {
            $table->uuid('batch_key')->nullable()->index()->after('source');
        });

        // Batch lama belum punya penanda. Tandai kelompok assignment
        // terakhir (maks. 10 menit sebelum assignment paling baru, oleh
        // admin yang sama) sebagai batch terakhir agar tombol Salin
        // pesan WhatsApp tetap bisa dipakai sebelum batch baru dibuat.
        $latest = DB::table('assignments')->orderByDesc('id')->first();
        if ($latest) {
            DB::table('assignments')
                ->where('assigned_by', $latest->assigned_by)
                ->whereBetween('created_at', [
                    date('Y-m-d H:i:s', strtotime($latest->created_at) - 600),
                    $latest->created_at,
                ])
                ->update(['batch_key' => (string) Str::uuid()]);
        }
    }

    public function down(): void
    {
        Schema::table('assignments', function (Blueprint $table) {
            $table->dropColumn('batch_key');
        });
    }
};
