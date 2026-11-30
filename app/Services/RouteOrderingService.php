<?php

namespace App\Services;

use Illuminate\Support\Collection;

/**
 * Satu-satunya tempat logika urut rute greedy nearest-neighbor.
 * Dipakai di dua tempat: daftar PA Belum Ditugaskan (Auto-Assignment
 * admin, berangkat dari kantor KP) dan daftar tugas petugas (berangkat
 * dari lokasi petugas atau kantor KP-nya). Haversine yang dipakai
 * harus sama di keduanya supaya urutan dan jaraknya konsisten.
 */
class RouteOrderingService
{
    public static function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadiusKm = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $earthRadiusKm * asin(min(1, sqrt($a)));
    }

    /**
     * Urutkan item sebagai rute greedy nearest-neighbor dari titik awal:
     * berangkat dari titik awal, lalu tiap item berikutnya adalah item
     * yang paling dekat dengan item sebelumnya.
     *
     * @param iterable $items
     * @param callable $coordinates fn($item): ?array{lat: float, lng: float}
     * @return Collection item berkoordinat diurutkan greedy; item tanpa
     *  koordinat ditaruh paling akhir dalam urutan semula. Setiap item
     *  mendapat properti dinamis jarak_km (?float, jarak dari titik
     *  sebelumnya di rute) dan jarak_dari_awal (bool, true hanya untuk
     *  item berkoordinat pertama).
     */
    public static function orderByRoute(iterable $items, float $originLat, float $originLng, callable $coordinates): Collection
    {
        $items = collect($items)->values();
        $withCoordinates = $items->filter(fn ($item) => $coordinates($item) !== null)->values();
        $withoutCoordinates = $items->reject(fn ($item) => $coordinates($item) !== null)->values();

        $ordered = collect();
        $currentLat = $originLat;
        $currentLng = $originLng;
        $remaining = $withCoordinates;

        while ($remaining->isNotEmpty()) {
            $nearest = $remaining->sortBy(function ($item) use ($currentLat, $currentLng, $coordinates) {
                $coords = $coordinates($item);

                return static::haversineKm($currentLat, $currentLng, (float) $coords['lat'], (float) $coords['lng']);
            })->first();

            $coords = $coordinates($nearest);
            $nearest->jarak_km = static::haversineKm($currentLat, $currentLng, (float) $coords['lat'], (float) $coords['lng']);
            $nearest->jarak_dari_awal = $ordered->isEmpty();
            $currentLat = (float) $coords['lat'];
            $currentLng = (float) $coords['lng'];
            $ordered->push($nearest);
            $remaining = $remaining->reject(fn ($item) => $item === $nearest)->values();
        }

        foreach ($withoutCoordinates as $item) {
            $item->jarak_km = null;
            $item->jarak_dari_awal = false;
        }

        return $ordered->concat($withoutCoordinates)->values();
    }

    /**
     * Label jarak dalam format Indonesia: di bawah 1 km tampil meter.
     * Null (tanpa koordinat) tampil 'Tanpa koordinat'.
     */
    public static function formatDistance(?float $distanceKm): string
    {
        if ($distanceKm === null) {
            return 'Tanpa koordinat';
        }

        if ($distanceKm < 1) {
            return '±' . number_format((int) round($distanceKm * 1000), 0, ',', '.') . ' m';
        }

        return '±' . number_format($distanceKm, 1, ',', '.') . ' km';
    }
}
