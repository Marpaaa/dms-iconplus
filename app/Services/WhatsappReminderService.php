<?php

namespace App\Services;

use App\Models\KantorPerwakilan;
use App\Models\Notification;
use App\Models\Officer;
use App\Models\PaOrder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class WhatsappReminderService
{
    public function send(Officer $officer, ?string $message = null, ?string $regionName = null, ?int $target = null): ?string
    {
        $user = $officer->user;
        $phone = $this->normalizePhone($officer->phone);
        $finalMessage = $message ?? $this->buildDefaultMessage($officer, $regionName, $target);

        $waUrl = $phone
            ? 'https://wa.me/' . $phone . '?text=' . urlencode($finalMessage)
            : null;

        $record = Notification::create([
            'user_id' => $user?->id ?? $officer->user_id,
            'channel' => 'whatsapp',
            'message' => $finalMessage,
            'status' => $phone ? 'sent' : 'failed',
            'sent_at' => $phone ? now() : null,
        ]);

        $endpoint = config('services.whatsapp.api_url');
        if ($endpoint && $phone) {
            try {
                Http::timeout(15)->post($endpoint, [
                    'to' => $phone,
                    'message' => $finalMessage,
                    'user_id' => $user?->id ?? $officer->user_id,
                    'notification_id' => $record->id,
                ]);

                $record->update(['status' => 'sent', 'sent_at' => now()]);
            } catch (\Throwable $e) {
                $record->update(['status' => 'failed']);
            }
        }

        return $waUrl;
    }

    /**
     * Format reminder WhatsApp: satu blok detail untuk setiap PA,
     * dipisahkan satu baris kosong. Tidak ada judul atau penutup
     * tambahan supaya daftarnya bisa langsung diteruskan ke petugas.
     */
    public function buildPaListMessage(iterable $paOrders): string
    {
        $blocks = [];

        foreach ($paOrders as $paOrder) {
            $blocks[] = implode("\n", [
                'ID Pelanggan',
                filled($paOrder->customer_id) ? (string) $paOrder->customer_id : '-',
                'ID PLN',
                filled($paOrder->id_pln) ? (string) $paOrder->id_pln : '-',
                'Telepon',
                $this->formatCustomerPhone($paOrder->contact_phone),
                'Nama',
                filled($paOrder->customer_name) ? (string) $paOrder->customer_name : '-',
                'Alamat',
                filled($paOrder->address) ? (string) $paOrder->address : '-',
            ]);
        }

        return implode("\n\n", $blocks);
    }

    /** PA aktif yang masih menjadi tanggung jawab petugas. */
    public function officerActivePaOrders(Officer $officer, ?KantorPerwakilan $office = null): Collection
    {
        $regionIds = $office?->regions()->pluck('regions.id')->all() ?? [];

        return $officer->currentPaOrders()
            ->whereIn('current_status', [
                PaOrder::STATUS_ASSIGNED,
                PaOrder::STATUS_ON_PROGRESS,
                PaOrder::STATUS_KENDALA,
                PaOrder::STATUS_CLOSE_ICRM,
                PaOrder::QC_STATUS_REJECTED,
            ])
            ->when($office, function ($query) use ($office, $regionIds) {
                $query->where(function ($query) use ($office, $regionIds) {
                    $query->where('kantor_perwakilan_id', $office->id);
                    if ($regionIds !== []) {
                        $query->orWhere(function ($query) use ($regionIds) {
                            $query->whereNull('kantor_perwakilan_id')
                                ->whereIn('region_id', $regionIds);
                        });
                    }
                });
            })
            ->orderBy('assigned_date')
            ->orderBy('pa_number')
            ->get();
    }

    public function buildOfficerPaListMessage(Officer $officer, ?KantorPerwakilan $office = null): string
    {
        return $this->buildPaListMessage($this->officerActivePaOrders($officer, $office));
    }

    public function buildDefaultMessage(Officer $officer, ?string $regionName = null, ?int $target = null): string
    {
        $paListMessage = $this->buildOfficerPaListMessage($officer);
        if ($paListMessage !== '') {
            return $paListMessage;
        }

        $remaining = max((int) ($target ?? $officer->daily_target ?? 20), 0);
        $region = $regionName ?: ($officer->region?->kabupaten_kota ?? 'wilayah kerja Anda');

        return "📢 Tugas Deaktivasi Hari Ini\n"
            . "Halo {$officer->name}, terdapat {$remaining} PA yang perlu dikerjakan hari ini.\n"
            . "Silakan akses tugas melalui sistem Deaktivasi ICONNET.\n"
            . "Target hari ini: {$remaining} PA\n"
            . "Wilayah: {$region}\n"
            . "Link: " . url('/my/tasks');
    }

    protected function formatCustomerPhone(?string $phone): string
    {
        $normalized = $this->normalizePhone($phone);

        return $normalized ? '+' . $normalized : '-';
    }

    protected function normalizePhone(?string $phone): ?string
    {
        if (blank($phone)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', (string) $phone);

        if ($digits === '') {
            return null;
        }

        if (Str::startsWith($digits, '0')) {
            return '62' . substr($digits, 1);
        }

        if (! Str::startsWith($digits, '62')) {
            return '62' . $digits;
        }

        return $digits;
    }
}
