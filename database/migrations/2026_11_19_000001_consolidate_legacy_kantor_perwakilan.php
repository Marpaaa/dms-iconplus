<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $legacyOffices = [
            'DUMMY-BDG' => 'BDG',
            'DUMMY-BGR' => 'BDG',
            'DUMMY-BKS' => 'TSM',
            'DUMMY-PWK' => 'BDG',
            'DUMMY-CRB' => 'CRB',
            'DUMMY-TSM' => 'TSM',
            'DUMMY-SKB' => 'BDG',
        ];

        if (! DB::table('kantor_perwakilan')->whereIn('kode', array_keys($legacyOffices))->exists()) {
            return;
        }

        $offices = [
            'BDG' => [
                'nama' => 'KP Bandung',
                'latitude' => -6.9175,
                'longitude' => 107.6191,
                'regions' => [
                    'Bandung', 'Kota Bandung', 'Kab. Bandung', 'Kab. Bandung Barat', 'Kota Cimahi',
                    'Kota Bogor', 'Kab. Bogor', 'Kab. Purwakarta', 'Kab. Karawang', 'Kab. Subang',
                    'Kab. Sukabumi', 'Kota Sukabumi', 'Kab. Cianjur',
                ],
            ],
            'CRB' => [
                'nama' => 'KP Cirebon',
                'latitude' => -6.7063,
                'longitude' => 108.5570,
                'regions' => [
                    'Kab. Sumedang', 'Kota Cirebon', 'Kab. Cirebon', 'Kab. Indramayu',
                    'Kab. Kuningan', 'Kab. Majalengka',
                ],
            ],
            'TSM' => [
                'nama' => 'KP Tasikmalaya',
                'latitude' => -7.3274,
                'longitude' => 108.2207,
                'regions' => [
                    'Tasikmalaya', 'Kota Tasikmalaya', 'Kab. Tasikmalaya', 'Kab. Ciamis',
                    'Kab. Garut', 'Kab. Pangandaran', 'Kota Banjar', 'Kota Bekasi',
                    'Kab. Bekasi', 'Kota Depok',
                ],
            ],
        ];

        DB::transaction(function () use ($legacyOffices, $offices) {
            $officeIds = [];
            foreach ($offices as $code => $data) {
                $office = DB::table('kantor_perwakilan')->where('kode', $code)->first();
                if ($office) {
                    DB::table('kantor_perwakilan')->where('id', $office->id)->update([
                        'nama' => $data['nama'],
                        'latitude' => $office->latitude ?? $data['latitude'],
                        'longitude' => $office->longitude ?? $data['longitude'],
                        'updated_at' => now(),
                    ]);
                    $officeIds[$code] = $office->id;

                    continue;
                }

                $officeIds[$code] = DB::table('kantor_perwakilan')->insertGetId([
                    'kode' => $code,
                    'nama' => $data['nama'],
                    'latitude' => $data['latitude'],
                    'longitude' => $data['longitude'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            foreach ($legacyOffices as $legacyCode => $targetCode) {
                $legacyOffice = DB::table('kantor_perwakilan')->where('kode', $legacyCode)->first();
                if (! $legacyOffice) {
                    continue;
                }

                foreach (['regions', 'officers', 'pa_orders', 'fat_points', 'bast_documents'] as $table) {
                    DB::table($table)
                        ->where('kantor_perwakilan_id', $legacyOffice->id)
                        ->update(['kantor_perwakilan_id' => $officeIds[$targetCode]]);
                }

                DB::table('kantor_perwakilan')->where('id', $legacyOffice->id)->delete();
            }

            foreach ($offices as $code => $data) {
                $regionIds = DB::table('regions')
                    ->whereIn('kabupaten_kota', $data['regions'])
                    ->pluck('id');

                DB::table('regions')
                    ->whereIn('id', $regionIds)
                    ->update([
                        'parent_group' => $data['nama'],
                        'kantor_perwakilan_id' => $officeIds[$code],
                    ]);

                foreach (['officers', 'pa_orders', 'fat_points', 'bast_documents'] as $table) {
                    DB::table($table)
                        ->whereIn('region_id', $regionIds)
                        ->update(['kantor_perwakilan_id' => $officeIds[$code]]);
                }
            }
        });
    }

    public function down(): void
    {
        // Consolidated records cannot be safely split back into the legacy offices.
    }
};
