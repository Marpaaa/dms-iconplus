<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PaOrder;
use App\Models\Region;
use App\Models\SlaSetting;
use App\Support\PaginationOptions;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Response;

class AgingReportController extends Controller
{
    /**
     * Blueprint 11.2: warna & prioritas aging diambil dari sla_settings
     * (bisa diubah Super Admin), bukan hardcode di kode.
     */
    public function index(Request $request)
    {
        $this->authorize('viewDashboard');

        $sla = SlaSetting::first() ?? new SlaSetting([
            'sla_days' => 7, 'aging_green_max' => 2, 'aging_yellow_max' => 6, 'aging_orange_max' => 7,
        ]);

        $query = PaOrder::with(['region', 'currentOfficer.user'])
            ->whereNotNull('current_officer_id')
            ->whereNotNull('assigned_date')
            ->whereNotIn('current_status', [PaOrder::STATUS_DONE]);

        if ($request->filled('region_id')) {
            $query->where('region_id', $request->input('region_id'));
        }

        $rows = $query->get()
            ->sortByDesc('aging')
            ->map(fn (PaOrder $pa) => [
                'pa' => $pa,
                'aging' => $pa->aging,
                'priority' => $this->priorityFor($pa->aging, $sla),
            ])
            ->values();

        $perPage = PaginationOptions::resolve($request->query('per_page'), 10);
        $page = max((int) $request->input('page', 1), 1);
        $pagedRows = new LengthAwarePaginator(
            $rows->forPage($page, $perPage),
            $rows->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        $regions = Region::orderBy('kabupaten_kota')->get();

        return view('admin.laporan.aging', [
            'rows' => $pagedRows,
            'allRows' => $rows,
            'sla' => $sla,
            'regions' => $regions,
            'perPage' => $perPage,
        ]);
    }

    public function export()
    {
        $this->authorize('exportReport');

        $sla = SlaSetting::first() ?? new SlaSetting([
            'sla_days' => 7, 'aging_green_max' => 2, 'aging_yellow_max' => 6, 'aging_orange_max' => 7,
        ]);

        $rows = PaOrder::with(['region', 'currentOfficer.user'])
            ->whereNotNull('current_officer_id')
            ->whereNotNull('assigned_date')
            ->whereNotIn('current_status', [PaOrder::STATUS_DONE])
            ->get()
            ->sortByDesc('aging');

        $callback = function () use ($rows, $sla) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['No PA', 'ID Pelanggan', 'Nama Pelanggan', 'Wilayah', 'Petugas', 'Tanggal Ditugaskan', 'Status', 'Aging Petugas (hari)', 'Prioritas']);

            foreach ($rows as $pa) {
                fputcsv($handle, [
                    $pa->pa_number,
                    $pa->customer_id,
                    $pa->customer_name,
                    $pa->wilayah_display,
                    $pa->currentOfficer?->user?->name ?? $pa->currentOfficer?->name,
                    $pa->assigned_date?->format('Y-m-d'),
                    $pa->current_status,
                    $pa->aging,
                    $this->priorityFor($pa->aging, $sla),
                ]);
            }

            fclose($handle);
        };

        return Response::streamDownload($callback, 'laporan-aging-' . now()->format('Y-m-d') . '.csv', [
            'Content-Type' => 'text/csv',
        ]);
    }

    private function priorityFor(int $aging, SlaSetting $sla): string
    {
        return match (true) {
            $aging <= $sla->aging_green_max => 'Normal',
            $aging <= $sla->aging_yellow_max => 'Perlu perhatian',
            $aging <= $sla->aging_orange_max => 'Tinggi',
            default => 'Kritis (Over SLA)',
        };
    }
}
