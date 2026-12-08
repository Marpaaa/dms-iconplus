<?php

namespace App\Services;

use App\Contracts\AddressGeocoder;
use App\Exceptions\GeocodingConfigurationException;
use App\Exceptions\GeocodingQuotaException;
use App\Models\PaOrder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GeoapifyAddressGeocoder implements AddressGeocoder
{
    public function geocode(PaOrder $paOrder): ?array
    {
        $apiKey = config('services.geoapify.key');

        if (blank($apiKey)) {
            throw new GeocodingConfigurationException('GEOAPIFY_API_KEY belum dikonfigurasi.');
        }

        if (blank($paOrder->address)) {
            return null;
        }

        // Hanya alamat dan wilayah yang dikirim. Nama, nomor telepon,
        // nomor PA, ID pelanggan, dan ID PLN tidak ikut dikirim.
        $address = collect([
            $paOrder->address,
            $paOrder->kelurahan_display,
            $paOrder->kecamatan_display,
            $paOrder->kabupaten_display,
            'Indonesia',
        ])->filter(fn ($part) => filled($part))->unique()->implode(', ');

        $this->reserveDailyQuota();

        $response = Http::acceptJson()
            ->timeout(15)
            ->get(config('services.geoapify.geocoding_url'), [
                'text' => $address,
                'format' => 'json',
                'limit' => 1,
                'lang' => 'id',
                'filter' => 'countrycode:id',
                'apiKey' => $apiKey,
            ]);

        if ($response->status() === 429) {
            throw new GeocodingQuotaException(
                'Kuota geocoding Geoapify hari ini sudah habis; antrean dilanjutkan besok.',
                $this->secondsUntilTomorrow()
            );
        }

        if ($response->serverError()) {
            throw new RuntimeException('Layanan geocoding sedang sibuk; antrean akan mencoba lagi.');
        }

        if ($response->failed()) {
            throw new GeocodingConfigurationException('Geoapify menolak permintaan. Periksa API key dan pembatasan IP-nya.');
        }

        $result = $response->json('results.0');
        if (! is_array($result)) {
            return null;
        }

        if (! is_numeric($result['lat'] ?? null) || ! is_numeric($result['lon'] ?? null)) {
            throw new RuntimeException('Geoapify tidak mengembalikan koordinat yang valid.');
        }

        $latitude = (float) $result['lat'];
        $longitude = (float) $result['lon'];
        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            throw new RuntimeException('Geoapify mengembalikan koordinat di luar rentang.');
        }

        $confidence = is_numeric($result['rank']['confidence'] ?? null)
            ? (float) $result['rank']['confidence']
            : 0.0;
        $resultType = $result['result_type'] ?? 'unknown';
        $matchType = $result['rank']['match_type'] ?? null;
        $needsReview = $confidence < 0.8
            || in_array($resultType, ['unknown', 'suburb', 'district', 'postcode', 'city', 'county', 'state', 'country'], true)
            || in_array($matchType, ['match_by_postcode', 'match_by_city_or_disrict', 'match_by_country_or_state'], true);

        return [
            'lat' => $latitude,
            'lng' => $longitude,
            'status' => $needsReview ? PaOrder::GEOCODE_STATUS_REVIEW : PaOrder::GEOCODE_STATUS_OK,
            'message' => $needsReview
                ? 'Koordinat hasil geocoding masih perkiraan dari alamat/wilayah. Periksa titiknya dan koreksi manual bila perlu.'
                : null,
        ];
    }

    private function reserveDailyQuota(): void
    {
        $limit = (int) config('services.geoapify.geocoding_daily_limit', 2500);
        if ($limit <= 0) {
            return;
        }

        $key = 'geoapify_geocoding_usage_' . now()->format('Y_m_d');
        Cache::add($key, 0, now()->addDay()->startOfDay()->addHour());
        $used = Cache::increment($key);

        if ($used > $limit) {
            Cache::decrement($key);

            throw new GeocodingQuotaException(
                'Batas geocoding harian aplikasi (' . number_format($limit, 0, ',', '.') . ' alamat) sudah tercapai; antrean dilanjutkan besok.',
                $this->secondsUntilTomorrow()
            );
        }
    }

    private function secondsUntilTomorrow(): int
    {
        return max(60, now()->diffInSeconds(now()->addDay()->startOfDay()->addMinutes(5)));
    }
}
