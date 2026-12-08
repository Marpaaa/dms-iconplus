<?php

namespace App\Services;

use App\Contracts\AddressGeocoder;
use App\Exceptions\GeocodingConfigurationException;
use App\Models\PaOrder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoogleMapsAddressGeocoder implements AddressGeocoder
{
    public function geocode(PaOrder $paOrder): ?array
    {
        $apiKey = config('services.google_maps.key');

        if (blank($apiKey)) {
            throw new GeocodingConfigurationException('GOOGLE_MAPS_API_KEY belum dikonfigurasi.');
        }

        if (blank($paOrder->address)) {
            return null;
        }

        // Hanya alamat dan wilayah yang dikirim ke Google. Nama, nomor
        // telepon, nomor PA, ID pelanggan, dan ID PLN tidak ikut dikirim.
        $address = collect([
            $paOrder->address,
            $paOrder->kelurahan_display,
            $paOrder->kecamatan_display,
            $paOrder->kabupaten_display,
            'Indonesia',
        ])->filter(fn ($part) => filled($part))->unique()->implode(', ');

        $this->reserveMonthlyQuota();

        $response = Http::acceptJson()
            ->timeout(15)
            ->get(config('services.google_maps.geocoding_url'), [
                'address' => $address,
                'key' => $apiKey,
                'region' => 'id',
                'language' => 'id',
            ]);

        if ($response->status() === 429 || $response->serverError()) {
            throw new RuntimeException('Layanan geocoding sedang sibuk; antrean akan mencoba lagi.');
        }

        if ($response->failed()) {
            throw new GeocodingConfigurationException('Layanan geocoding menolak permintaan. Periksa API key dan pembatasannya.');
        }

        $payload = $response->json();
        $status = $payload['status'] ?? 'UNKNOWN_ERROR';

        if ($status === 'ZERO_RESULTS') {
            return null;
        }

        if (in_array($status, ['REQUEST_DENIED', 'INVALID_REQUEST'], true)) {
            throw new GeocodingConfigurationException('Geocoding ditolak Google (' . $status . '). Periksa API key, API yang diaktifkan, dan pembatasan key.');
        }

        if ($status !== 'OK') {
            throw new RuntimeException('Layanan geocoding mengembalikan status ' . $status . '.');
        }

        $result = $payload['results'][0] ?? null;
        $location = is_array($result) ? ($result['geometry']['location'] ?? null) : null;
        if (! is_array($location)
            || ! is_numeric($location['lat'] ?? null)
            || ! is_numeric($location['lng'] ?? null)) {
            throw new RuntimeException('Layanan geocoding tidak mengembalikan koordinat yang valid.');
        }

        $latitude = (float) $location['lat'];
        $longitude = (float) $location['lng'];

        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            throw new RuntimeException('Layanan geocoding mengembalikan koordinat di luar rentang.');
        }

        $locationType = $result['geometry']['location_type'] ?? null;
        $needsReview = ($result['partial_match'] ?? false) === true
            || in_array($locationType, ['APPROXIMATE', 'GEOMETRIC_CENTER'], true);

        return [
            'lat' => $latitude,
            'lng' => $longitude,
            'status' => $needsReview ? PaOrder::GEOCODE_STATUS_REVIEW : PaOrder::GEOCODE_STATUS_OK,
            'message' => $needsReview
                ? 'Koordinat hasil geocoding masih perkiraan dari alamat/wilayah. Periksa titiknya dan koreksi manual bila perlu.'
                : null,
        ];
    }

    private function reserveMonthlyQuota(): void
    {
        $limit = (int) config('services.google_maps.geocoding_monthly_limit', 9000);
        if ($limit <= 0) {
            return;
        }

        $key = 'google_maps_geocoding_usage_' . now()->format('Y_m');
        Cache::add($key, 0, now()->addMonthNoOverflow()->startOfMonth()->addDay());
        $used = Cache::increment($key);

        if ($used > $limit) {
            Cache::decrement($key);

            throw new GeocodingConfigurationException(
                'Batas geocoding bulanan aplikasi (' . number_format($limit, 0, ',', '.') . ' alamat) sudah tercapai. Coba lagi bulan berikutnya atau naikkan batas setelah memeriksa kuota Google.'
            );
        }
    }
}
