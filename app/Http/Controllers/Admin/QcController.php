<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PaOrder;
use App\Models\QcRejectReason;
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

    /**
     * QC satu PA per satu: admin cari dulu berdasarkan ID Pelanggan
     * atau No PA, lalu buka halaman detail QC-nya.
     */
    public function index(Request $request)
    {
        $search = trim((string) $request->input('q', ''));

        $results = collect();
        $pendingQcCount = PaOrder::query()
            ->where(function ($query) {
                $query->where('current_status', PaOrder::STATUS_DONE)
                    ->orWhere('qc_status', '!=', null);
            })
            ->where(function ($query) {
                $query->where('qc_status', PaOrder::QC_STATUS_PENDING)
                    ->orWhere(function ($query) {
                        $query->where('current_status', PaOrder::BLUEPRINT_STATUS_PENDING_QC)
                            ->whereNull('qc_status');
                    });
            })
            ->count();

        if ($search !== '') {
            $results = PaOrder::with(['region', 'currentOfficer.user', 'evidences'])
                ->where(function ($query) {
                    $query->where('current_status', PaOrder::STATUS_DONE)
                        ->orWhere('qc_status', '!=', null);
                })
                ->where(function ($query) use ($search) {
                    $query->where('customer_id', 'like', "%{$search}%")
                        ->orWhere('pa_number', 'like', "%{$search}%")
                        ->orWhere('customer_name', 'like', "%{$search}%");
                })
                ->latest('updated_at')
                ->limit(10)
                ->get();
        }

        return view('admin.qc.index', compact('results', 'search', 'pendingQcCount'));
    }

    public function show(PaOrder $paOrder)
    {
        $paOrder->load(['region', 'currentOfficer.user', 'evidences', 'qcRejectReason']);
        $reasons = QcRejectReason::orderBy('label')->get();

        return view('admin.qc.show', compact('paOrder', 'reasons'));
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
