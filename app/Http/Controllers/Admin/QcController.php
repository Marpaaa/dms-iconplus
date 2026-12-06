<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PaOrder;
use App\Models\QcRejectReason;
use App\Support\PaginationOptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;

class QcController extends Controller
{
    protected function qcFailureReasons(array $failedChecks, bool $snOntReadable = false): array
    {
        $reasons = [];

        if ($snOntReadable) {
            $reasons[] = 'SN ONT tidak terbaca';
        }

        foreach ($failedChecks as $key) {
            if ($key === 'sn_ont') {
                $reasons[] = 'SN ONT tidak terbaca';
                continue;
            }

            $reasons[] = PaOrder::blueprintQcChecklist()[$key] ?? $key;
        }

        return array_values(array_unique($reasons));
    }

    public function index(Request $request)
    {
        $search = trim((string) $request->query('q', ''));
        $filter = (string) $request->query('filter', 'ready');
        if (! \in_array($filter, ['ready', 'kendala', 'reviewed'], true)) {
            $filter = 'ready';
        }

        $perPage = PaginationOptions::resolve($request->query('per_page'), 10);

        $readyQcQuery = PaOrder::query()
            ->whereIn('current_status', [PaOrder::STATUS_DONE, PaOrder::BLUEPRINT_STATUS_PENDING_QC])
            ->where(function ($query) {
                $query->whereNull('qc_status')
                    ->orWhere('qc_status', PaOrder::QC_STATUS_PENDING);
            });
        $kendalaQcQuery = PaOrder::query()->where('current_status', PaOrder::STATUS_KENDALA);
        $reviewedQcQuery = PaOrder::query()->where(function ($query) {
            $query->whereIn('current_status', [PaOrder::QC_STATUS_PASSED, PaOrder::QC_STATUS_REJECTED])
                ->orWhereIn('qc_status', [PaOrder::QC_STATUS_PASSED, PaOrder::QC_STATUS_REJECTED]);
        });

        $categoryCounts = [
            'ready' => (clone $readyQcQuery)->count(),
            'kendala' => (clone $kendalaQcQuery)->count(),
            'reviewed' => (clone $reviewedQcQuery)->count(),
        ];

        $results = match ($filter) {
            'kendala' => $kendalaQcQuery,
            'reviewed' => $reviewedQcQuery,
            default => $readyQcQuery,
        };

        if ($search !== '') {
            $results->where(function ($query) use ($search) {
                $query->where('customer_id', 'like', "%{$search}%")
                    ->orWhere('pa_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%");
            });
        }

        $results = $results
            ->with(['region', 'currentOfficer.user'])
            ->latest('updated_at')
            ->paginate($perPage)
            ->withQueryString();

        $categories = [
            'ready' => 'Siap QC',
            'kendala' => 'Kendala',
            'reviewed' => 'Sudah QC',
        ];

        return view('admin.qc.index', compact(
            'results',
            'search',
            'filter',
            'perPage',
            'categories',
            'categoryCounts',
        ));
    }

    public function show(PaOrder $paOrder)
    {
        $paOrder->load(['region', 'currentOfficer.user', 'evidences', 'qcRejectReason']);
        $reasons = QcRejectReason::orderBy('label')->get();

        return view('admin.qc.show', compact('paOrder', 'reasons'));
    }

    /**
     * Simpan SN ONT yang diketik manual di halaman QC.
     * Dipakai kalau petugas mengosongkannya di langkah 2 (SN tidak terbaca
     * dari foto) — admin membacanya dari foto belakang ONT lalu mengetiknya
     * di sini, supaya ONT yang dicatat tidak salah ambil.
     * SN yang terisi berarti SN terbaca (sn_ont_readable = true).
     */
    public function updateSn(Request $request, PaOrder $paOrder)
    {
        $validated = $request->validate([
            'serial_number_ont' => ['nullable', 'string', 'max:120'],
        ]);

        $sn = filled($validated['serial_number_ont'] ?? null)
            ? trim($validated['serial_number_ont'])
            : null;

        $paOrder->update([
            'serial_number_ont' => $sn,
            'sn_ont_readable' => $sn !== null,
        ]);

        return back()->with(
            'success',
            $sn !== null ? "SN ONT disimpan: {$sn}." : 'SN ONT dikosongkan.'
        );
    }

    public function review(Request $request, PaOrder $paOrder)
    {
        $validated = $request->validate([
            'decision' => 'required|in:approve,reject',
            'qc_note' => 'nullable|string|max:1000',
            'reason_id' => 'nullable|exists:qc_reject_reasons,id',
            'qc_checks' => ['nullable', 'array'],
            'qc_checks.*' => ['nullable', 'boolean'],
        ]);

        $qcChecklist = array_key_exists('qc_checks', $validated)
            ? PaOrder::normalizeQcChecklist($validated['qc_checks'] ?? [])
            : array_fill_keys(array_keys(PaOrder::blueprintQcChecklist()), true);
        $failedChecks = collect($qcChecklist)->filter(fn ($passed) => ! $passed)->keys()->all();
        $snOntUnreadable = $paOrder->sn_ont_readable === false || (($validated['qc_checks'] ?? [])['sn_ont'] ?? null) === false || (($validated['qc_checks'] ?? [])['sn_ont'] ?? null) === '0';

        if ($validated['decision'] === 'approve' && ! array_key_exists('qc_checks', $validated)) {
            return back()->withErrors([
                'qc_checks' => 'Checklist QC wajib dikirim sebelum approval.',
            ]);
        }

        if ($validated['decision'] === 'approve') {
            if ($failedChecks !== []) {
                $failedLabels = collect($failedChecks)
                    ->map(fn ($key) => PaOrder::blueprintQcChecklist()[$key] ?? $key)
                    ->all();

                return back()->withErrors([
                    'qc_checks' => 'Checklist berikut belum lolos: ' . implode(', ', $failedLabels) . '. Semua kategori harus lolos sebelum Approve.',
                ]);
            }

            $missingEvidence = $paOrder->missingRequiredEvidence();

            if ($missingEvidence !== []) {
                return back()->withErrors([
                    'evidences' => 'Foto wajib berikut belum ada: ' . implode(', ', $missingEvidence) . '. Approve tidak bisa dilanjutkan sebelum foto diunggah.',
                ]);
            }
        }

        if ($validated['decision'] === 'reject' && blank($validated['reason_id'] ?? null)) {
            return back()->withErrors([
                'reason_id' => 'Alasan penolakan wajib diisi saat QC ditolak.',
            ]);
        }

        $previousStatus = $paOrder->current_status;
        $shouldReject = $validated['decision'] === 'reject';
        $newQcStatus = $shouldReject ? PaOrder::QC_STATUS_REJECTED : PaOrder::QC_STATUS_PASSED;
        $nextStatus = $newQcStatus;

        if ($shouldReject) {
            $rejectReasons = $this->qcFailureReasons(
                $failedChecks,
                $snOntUnreadable
            );

            $rejectMessage = $rejectReasons !== []
                ? 'Catatan pemeriksaan QC: ' . implode(', ', $rejectReasons)
                : 'QC ditolak oleh admin.';

            $paOrder->update([
                'qc_status' => PaOrder::QC_STATUS_REJECTED,
                'qc_note' => $validated['qc_note'] ?? 'Checklist QC belum lengkap.',
                'qc_reject_reason_id' => $validated['reason_id'] ?? null,
                'current_status' => PaOrder::QC_STATUS_REJECTED,
                'qc_checklist' => $qcChecklist,
                'close_icrm_step' => null,
                'started_at' => null,
                'completed_at' => null,
            ]);

            $paOrder->statusLogs()->create([
                'from_status' => $previousStatus,
                'to_status' => PaOrder::QC_STATUS_REJECTED,
                'changed_by' => auth()->id(),
                'note' => $rejectMessage,
                'changed_at' => now(),
            ]);

            return Redirect::route('admin.qc.show', $paOrder)->with('error', 'PA ditolak QC. ' . $rejectMessage);
        }

        $paOrder->update([
            'qc_status' => $newQcStatus,
            'qc_note' => $validated['qc_note'] ?? null,
            'qc_reject_reason_id' => $validated['reason_id'] ?? null,
            'current_status' => $nextStatus,
            'qc_checklist' => $qcChecklist,
        ]);

        $paOrder->statusLogs()->create([
            'from_status' => $previousStatus,
            'to_status' => $nextStatus,
            'changed_by' => auth()->id(),
            'note' => $validated['qc_note'] ?? 'QC review',
            'changed_at' => now(),
        ]);

        \App\Services\AuditLogger::log(
            'qc_reviewed',
            'PaOrder',
            $paOrder->id,
            "QC {$validated['decision']} untuk PA {$paOrder->pa_number}: " . ($validated['qc_note'] ?? 'tanpa catatan')
        );

        return Redirect::route('admin.qc.show', $paOrder)->with('success', $validated['decision'] === 'approve'
            ? 'PA telah lolos QC.'
            : 'PA ditolak QC dan perlu revisi.');
    }
}
