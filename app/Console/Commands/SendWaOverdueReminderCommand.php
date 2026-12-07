<?php

namespace App\Console\Commands;

use App\Models\Officer;
use App\Models\PaOrder;
use App\Services\WhatsappReminderService;
use Illuminate\Console\Command;

class SendWaOverdueReminderCommand extends Command
{
    protected $signature = 'reminders:wa-overdue {--days=2} {--region-id=}';

    protected $description = 'Kirim reminder WhatsApp untuk PA yang sudah terlewat target assigned/overdue';

    public function handle(WhatsappReminderService $service): int
    {
        $days = max(1, (int) $this->option('days'));
        $regionId = $this->option('region-id');

        $query = Officer::query()
            ->where('is_active', true)
            ->whereNotNull('phone')
            ->whereHas('currentPaOrders', function ($q) use ($days) {
                $q->whereIn('current_status', [PaOrder::STATUS_ASSIGNED, PaOrder::STATUS_ON_PROGRESS])
                    ->whereDate('assigned_date', '<=', now()->subDays($days)->toDateString());
            });

        if ($regionId) {
            $query->where('region_id', $regionId);
        }

        $officers = $query->with([
            'user',
            'region',
            'currentPaOrders' => function ($q) use ($days) {
                $q->whereIn('current_status', [PaOrder::STATUS_ASSIGNED, PaOrder::STATUS_ON_PROGRESS])
                    ->whereDate('assigned_date', '<=', now()->subDays($days)->toDateString())
                    ->orderBy('assigned_date')
                    ->orderBy('pa_number');
            },
        ])->get();
        $sent = 0;

        foreach ($officers as $officer) {
            $status = $service->send(
                $officer,
                $service->buildPaListMessage($officer->currentPaOrders),
                $officer->region?->kabupaten_kota,
                $officer->currentPaOrders->count()
            );

            if ($status !== null) {
                $sent++;
            }
        }

        $this->info("Reminder WhatsApp dikirim ke {$sent} petugas.");

        return self::SUCCESS;
    }
}
