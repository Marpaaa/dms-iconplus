<?php

namespace App\Jobs;

use App\Contracts\AddressGeocoder;
use App\Exceptions\GeocodingConfigurationException;
use App\Exceptions\GeocodingQuotaException;
use App\Models\PaOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class GeocodePaAddress implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public int $paOrderId) {}

    public function backoff(): array
    {
        return [10, 60, 180];
    }

    /**
     * Antrekan hanya bila API key sudah ada. Tanpa key, PA tetap PENDING
     * dan tidak berubah menjadi FAILED hanya karena fitur belum aktif.
     * PA FAILED tidak diantrekan ulang otomatis kecuali $force dipakai
     * setelah alamatnya diubah admin.
     */
    public static function queueIfConfigured(PaOrder $paOrder, int $delaySeconds = 0, bool $force = false): bool
    {
        if ((blank(config('services.geoapify.key')) && blank(config('services.google_maps.key')))
            || blank($paOrder->address)
            || (is_numeric($paOrder->latitude) && is_numeric($paOrder->longitude))
            || (! $force && $paOrder->geocode_status === PaOrder::GEOCODE_STATUS_FAILED)) {
            return false;
        }

        if ($paOrder->geocode_status !== PaOrder::GEOCODE_STATUS_PENDING || filled($paOrder->geocode_error)) {
            $paOrder->update([
                'geocode_status' => PaOrder::GEOCODE_STATUS_PENDING,
                'geocode_error' => null,
            ]);
        }

        self::dispatch($paOrder->id)->delay(now()->addSeconds(max(0, $delaySeconds)));

        return true;
    }

    public function handle(AddressGeocoder $geocoder): void
    {
        $paOrder = PaOrder::with('region')->find($this->paOrderId);
        if (! $paOrder) {
            return;
        }

        if (is_numeric($paOrder->latitude) && is_numeric($paOrder->longitude)) {
            return;
        }

        if (blank($paOrder->address)) {
            $this->markFailed($paOrder, 'Alamat pelanggan belum diisi.');

            return;
        }

        // Alamat yang persis sama memakai koordinat PA lain yang sudah
        // ditemukan, jadi tidak membakar kuota API untuk hasil yang sama.
        $cached = $this->findCachedCoordinates($paOrder);
        if ($cached) {
            $paOrder->update([
                'latitude' => $cached->latitude,
                'longitude' => $cached->longitude,
                'geocode_status' => $cached->geocode_status,
                'geocode_error' => $cached->geocode_error,
            ]);

            return;
        }

        try {
            $coordinates = $geocoder->geocode($paOrder);
        } catch (GeocodingQuotaException $exception) {
            $paOrder->update([
                'geocode_status' => PaOrder::GEOCODE_STATUS_PENDING,
                'geocode_error' => $exception->getMessage(),
            ]);
            $this->release($exception->retryAfterSeconds);

            return;
        } catch (GeocodingConfigurationException $exception) {
            $this->markFailed($paOrder, $exception->getMessage());

            return;
        }

        if ($coordinates === null) {
            $this->markFailed($paOrder, 'Alamat tidak menghasilkan koordinat. Periksa alamat atau isi koordinat secara manual.');

            return;
        }

        $paOrder->update([
            'latitude' => $coordinates['lat'],
            'longitude' => $coordinates['lng'],
            'geocode_status' => $coordinates['status'] ?? PaOrder::GEOCODE_STATUS_OK,
            'geocode_error' => $coordinates['message'] ?? null,
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        $paOrder = PaOrder::find($this->paOrderId);
        if (! $paOrder || (is_numeric($paOrder->latitude) && is_numeric($paOrder->longitude))) {
            return;
        }

        $this->markFailed($paOrder, $exception?->getMessage() ?: 'Pemrosesan geocoding gagal setelah beberapa percobaan.');
    }

    private function findCachedCoordinates(PaOrder $paOrder): ?PaOrder
    {
        $query = PaOrder::query()
            ->whereKeyNot($paOrder->id)
            ->where('address', $paOrder->address)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->whereIn('geocode_status', [PaOrder::GEOCODE_STATUS_OK, PaOrder::GEOCODE_STATUS_REVIEW]);

        foreach (['wilayah', 'kecamatan', 'kelurahan'] as $field) {
            if (filled($paOrder->{$field})) {
                $query->where($field, $paOrder->{$field});
            } else {
                $query->whereNull($field);
            }
        }

        return $query->orderByRaw(
            "CASE WHEN geocode_status = ? THEN 0 ELSE 1 END",
            [PaOrder::GEOCODE_STATUS_OK]
        )->first();
    }

    private function markFailed(PaOrder $paOrder, string $reason): void
    {
        $paOrder->update([
            'geocode_status' => PaOrder::GEOCODE_STATUS_FAILED,
            'geocode_error' => mb_substr($reason, 0, 2000),
        ]);
    }
}
