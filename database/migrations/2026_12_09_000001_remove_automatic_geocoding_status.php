<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pa_orders', function (Blueprint $table) {
            $table->string('geocode_status', 16)->nullable()->default(null)->change();
        });

        DB::table('pa_orders')
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->update([
                'geocode_status' => 'OK',
                'geocode_error' => null,
            ]);

        DB::table('pa_orders')
            ->where(function ($query) {
                $query->whereNull('latitude')->orWhereNull('longitude');
            })
            ->update([
                'geocode_status' => null,
                'geocode_error' => null,
            ]);
    }

    public function down(): void
    {
        DB::table('pa_orders')
            ->whereNull('geocode_status')
            ->update(['geocode_status' => 'PENDING']);

        Schema::table('pa_orders', function (Blueprint $table) {
            $table->string('geocode_status', 16)->default('PENDING')->change();
        });
    }
};
