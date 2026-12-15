<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\KantorPerwakilan;
use App\Models\KendalaReason;
use App\Models\Assignment;
use App\Models\Officer;
use App\Models\PaOrder;
use App\Models\PaymentItem;
use App\Models\Region;
use App\Models\SlaSetting;
use App\Models\StatusLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewDashboard');

        $filters = $request->validate([
            'kantor_perwakilan_id' => ['nullable', 'integer', 'exists:kantor_perwakilan,id'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
            'kategori_pa' => ['nullable', 'string', 'in:All,Prioritas'],
        ]);
        $kantorPerwakilan = KantorPerwakilan::orderBy('nama')->get();

        $statusCounts = $this->filteredPaOrders($filters)
            ->selectRaw('current_status, COUNT(*) as total')
            ->groupBy('current_status')
            ->pluck('total', 'current_status');
        $pendingQc = $this->filteredPaOrders($filters)
            ->where(function (Builder $query) {
                $query->where('qc_status', PaOrder::QC_STATUS_PENDING)
                    ->orWhere(function (Builder $query) {
                        $query->where('current_status', PaOrder::BLUEPRINT_STATUS_PENDING_QC)
                            ->whereNull('qc_status');
                    });
            })
            ->count();
        $doneStatuses = [
            PaOrder::STATUS_DONE,
            PaOrder::STATUS_CLOSE_ICRM,
            PaOrder::BLUEPRINT_STATUS_PENDING_QC,
            PaOrder::QC_STATUS_PASSED,
            PaOrder::BLUEPRINT_STATUS_BAST_ISSUED,
            PaOrder::BLUEPRINT_STATUS_BAST_VOID,
            PaOrder::BLUEPRINT_STATUS_PAID,
        ];
        $doneCount = collect($doneStatuses)->sum(fn ($status) => $statusCounts[$status] ?? 0);
        $qcPassed = $this->filteredPaOrders($filters)
            ->where(function (Builder $query) {
                $query->where('qc_status', PaOrder::QC_STATUS_PASSED)
                    ->orWhereIn('current_status', [
                        PaOrder::QC_STATUS_PASSED,
                        PaOrder::BLUEPRINT_STATUS_BAST_ISSUED,
                        PaOrder::BLUEPRINT_STATUS_BAST_VOID,
                        PaOrder::BLUEPRINT_STATUS_PAID,
                    ]);
            })
            ->count();

        $sla = SlaSetting::first() ?? new SlaSetting(['sla_days' => 7, 'aging_green_max' => 2, 'aging_yellow_max' => 6, 'aging_orange_max' => 7]);

        $regions = $this->filteredPaOrders($filters)
            ->leftJoin('regions', 'regions.id', '=', 'pa_orders.region_id')
            ->selectRaw(
                'COALESCE(pa_orders.wilayah, regions.kabupaten_kota) as wilayah, COUNT(*) as total, SUM(CASE WHEN current_status IN (?, ?, ?, ?, ?, ?, ?) THEN 1 ELSE 0 END) as done',
                $doneStatuses
            )
            ->where(function ($query) {
                $query->whereNotNull('pa_orders.wilayah')
                    ->orWhereNotNull('regions.kabupaten_kota');
            })
            ->groupByRaw('COALESCE(pa_orders.wilayah, regions.kabupaten_kota)')
            ->get()
            ->map(fn ($row) => [
                'wilayah' => $row->wilayah,
                'total' => (int) $row->total,
                'done' => (int) $row->done,
                'percentage' => $row->total > 0 ? round($row->done / $row->total * 100, 1) : 0,
            ]);

        $topKendala = StatusLog::query()
            ->join('kendala_reasons', 'kendala_reasons.id', '=', 'status_logs.kendala_reason_id')
            ->where('status_logs.to_status', PaOrder::STATUS_KENDALA)
            ->whereDate('status_logs.changed_at', now()->toDateString())
            ->whereHas('paOrder', fn (Builder $query) => $this->applyDashboardFilters($query, $filters))
            ->selectRaw('kendala_reasons.label, COUNT(*) as total')
            ->groupBy('kendala_reasons.label')
            ->orderByDesc('total')
            ->limit(10)
            ->get();

        $escalations = $this->filteredPaOrders($filters)
            ->with(['region', 'currentOfficer.user'])
            ->whereNotNull('current_officer_id')
            ->whereNotNull('assigned_date')
            ->whereNotIn('current_status', $doneStatuses)
            ->get()
            ->sortByDesc('aging')
            ->take(20)
            ->map(fn (PaOrder $pa) => [
                'pa' => $pa,
                'aging' => $pa->aging,
                'priority' => $this->priorityFor($pa->aging, $sla),
            ]);

        $overSla = $this->filteredPaOrders($filters)
            ->whereNotNull('current_officer_id')
            ->whereNotIn('current_status', $doneStatuses)
            ->whereDate('assigned_date', '<', now()->subDays($sla->sla_days)->toDateString())
            ->count();

        $total = array_sum($statusCounts->toArray());
        $statusPercentages = collect([
            PaOrder::STATUS_UNASSIGNED => $statusCounts[PaOrder::STATUS_UNASSIGNED] ?? 0,
            PaOrder::STATUS_ASSIGNED => $statusCounts[PaOrder::STATUS_ASSIGNED] ?? 0,
            PaOrder::STATUS_ON_PROGRESS => $statusCounts[PaOrder::STATUS_ON_PROGRESS] ?? 0,
            PaOrder::STATUS_DONE => $doneCount,
            PaOrder::STATUS_KENDALA => $statusCounts[PaOrder::STATUS_KENDALA] ?? 0,
        ])->map(fn ($count) => $total > 0 ? round($count / $total * 100, 1) : 0);

        $today = now()->toDateString();
        $todayStatusCounts = $this->filteredPaOrders($filters)
            ->whereDate('assigned_date', $today)
            ->selectRaw('current_status, COUNT(*) as total')
            ->groupBy('current_status')
            ->pluck('total', 'current_status');
        $todaySummary = [
            'assigned' => Assignment::whereDate('assign_date', $today)
                ->whereHas('paOrder', fn ($query) => $this->applyDashboardFilters($query, $filters))
                ->count(),
            'done' => $this->filteredPaOrders($filters)->whereDate('completed_at', $today)->whereIn('current_status', $doneStatuses)->count(),
            'progress' => $todayStatusCounts[PaOrder::STATUS_ON_PROGRESS] ?? 0,
            'kendala' => $todayStatusCounts[PaOrder::STATUS_KENDALA] ?? 0,
        ];

        $officerProgress = Officer::query()
            ->with('region')
            ->where('is_active', true)
            ->withCount([
                'assignments as assigned_today_count' => fn ($query) => $query->whereDate('assign_date', $today),
                'currentPaOrders as assigned_count' => fn ($query) => $this->applyDashboardFilters($query, $filters)->where('current_status', PaOrder::STATUS_ASSIGNED)->whereDate('assigned_date', $today),
                'currentPaOrders as progress_count' => fn ($query) => $this->applyDashboardFilters($query, $filters)->where('current_status', PaOrder::STATUS_ON_PROGRESS)->whereDate('assigned_date', $today),
                'currentPaOrders as kendala_count' => fn ($query) => $this->applyDashboardFilters($query, $filters)->where('current_status', PaOrder::STATUS_KENDALA)->whereDate('assigned_date', $today),
                'currentPaOrders as done_count' => fn ($query) => $this->applyDashboardFilters($query, $filters)->whereIn('current_status', $doneStatuses)->whereDate('completed_at', $today),
            ])
            ->orderBy('name')
            ->get();

        $officerCompliance = Officer::query()
            ->with('region')
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Officer $officer) => [$officer->id => [
                'officer' => $officer,
                'qc_reviewed' => 0,
                'k3_passed' => 0,
                'k3_percentage' => null,
                'apd_rejections' => 0,
                'sn_rejections' => 0,
            ]]);

        $qcSubmissions = $this->filteredPaOrders($filters)
            ->whereNotNull('current_officer_id')
            ->whereIn('qc_status', [PaOrder::QC_STATUS_PASSED, PaOrder::QC_STATUS_REJECTED])
            ->whereNotNull('qc_checklist')
            ->get(['current_officer_id', 'qc_checklist']);

        foreach ($qcSubmissions as $submission) {
            if (! $officerCompliance->has($submission->current_officer_id)) {
                continue;
            }

            $row = $officerCompliance->get($submission->current_officer_id);
            $row['qc_reviewed']++;
            $checklist = $submission->qc_checklist ?? [];

            if (filter_var($checklist['k3_awal'] ?? false, FILTER_VALIDATE_BOOLEAN)
                && filter_var($checklist['k3_akhir'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $row['k3_passed']++;
            }

            $officerCompliance->put($submission->current_officer_id, $row);
        }

        $apdRejections = $this->qcRejectionCountsByOfficer($filters, 'APD lengkap');
        $snRejections = $this->qcRejectionCountsByOfficer($filters, 'SN ONT tidak terbaca');

        $officerCompliance = $officerCompliance
            ->map(function (array $row, int $officerId) use ($apdRejections, $snRejections) {
                $row['k3_percentage'] = $row['qc_reviewed'] > 0
                    ? round($row['k3_passed'] / $row['qc_reviewed'] * 100, 1)
                    : null;
                $row['apd_rejections'] = (int) ($apdRejections[$officerId] ?? 0);
                $row['sn_rejections'] = (int) ($snRejections[$officerId] ?? 0);

                return $row;
            })
            ->sortByDesc('apd_rejections')
            ->values();

        $totalPa = $this->filteredPaOrders($filters)->count();
        $k3Compliant = $this->filteredPaOrders($filters)
            ->whereHas('evidences', fn ($query) => $query->where('type', 'k3_awal'))
            ->whereHas('evidences', fn ($query) => $query->where('type', 'k3_akhir'))
            ->count();
        $snRejected = $this->filteredPaOrders($filters)
            ->where('qc_status', PaOrder::QC_STATUS_REJECTED)
            ->whereHas('qcRejectReason', fn ($query) => $query->whereIn('code', ['sn_ont_tidak_terbaca', 'b_ont_tidak_sesuai']))
            ->count();
        $bastIssued = $this->filteredPaOrders($filters)
            ->whereHas('bastDocument', fn ($query) => $query->where('status', 'FINAL'))
            ->count();
        $paidCount = $this->filteredPaOrders($filters)
            ->where(function (Builder $query) {
                $query->where('payment_status', 'PAID')
                    ->orWhere('current_status', PaOrder::BLUEPRINT_STATUS_PAID);
            })
            ->count();
        $paymentTotal = PaymentItem::query()
            ->whereHas('paOrder', fn ($query) => $this->applyDashboardFilters($query, $filters))
            ->sum('amount');
        $funnel = [
            ['label' => 'Belum ditugaskan', 'count' => $statusCounts[PaOrder::STATUS_UNASSIGNED] ?? 0],
            ['label' => 'Ditugaskan', 'count' => $statusCounts[PaOrder::STATUS_ASSIGNED] ?? 0],
            ['label' => 'Dikerjakan', 'count' => $statusCounts[PaOrder::STATUS_ON_PROGRESS] ?? 0],
            ['label' => 'QC pending', 'count' => $pendingQc],
            ['label' => 'QC lolos / BAST', 'count' => $qcPassed],
            ['label' => 'Lunas', 'count' => $paidCount],
        ];

        $monitoring = $this->monitoringData($filters, $doneStatuses, $total, $doneCount);

        return view('admin.dashboard.index', [
            'monitoring' => $monitoring,
            'total' => $total,
            'filters' => $filters,
            'kantorPerwakilan' => $kantorPerwakilan,
            'pendingQc' => $pendingQc,
            'bastIssued' => $bastIssued,
            'paymentTotal' => (float) $paymentTotal,
            'k3Compliance' => [
                'count' => $k3Compliant,
                'percentage' => $totalPa > 0 ? round($k3Compliant / $totalPa * 100, 1) : 0,
            ],
            'snRejected' => $snRejected,
            'done' => $doneCount,
            'funnel' => $funnel,
            'onProgress' => $statusCounts[PaOrder::STATUS_ON_PROGRESS] ?? 0,
            'kendala' => $statusCounts[PaOrder::STATUS_KENDALA] ?? 0,
            'overSla' => $overSla,
            'statusPercentages' => $statusPercentages,
            'statusChart' => [
                'labels' => ['Belum Ditugaskan', 'Ditugaskan', 'Diproses', 'Selesai', 'Kendala', 'QC Ditolak'],
                'values' => [
                    $statusCounts[PaOrder::STATUS_UNASSIGNED] ?? 0,
                    $statusCounts[PaOrder::STATUS_ASSIGNED] ?? 0,
                    $statusCounts[PaOrder::STATUS_ON_PROGRESS] ?? 0,
                    $doneCount,
                    $statusCounts[PaOrder::STATUS_KENDALA] ?? 0,
                    $statusCounts[PaOrder::QC_STATUS_REJECTED] ?? 0,
                ],
            ],
            'regionChart' => [
                'labels' => $regions->pluck('wilayah')->values(),
                'values' => $regions->pluck('percentage')->values(),
            ],
            'todaySummary' => $todaySummary,
            'officerProgress' => $officerProgress,
            'officerCompliance' => $officerCompliance,
            'regions' => $regions,
            'topKendala' => $topKendala,
            'escalations' => $escalations,
        ]);
    }

    private function monitoringData(array $filters, array $doneStatuses, int $total, int $done): array
    {
        $anomaliQuery = fn () => $this->filteredPaOrders($filters)
            ->where('current_status', PaOrder::STATUS_KENDALA)
            ->where(fn (Builder $query) => $query->whereNull('kendala_reason_id')
                ->orWhereHas('kendalaReason', fn ($reason) => $reason->whereIn('label', PaOrder::ANOMALI_KENDALA_LABELS)));
        $anomali = $anomaliQuery()->count();
        $onProgress = max(0, $total - $done - $anomali);
        $percentage = fn ($count) => $total > 0 ? round($count / $total * 100, 2) : 0;

        $month = ! empty($filters['from_date'])
            ? \Illuminate\Support\Carbon::parse($filters['from_date'])->startOfMonth()
            : now()->startOfMonth();
        $doneDates = $this->filteredPaOrders($filters)
            ->whereIn('current_status', $doneStatuses)
            ->whereBetween('completed_at', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()])
            ->pluck('completed_at');
        $weeks = collect(range(1, 5))->map(function ($week) use ($doneDates, $month) {
            $startDay = ($week - 1) * 7 + 1;
            $endDay = min($week * 7, $month->daysInMonth);

            return [
                'label' => 'Week ' . $week,
                'range' => $startDay . '–' . $endDay . ' ' . $month->translatedFormat('F'),
                'count' => $doneDates->filter(fn ($date) => $date && (int) ceil($date->day / 7) === $week)->count(),
            ];
        })->all();

        $detailDone = $this->filteredPaOrders($filters)
            ->whereIn('current_status', $doneStatuses)
            ->whereNotNull('pa_date')
            ->selectRaw("DATE_FORMAT(pa_date, '%Y-%m') as month_key, COUNT(*) as total")
            ->groupBy('month_key')
            ->orderBy('month_key')
            ->get()
            ->map(fn ($row) => [
                'label' => \Illuminate\Support\Carbon::createFromFormat('Y-m', $row->month_key)->translatedFormat('F Y'),
                'count' => (int) $row->total,
            ])->all();

        $statusCounts = $this->filteredPaOrders($filters)
            ->selectRaw('current_status, COUNT(*) as total')
            ->groupBy('current_status')
            ->pluck('total', 'current_status');
        $kendalaTotal = (int) ($statusCounts[PaOrder::STATUS_KENDALA] ?? 0);
        $detailOnProgress = collect([
            ['label' => 'Belum ditugaskan', 'count' => (int) ($statusCounts[PaOrder::STATUS_UNASSIGNED] ?? 0)],
            ['label' => 'Ditugaskan', 'count' => (int) ($statusCounts[PaOrder::STATUS_ASSIGNED] ?? 0)],
            ['label' => 'Diproses petugas', 'count' => (int) ($statusCounts[PaOrder::STATUS_ON_PROGRESS] ?? 0)],
            ['label' => 'Kendala (bukan anomali)', 'count' => max(0, $kendalaTotal - $anomali)],
            ['label' => 'QC ditolak', 'count' => (int) ($statusCounts[PaOrder::QC_STATUS_REJECTED] ?? 0)],
        ])->filter(fn ($row) => $row['count'] > 0)->values()->all();

        $detailKendala = $this->filteredPaOrders($filters)
            ->leftJoin('kendala_reasons', 'kendala_reasons.id', '=', 'pa_orders.kendala_reason_id')
            ->where('pa_orders.current_status', PaOrder::STATUS_KENDALA)
            ->selectRaw("COALESCE(kendala_reasons.label, 'Tanpa alasan') as label, COUNT(*) as total")
            ->groupBy('label')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => ['label' => $row->label, 'count' => (int) $row->total])
            ->all();

        return [
            'status' => [
                'done' => ['count' => $done, 'percentage' => $percentage($done)],
                'on_progress' => ['count' => $onProgress, 'percentage' => $percentage($onProgress)],
                'anomali' => ['count' => $anomali, 'percentage' => $percentage($anomali)],
            ],
            'weekly' => [
                'month_label' => $month->translatedFormat('F Y'),
                'weeks' => $weeks,
                'total' => collect($weeks)->sum('count'),
                'max' => max(1, collect($weeks)->max('count')),
            ],
            'detail_done' => $detailDone,
            'detail_on_progress' => $detailOnProgress,
            'detail_kendala' => $detailKendala,
        ];
    }

    private function filteredPaOrders(array $filters): Builder
    {
        return $this->applyDashboardFilters(PaOrder::query(), $filters);
    }

    private function applyDashboardFilters(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['kantor_perwakilan_id'] ?? null, function (Builder $query, $officeId) {
                $query->where(function (Builder $query) use ($officeId) {
                    $query->where('pa_orders.kantor_perwakilan_id', $officeId)
                        ->orWhere(function (Builder $query) use ($officeId) {
                            $query->whereNull('pa_orders.kantor_perwakilan_id')
                                ->whereHas('region', fn (Builder $regionQuery) => $regionQuery->where('kantor_perwakilan_id', $officeId));
                        });
                });
            })
            ->when($filters['from_date'] ?? null, fn (Builder $query, $date) => $query->whereDate('pa_orders.pa_date', '>=', $date))
            ->when($filters['to_date'] ?? null, fn (Builder $query, $date) => $query->whereDate('pa_orders.pa_date', '<=', $date))
            ->when($filters['kategori_pa'] ?? null, fn (Builder $query, $kategori) => $query->where('pa_orders.kategori_pa', $kategori));
    }

    private function qcRejectionCountsByOfficer(array $filters, string $notePattern)
    {
        $filteredPaIds = $this->filteredPaOrders($filters)->select('pa_orders.id');

        return StatusLog::query()
            ->join('pa_orders', 'pa_orders.id', '=', 'status_logs.pa_id')
            ->whereIn('status_logs.pa_id', $filteredPaIds)
            ->where('status_logs.to_status', PaOrder::QC_STATUS_REJECTED)
            ->where('status_logs.note', 'like', '%' . $notePattern . '%')
            ->whereNotNull('pa_orders.current_officer_id')
            ->selectRaw('pa_orders.current_officer_id as officer_id, COUNT(*) as total')
            ->groupBy('pa_orders.current_officer_id')
            ->pluck('total', 'officer_id');
    }

    private function priorityFor(int $aging, SlaSetting $sla): array
    {
        return match (true) {
            $aging <= $sla->aging_green_max => ['level' => 'green', 'label' => 'Normal'],
            $aging <= $sla->aging_yellow_max => ['level' => 'yellow', 'label' => 'Perlu perhatian'],
            $aging <= $sla->aging_orange_max => ['level' => 'orange', 'label' => 'Tinggi'],
            default => ['level' => 'red', 'label' => 'Kritis (Over SLA)'],
        };
    }

    /**
     * FR-11: progress per wilayah, dikelompokkan per kabupaten/kota
     * sesuai tampilan mockup.
     */
    public function regions()
    {
        $this->authorize('viewDashboard');

        $rows = PaOrder::query()
            ->leftJoin('regions', 'regions.id', '=', 'pa_orders.region_id')
            ->selectRaw("
                COALESCE(pa_orders.wilayah, regions.kabupaten_kota) as wilayah,
                COUNT(*) as total,
                SUM(CASE WHEN current_status = ? THEN 1 ELSE 0 END) as done
            ", [PaOrder::STATUS_DONE])
            ->where(function ($query) {
                $query->whereNotNull('pa_orders.wilayah')
                    ->orWhereNotNull('regions.kabupaten_kota');
            })
            ->groupByRaw('COALESCE(pa_orders.wilayah, regions.kabupaten_kota)')
            ->get()
            ->map(fn ($row) => [
                'wilayah' => $row->wilayah,
                'total' => (int) $row->total,
                'done' => (int) $row->done,
                'percentage' => $row->total > 0 ? round($row->done / $row->total * 100, 1) : 0,
            ]);

        return view('admin.dashboard.regions', ['regions' => $rows]);
    }

    public function map()
    {
        $this->authorize('viewDashboard');

        return view('admin.dashboard.map', [
            'markers' => $this->mapSummaryPayload(),
            'clusters' => $this->mapClustersPayload(),
            'officerMarkers' => $this->mapOfficerPayload(),
            'heatmap' => $this->mapHeatmapPayload(),
        ]);
    }

    public function mapSummary()
    {
        $this->authorize('viewDashboard');

        return response()->json([
            'data' => $this->mapSummaryPayload(),
            'clusters' => $this->mapClustersPayload(),
            'officers' => $this->mapOfficerPayload(),
            'heatmap' => $this->mapHeatmapPayload(),
        ]);
    }

    private function mapOfficerPayload(): array
    {
        // Koordinat petugas mengikuti KP-nya. Wilayah tidak punya koordinat
        // lagi (koordinat adanya di alamat PA dan di Kantor Perwakilan).
        return Officer::query()
            ->where('is_active', true)
            ->with(['region', 'kantorPerwakilan'])
            ->get()
            ->map(function (Officer $officer) {
                $latitude = $officer->kantorPerwakilan?->latitude;
                $longitude = $officer->kantorPerwakilan?->longitude;
                if ($latitude === null || $longitude === null) {
                    return null;
                }

                return [
                    'id' => $officer->id,
                    'name' => $officer->name,
                    'employee_code' => $officer->employee_code,
                    'region' => $officer->region?->kabupaten_kota ?? $officer->kantorPerwakilan?->nama ?? '-',
                    'lat' => (float) $latitude,
                    'lng' => (float) $longitude,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    private function mapHeatmapPayload(): array
    {
        // Kepadatan PA dihitung per KP (wilayah tidak punya koordinat lagi).
        return PaOrder::query()
            ->join('kantor_perwakilan', 'kantor_perwakilan.id', '=', 'pa_orders.kantor_perwakilan_id')
            ->whereNotNull('kantor_perwakilan.latitude')
            ->whereNotNull('kantor_perwakilan.longitude')
            ->selectRaw('kantor_perwakilan.latitude as lat, kantor_perwakilan.longitude as lng, COUNT(pa_orders.id) as weight')
            ->groupBy('kantor_perwakilan.id', 'kantor_perwakilan.latitude', 'kantor_perwakilan.longitude')
            ->get()
            ->map(fn ($row) => [(float) $row->lat, (float) $row->lng, (int) $row->weight])
            ->all();
    }

    private function mapSummaryPayload(): array
    {
        $data = [];
        /** @var \Illuminate\Database\Eloquent\Collection<int, KantorPerwakilan> $kantorPerwakilan */
        $kantorPerwakilan = KantorPerwakilan::query()
            ->with(['regions', 'officers' => fn ($query) => $query->where('is_active', true)])
            ->orderBy('nama')
            ->get();

        if ($kantorPerwakilan->isNotEmpty()) {
            foreach ($kantorPerwakilan as $kp) {
                $regionIds = $kp->regions()->pluck('id')->all();
                $statusCounts = PaOrder::query()
                    ->where(function ($query) use ($kp, $regionIds) {
                        $query->where('kantor_perwakilan_id', $kp->id);

                        if (! empty($regionIds)) {
                            $query->orWhereIn('region_id', $regionIds);
                        }
                    })
                    ->selectRaw('current_status, COUNT(*) as total')
                    ->groupBy('current_status')
                    ->pluck('total', 'current_status')
                    ->toArray();

                $primaryRegion = $kp->regions()->orderBy('kabupaten_kota')->first();
                $assignmentRoute = route('admin.assignments.index', ['kantor_perwakilan_id' => $kp->id]);

                $data[] = [
                    'id' => $kp->id,
                    'kind' => 'kp',
                    'name' => $kp->nama,
                    'display_name' => $kp->nama,
                    'lat' => (float) ($kp->latitude ?? -6.9147),
                    'lng' => (float) ($kp->longitude ?? 107.6098),
                    'area' => $primaryRegion?->kabupaten_kota ?? 'Kantor Perwakilan',
                    'district' => $primaryRegion?->kabupaten_kota ?? $kp->nama,
                    'officer_count' => $kp->officers()->where('is_active', true)->count(),
                    'total_pa' => array_sum($statusCounts),
                    'assignment_route' => $assignmentRoute,
                    'status' => [
                        'UNASSIGNED' => $statusCounts[PaOrder::STATUS_UNASSIGNED] ?? 0,
                        'ASSIGNED' => $statusCounts[PaOrder::STATUS_ASSIGNED] ?? 0,
                        'ON_PROGRESS' => $statusCounts[PaOrder::STATUS_ON_PROGRESS] ?? 0,
                        'KENDALA' => $statusCounts[PaOrder::STATUS_KENDALA] ?? 0,
                        'DONE' => $statusCounts[PaOrder::STATUS_DONE] ?? 0,
                    ],
                ];
            }

        }

        return $data !== [] ? $data : $this->mapSummaryFallbackPayload();
    }

    /**
     * Tiga klaster KP fallback saat tabel kantor_perwakilan masih kosong.
     * 'kabupaten' berisi nama kabupaten/kota persis seperti di tabel regions.
     */
    private function mapFallbackBasePoints(): array
    {
        return [
            ['name' => 'KP Bandung', 'lat' => -6.9175, 'lng' => 107.6191, 'area' => 'Karawang, Subang, Purwakarta, Bandung, Sukabumi, Cianjur, Bogor, Cimahi, Bandung Barat', 'kabupaten' => ['Kota Bandung', 'Kab. Bandung', 'Kab. Bandung Barat', 'Kota Cimahi', 'Kota Bogor', 'Kab. Bogor', 'Kab. Purwakarta', 'Kab. Karawang', 'Kab. Subang', 'Kab. Sukabumi', 'Kota Sukabumi', 'Kab. Cianjur']],
            ['name' => 'KP Cirebon', 'lat' => -6.7063, 'lng' => 108.5570, 'area' => 'Sumedang, Majalengka, Indramayu, Kuningan, Cirebon', 'kabupaten' => ['Kab. Sumedang', 'Kota Cirebon', 'Kab. Cirebon', 'Kab. Indramayu', 'Kab. Kuningan', 'Kab. Majalengka']],
            ['name' => 'KP Tasikmalaya', 'lat' => -7.3274, 'lng' => 108.2207, 'area' => 'Tasikmalaya, Garut, Pangandaran, Ciamis, Banjar, Bekasi, Depok', 'kabupaten' => ['Kota Tasikmalaya', 'Kab. Tasikmalaya', 'Kab. Ciamis', 'Kab. Garut', 'Kab. Pangandaran', 'Kota Banjar', 'Kota Bekasi', 'Kab. Bekasi', 'Kota Depok']],
        ];
    }

    private function mapSummaryFallbackPayload(): array
    {
        $data = [];
        foreach ($this->mapFallbackBasePoints() as $point) {
            $officerCount = Officer::query()
                ->join('regions', 'regions.id', '=', 'officers.region_id')
                ->whereIn('regions.kabupaten_kota', $point['kabupaten'])
                ->where('officers.is_active', true)
                ->count();

            $statusCounts = PaOrder::query()
                ->join('regions', 'regions.id', '=', 'pa_orders.region_id')
                ->whereIn('regions.kabupaten_kota', $point['kabupaten'])
                ->selectRaw('current_status, COUNT(*) as total')
                ->groupBy('current_status')
                ->pluck('total', 'current_status')
                ->toArray();

            $data[] = [
                'id' => null,
                'kind' => 'cluster',
                'name' => $point['name'],
                'display_name' => $point['name'],
                'lat' => $point['lat'],
                'lng' => $point['lng'],
                'area' => $point['area'],
                'district' => $point['name'],
                'officer_count' => $officerCount,
                'total_pa' => array_sum($statusCounts),
                'assignment_route' => route('admin.assignments.index'),
                'status' => [
                    'UNASSIGNED' => $statusCounts[PaOrder::STATUS_UNASSIGNED] ?? 0,
                    'ASSIGNED' => $statusCounts[PaOrder::STATUS_ASSIGNED] ?? 0,
                    'ON_PROGRESS' => $statusCounts[PaOrder::STATUS_ON_PROGRESS] ?? 0,
                    'KENDALA' => $statusCounts[PaOrder::STATUS_KENDALA] ?? 0,
                    'DONE' => $statusCounts[PaOrder::STATUS_DONE] ?? 0,
                ],
            ];
        }

        return $data;
    }

    private function mapClustersPayload(): array
    {
        $kantorPerwakilan = KantorPerwakilan::query()
            ->with(['regions', 'officers' => fn ($query) => $query->where('is_active', true)])
            ->orderBy('nama')
            ->get();

        if ($kantorPerwakilan->isNotEmpty()) {
            return $kantorPerwakilan
                ->map(function (KantorPerwakilan $kp) {
                    $regionIds = $kp->regions()->pluck('id')->all();
                    $statusCounts = PaOrder::query()
                        ->where(function ($query) use ($kp, $regionIds) {
                            $query->where('kantor_perwakilan_id', $kp->id);

                            if (! empty($regionIds)) {
                                $query->orWhereIn('region_id', $regionIds);
                            }
                        })
                        ->selectRaw('current_status, COUNT(*) as total')
                        ->groupBy('current_status')
                        ->pluck('total', 'current_status')
                        ->toArray();

                    return [
                        'id' => $kp->id,
                        'name' => $kp->nama,
                        'label' => $kp->nama,
                        'lat' => (float) ($kp->latitude ?? -6.9147),
                        'lng' => (float) ($kp->longitude ?? 107.6098),
                        'officer_count' => (int) $kp->officers()->where('is_active', true)->count(),
                        'active_officer_count' => (int) $kp->officers()->where('is_active', true)->count(),
                        'total_pa' => array_sum($statusCounts),
                        'status' => [
                            'UNASSIGNED' => $statusCounts[PaOrder::STATUS_UNASSIGNED] ?? 0,
                            'ASSIGNED' => $statusCounts[PaOrder::STATUS_ASSIGNED] ?? 0,
                            'ON_PROGRESS' => $statusCounts[PaOrder::STATUS_ON_PROGRESS] ?? 0,
                            'KENDALA' => $statusCounts[PaOrder::STATUS_KENDALA] ?? 0,
                            'DONE' => $statusCounts[PaOrder::STATUS_DONE] ?? 0,
                        ],
                    ];
                })
                ->values()
                ->all();
        }

        // Tanpa record KP, fallback memakai 3 klaster KP yang sama dengan
        // mapSummaryFallbackPayload, dihitung dari kabupaten/kota.
        return collect($this->mapFallbackBasePoints())
            ->map(function (array $point) {
                $statusCounts = PaOrder::query()
                    ->join('regions', 'regions.id', '=', 'pa_orders.region_id')
                    ->whereIn('regions.kabupaten_kota', $point['kabupaten'])
                    ->selectRaw('current_status, COUNT(*) as total')
                    ->groupBy('current_status')
                    ->pluck('total', 'current_status')
                    ->toArray();

                $officerCount = Officer::query()
                    ->join('regions', 'regions.id', '=', 'officers.region_id')
                    ->whereIn('regions.kabupaten_kota', $point['kabupaten'])
                    ->where('officers.is_active', true)
                    ->count();

                return [
                    'id' => null,
                    'name' => $point['name'],
                    'label' => $point['name'],
                    'lat' => $point['lat'],
                    'lng' => $point['lng'],
                    'officer_count' => (int) $officerCount,
                    'active_officer_count' => (int) $officerCount,
                    'total_pa' => array_sum($statusCounts),
                    'status' => [
                        'UNASSIGNED' => $statusCounts[PaOrder::STATUS_UNASSIGNED] ?? 0,
                        'ASSIGNED' => $statusCounts[PaOrder::STATUS_ASSIGNED] ?? 0,
                        'ON_PROGRESS' => $statusCounts[PaOrder::STATUS_ON_PROGRESS] ?? 0,
                        'KENDALA' => $statusCounts[PaOrder::STATUS_KENDALA] ?? 0,
                        'DONE' => $statusCounts[PaOrder::STATUS_DONE] ?? 0,
                    ],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * FR-11: top kendala hari ini, diurutkan dari yang paling sering.
     */
    public function kendala()
    {
        $this->authorize('viewDashboard');

        $top = PaOrder::query()
            ->join('kendala_reasons', 'kendala_reasons.id', '=', 'pa_orders.kendala_reason_id')
            ->where('current_status', PaOrder::STATUS_KENDALA)
            ->whereDate('pa_orders.updated_at', now()->toDateString())
            ->selectRaw('kendala_reasons.label, COUNT(*) as total')
            ->groupBy('kendala_reasons.label')
            ->orderByDesc('total')
            ->limit(10)
            ->get();

        return view('admin.dashboard.kendala', ['topKendala' => $top]);
    }

    /**
     * Ekspor ringkasan Dashboard sesuai kartu dan funnel yang tampil.
     */
    public function export(Request $request)
    {
        $this->authorize('exportReport');

        $filters = $request->validate([
            'kantor_perwakilan_id' => ['nullable', 'integer', 'exists:kantor_perwakilan,id'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
            'kategori_pa' => ['nullable', 'string', 'in:All,Prioritas'],
        ]);

        $statusCounts = $this->filteredPaOrders($filters)
            ->selectRaw('current_status, COUNT(*) as total')
            ->groupBy('current_status')
            ->pluck('total', 'current_status');
        $total = array_sum($statusCounts->toArray());
        $doneStatuses = [
            PaOrder::STATUS_DONE,
            PaOrder::STATUS_CLOSE_ICRM,
            PaOrder::BLUEPRINT_STATUS_PENDING_QC,
            PaOrder::QC_STATUS_PASSED,
            PaOrder::BLUEPRINT_STATUS_BAST_ISSUED,
            PaOrder::BLUEPRINT_STATUS_BAST_VOID,
            PaOrder::BLUEPRINT_STATUS_PAID,
        ];
        $done = collect($doneStatuses)->sum(fn ($status) => $statusCounts[$status] ?? 0);
        $onProgress = $statusCounts[PaOrder::STATUS_ON_PROGRESS] ?? 0;
        $kendala = $statusCounts[PaOrder::STATUS_KENDALA] ?? 0;
        $percentage = fn ($count) => $total > 0 ? round($count / $total * 100, 1) : 0;
        $sla = SlaSetting::first() ?? new SlaSetting(['sla_days' => 7, 'aging_green_max' => 2, 'aging_yellow_max' => 6, 'aging_orange_max' => 7]);
        $overSla = $this->filteredPaOrders($filters)
            ->whereNotNull('current_officer_id')
            ->whereNotIn('current_status', $doneStatuses)
            ->whereDate('assigned_date', '<', now()->subDays($sla->sla_days)->toDateString())
            ->count();
        $pendingQc = $this->filteredPaOrders($filters)
            ->where(function (Builder $query) {
                $query->where('qc_status', PaOrder::QC_STATUS_PENDING)
                    ->orWhere(function (Builder $query) {
                        $query->where('current_status', PaOrder::BLUEPRINT_STATUS_PENDING_QC)
                            ->whereNull('qc_status');
                    });
            })
            ->count();
        $qcPassed = $this->filteredPaOrders($filters)
            ->where(function (Builder $query) {
                $query->where('qc_status', PaOrder::QC_STATUS_PASSED)
                    ->orWhereIn('current_status', [
                        PaOrder::QC_STATUS_PASSED,
                        PaOrder::BLUEPRINT_STATUS_BAST_ISSUED,
                        PaOrder::BLUEPRINT_STATUS_BAST_VOID,
                        PaOrder::BLUEPRINT_STATUS_PAID,
                    ]);
            })
            ->count();
        $bastIssued = $this->filteredPaOrders($filters)
            ->whereHas('bastDocument', fn ($query) => $query->where('status', 'FINAL'))
            ->count();
        $paidCount = $this->filteredPaOrders($filters)
            ->where(function (Builder $query) {
                $query->where('payment_status', 'PAID')
                    ->orWhere('current_status', PaOrder::BLUEPRINT_STATUS_PAID);
            })
            ->count();
        $paymentTotal = PaymentItem::query()
            ->whereHas('paOrder', fn ($query) => $this->applyDashboardFilters($query, $filters))
            ->sum('amount');
        $k3Compliant = $this->filteredPaOrders($filters)
            ->whereHas('evidences', fn ($query) => $query->where('type', 'k3_awal'))
            ->whereHas('evidences', fn ($query) => $query->where('type', 'k3_akhir'))
            ->count();
        $snRejected = $this->filteredPaOrders($filters)
            ->where('qc_status', PaOrder::QC_STATUS_REJECTED)
            ->whereHas('qcRejectReason', fn ($query) => $query->whereIn('code', ['sn_ont_tidak_terbaca', 'b_ont_tidak_sesuai']))
            ->count();

        $today = now()->toDateString();
        $todayStatusCounts = $this->filteredPaOrders($filters)
            ->whereDate('assigned_date', $today)
            ->selectRaw('current_status, COUNT(*) as total')
            ->groupBy('current_status')
            ->pluck('total', 'current_status');
        $todaySummary = [
            'assigned' => Assignment::whereDate('assign_date', $today)
                ->whereHas('paOrder', fn ($query) => $this->applyDashboardFilters($query, $filters))
                ->count(),
            'done' => $this->filteredPaOrders($filters)->whereDate('completed_at', $today)->whereIn('current_status', $doneStatuses)->count(),
            'progress' => $todayStatusCounts[PaOrder::STATUS_ON_PROGRESS] ?? 0,
            'kendala' => $todayStatusCounts[PaOrder::STATUS_KENDALA] ?? 0,
        ];

        $monitoring = $this->monitoringData($filters, $doneStatuses, $total, $done);
        $kp = ! empty($filters['kantor_perwakilan_id'])
            ? KantorPerwakilan::find($filters['kantor_perwakilan_id'])
            : null;
        $rows = [
            ['Ringkasan Dashboard', now()->translatedFormat('l, d F Y')],
            ['KP', $kp ? $kp->kode . ' · ' . $kp->nama : 'Semua KP'],
            ['Tanggal PA dari', $filters['from_date'] ?? ''],
            ['Tanggal PA sampai', $filters['to_date'] ?? ''],
            ['Kategori PA', $filters['kategori_pa'] ?? 'Semua Kategori'],
            [],
            ['Indikator', 'Nilai'],
            ['Total PA Deaktivasi', number_format($total)],
            ['Selesai / Done', number_format($done) . ' (' . $percentage($done) . '%)'],
            ['Diproses', number_format($onProgress) . ' (' . $percentage($onProgress) . '%)'],
            ['Kendala', number_format($kendala) . ' (' . $percentage($kendala) . '%)'],
            ['Over SLA', number_format($overSla)],
            ['QC Pending', number_format($pendingQc)],
            ['BAST final', number_format($bastIssued)],
            ['Pembayaran tercatat', 'Rp ' . number_format((float) $paymentTotal, 0, ',', '.')],
            ['K3 awal & akhir lengkap', $percentage($k3Compliant) . '%'],
            ['Penolakan SN', number_format($snRejected)],
            [],
            ['Funnel operasional', 'Jumlah PA'],
            ['Belum ditugaskan', number_format($statusCounts[PaOrder::STATUS_UNASSIGNED] ?? 0)],
            ['Ditugaskan', number_format($statusCounts[PaOrder::STATUS_ASSIGNED] ?? 0)],
            ['Dikerjakan', number_format($onProgress)],
            ['QC pending', number_format($pendingQc)],
            ['QC lolos / BAST', number_format($qcPassed)],
            ['Lunas', number_format($paidCount)],
            [],
            ['Aktivitas hari ini', 'Jumlah'],
            ['Assigned', number_format($todaySummary['assigned'])],
            ['Done', number_format($todaySummary['done'])],
            ['On Progress', number_format($todaySummary['progress'])],
            ['Kendala', number_format($todaySummary['kendala'])],
            [],
            ['Status', 'Jumlah', '%'],
            ['Done', number_format($monitoring['status']['done']['count']), $monitoring['status']['done']['percentage'] . '%'],
            ['On Progress', number_format($monitoring['status']['on_progress']['count']), $monitoring['status']['on_progress']['percentage'] . '%'],
            ['Anomali', number_format($monitoring['status']['anomali']['count']), $monitoring['status']['anomali']['percentage'] . '%'],
            [],
            ['Done per minggu (' . $monitoring['weekly']['month_label'] . ')', 'Jumlah'],
            ...collect($monitoring['weekly']['weeks'])->map(fn ($week) => [$week['label'] . ' (' . $week['range'] . ')', $week['count']])->all(),
            ['Total Keseluruhan', number_format($monitoring['weekly']['total'])],
            [],
            ['Detail Done per bulan PA', 'Total PA'],
            ...collect($monitoring['detail_done'])->map(fn ($row) => [$row['label'], number_format($row['count'])])->all(),
            [],
            ['Detail On Progress', 'Total PA'],
            ...collect($monitoring['detail_on_progress'])->map(fn ($row) => [$row['label'], number_format($row['count'])])->all(),
            [],
            ['Detail Kendala', 'Total PA'],
            ...collect($monitoring['detail_kendala'])->map(fn ($row) => [$row['label'], number_format($row['count'])])->all(),
        ];

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Monitoring');
        $sheet->fromArray($rows, null, 'A1');
        $sheet->getColumnDimension('A')->setWidth(48);
        $sheet->getColumnDimension('B')->setWidth(22);
        $sheet->getColumnDimension('C')->setWidth(16);
        $sheet->getStyle('A1:C1')->getFont()->setBold(true)->setSize(14);
        $sheet->freezePane('A2');

        $weekStart = null;
        foreach ($rows as $index => $row) {
            if (isset($row[0]) && str_starts_with((string) $row[0], 'Week 1 ')) {
                $weekStart = $index + 1;
                break;
            }
        }
        if ($weekStart !== null) {
            $weekEnd = $weekStart + 4;
            $values = new \PhpOffice\PhpSpreadsheet\Chart\DataSeriesValues(
                'Number',
                "'Monitoring'!$B$" . $weekStart . ":$B$" . $weekEnd,
                null,
                5
            );
            $categories = new \PhpOffice\PhpSpreadsheet\Chart\DataSeriesValues(
                'String',
                "'Monitoring'!$A$" . $weekStart . ":$A$" . $weekEnd,
                null,
                5
            );
            $series = new \PhpOffice\PhpSpreadsheet\Chart\DataSeries(
                \PhpOffice\PhpSpreadsheet\Chart\DataSeries::TYPE_BARCHART,
                \PhpOffice\PhpSpreadsheet\Chart\DataSeries::GROUPING_CLUSTERED,
                [0],
                [new \PhpOffice\PhpSpreadsheet\Chart\SeriesLabel(new \PhpOffice\PhpSpreadsheet\Chart\DataSeriesValues('String', null, null, 1, ['Done']))],
                [$categories],
                [$values]
            );
            $series->setPlotDirection(\PhpOffice\PhpSpreadsheet\Chart\DataSeries::DIRECTION_COL);
            $chart = new \PhpOffice\PhpSpreadsheet\Chart\Chart(
                'done-per-minggu',
                new \PhpOffice\PhpSpreadsheet\Chart\Title('Done per Minggu ' . $monitoring['weekly']['month_label']),
                new \PhpOffice\PhpSpreadsheet\Chart\Legend(\PhpOffice\PhpSpreadsheet\Chart\Legend::POSITION_BOTTOM, null, false),
                new \PhpOffice\PhpSpreadsheet\Chart\PlotArea(null, [$series])
            );
            $chart->setTopLeftPosition('E1');
            $chart->setBottomRightPosition('N24');
            $sheet->addChart($chart);
        }

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'ringkasan-dashboard-' . now()->format('Y-m-d') . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

}
