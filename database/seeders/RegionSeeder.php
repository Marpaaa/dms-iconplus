<?php

namespace Database\Seeders;

use App\Models\KantorPerwakilan;
use App\Models\Region;
use Illuminate\Database\Seeder;

class RegionSeeder extends Seeder
{
    /** Seed all regencies and cities in West Java with their assigned KP. */
    public function run(): void
    {
        $offices = [
            'KP Bandung' => ['kode' => 'BDG', 'lat' => -6.9175, 'lng' => 107.6191],
            'KP Cirebon' => ['kode' => 'CRB', 'lat' => -6.7063, 'lng' => 108.5570],
            'KP Tasikmalaya' => ['kode' => 'TSM', 'lat' => -7.3274, 'lng' => 108.2207],
        ];

        $regions = [
            'KP Bandung' => [
                'Kota Bandung',
                'Kab. Bandung',
                'Kab. Bandung Barat',
                'Kota Cimahi',
                'Kota Bogor',
                'Kab. Bogor',
                'Kab. Purwakarta',
                'Kab. Karawang',
                'Kab. Subang',
                'Kab. Sukabumi',
                'Kota Sukabumi',
                'Kab. Cianjur',
            ],
            'KP Cirebon' => [
                'Kab. Sumedang',
                'Kota Cirebon',
                'Kab. Cirebon',
                'Kab. Indramayu',
                'Kab. Kuningan',
                'Kab. Majalengka',
            ],
            'KP Tasikmalaya' => [
                'Kota Tasikmalaya',
                'Kab. Tasikmalaya',
                'Kab. Ciamis',
                'Kab. Garut',
                'Kab. Pangandaran',
                'Kota Banjar',
                'Kota Bekasi',
                'Kab. Bekasi',
                'Kota Depok',
            ],
        ];

        foreach ($regions as $kpName => $kabupatenKotaList) {
            $office = KantorPerwakilan::firstOrCreate(
                ['nama' => $kpName],
                [
                    'kode' => $offices[$kpName]['kode'],
                    'latitude' => $offices[$kpName]['lat'],
                    'longitude' => $offices[$kpName]['lng'],
                ]
            );

            foreach ($kabupatenKotaList as $kabupatenKota) {
                $region = Region::firstOrCreate(
                    ['kabupaten_kota' => $kabupatenKota],
                    ['kantor_perwakilan_id' => $office->id]
                );

                if ($region->kantor_perwakilan_id !== $office->id) {
                    $region->update(['kantor_perwakilan_id' => $office->id]);
                }
            }
        }
    }
}
