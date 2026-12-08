<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Officer;
use App\Models\PaOrder;
use App\Models\QcRejectReason;
use App\Support\PaginationOptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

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
        if (! \in_array($filter, ['ready', 'kendala', 'revisi', 'reviewed'], true)) {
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
        // PA yang ditolak QC masuk Revisi QC, termasuk saat petugas
        // sudah mulai mengerjakan revisinya (current_status berubah,
        // tetapi qc_status tetap REJECTED sampai dikirim ulang).
        $revisiQcQuery = PaOrder::query()->where(function ($query) {
            $query->where('current_status', PaOrder::QC_STATUS_REJECTED)
                ->orWhere('qc_status', PaOrder::QC_STATUS_REJECTED);
        });
        $reviewedQcQuery = PaOrder::query()->where(function ($query) {
            $query->where('current_status', PaOrder::QC_STATUS_PASSED)
                ->orWhere('qc_status', PaOrder::QC_STATUS_PASSED);
        });

        $categoryCounts = [
            'ready' => (clone $readyQcQuery)->count(),
            'kendala' => (clone $kendalaQcQuery)->count(),
            'revisi' => (clone $revisiQcQuery)->count(),
            'reviewed' => (clone $reviewedQcQuery)->count(),
        ];

        $results = match ($filter) {
            'kendala' => $kendalaQcQuery,
            'revisi' => $revisiQcQuery,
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
            'revisi' => 'Revisi QC',
            'reviewed' => 'Sudah QC',
        ];

        $officers = Officer::query()->orderBy('name')->get();
        $selectedOfficerId = $request->integer('officer_id') ?: null;

        return view('admin.qc.index', compact(
            'results',
            'search',
            'filter',
            'perPage',
            'categories',
            'categoryCounts',
            'officers',
            'selectedOfficerId',
        ));
    }

    /**
     * Export PA yang sudah lolos QC dari satu petugas ke Excel. Kolomnya No PA, ID
     * Pelanggan, Nama Pelanggan, lalu gambar terbaru per bagian
     * (K3 awal, ONT, kabel/jaringan, KWH, K3 akhir, BA, kendala).
     * Gambar ditempel sebagai thumbnail supaya file tetap ringan.
     */
    public function export(Request $request)
    {
        $validated = $request->validate([
            'officer_id' => ['required', 'integer', 'exists:officers,id'],
        ]);

        $officer = Officer::findOrFail($validated['officer_id']);
        $sections = PaOrder::requiredEvidenceLabels() + ['kendala' => 'Foto Kendala'];

        $paOrders = PaOrder::query()
            ->where('current_officer_id', $officer->id)
            ->where('qc_status', PaOrder::QC_STATUS_PASSED)
            ->with(['evidences' => fn ($query) => $query->orderByDesc('id')])
            ->orderBy('pa_number')
            ->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Export QC');

        $headers = array_merge(['No PA', 'ID Pelanggan', 'Nama Pelanggan'], array_values($sections));
        $lastColumn = Coordinate::stringFromColumnIndex(count($headers));

        $sheet->mergeCells('A1:' . $lastColumn . '1');
        $sheet->setCellValue('A1', 'Export Data QC Lolos — ' . $officer->name);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->mergeCells('A2:' . $lastColumn . '2');
        $sheet->setCellValue('A2', 'Petugas: ' . $officer->name . ' · Total PA lolos QC: ' . $paOrders->count() . ' · Diekspor: ' . now()->format('d/m/Y H:i'));
        $sheet->getStyle('A2')->getFont()->setSize(10)->getColor()->setRGB('64748B');

        $sheet->fromArray([$headers], null, 'A4');
        $sheet->getStyle('A4:' . $lastColumn . '4')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F4C81']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $sheet->getRowDimension(4)->setRowHeight(34);
        $sheet->freezePane('D5');
        $sheet->setAutoFilter('A4:' . $lastColumn . '4');
        $sheet->getColumnDimension('A')->setWidth(24);
        $sheet->getColumnDimension('B')->setWidth(22);
        $sheet->getColumnDimension('C')->setWidth(30);
        for ($column = 4; $column <= count($headers); $column++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($column))->setWidth(21);
        }

        $tempPaths = [];
        $row = 5;
        foreach ($paOrders as $paOrder) {
            $sheet->setCellValue('A' . $row, $paOrder->pa_number);
            $sheet->setCellValue('B' . $row, $paOrder->customer_id ?: '-');
            $sheet->setCellValue('C' . $row, $paOrder->customer_name ?: '-');
            $sheet->getStyle('A' . $row . ':C' . $row)->getAlignment()
                ->setVertical(Alignment::VERTICAL_CENTER)
                ->setWrapText(true);
            $sheet->getRowDimension($row)->setRowHeight(82);

            $latestEvidence = $paOrder->evidences->groupBy('type')->map(fn ($items) => $items->first());
            $column = 4;
            foreach (array_keys($sections) as $type) {
                $cell = Coordinate::stringFromColumnIndex($column) . $row;
                $evidence = $latestEvidence->get($type);

                if (! $evidence) {
                    $sheet->setCellValue($cell, '-');
                } else {
                    $relativePath = preg_replace('#^public/#', '', ltrim((string) $evidence->file_path, '/')) ?? '';
                    $absolutePath = $this->qcEvidenceTempPath($relativePath, $tempPaths);

                    if ($absolutePath === '' || ! is_file($absolutePath)) {
                        $sheet->setCellValue($cell, 'File tidak ditemukan');
                    } elseif (@getimagesize($absolutePath) !== false) {
                        $imagePath = $this->qcExportThumbnail($absolutePath, $tempPaths);
                        $drawing = new Drawing();
                        $drawing->setName($sections[$type] . ' ' . $paOrder->pa_number);
                        $drawing->setDescription($sections[$type]);
                        $drawing->setPath($imagePath);
                        $drawing->setCoordinates($cell);
                        $drawing->setOffsetX(6);
                        $drawing->setOffsetY(5);
                        $drawing->setWidth(132);
                        $drawing->setHeight(96);
                        $drawing->setWorksheet($sheet);
                    } else {
                        $sheet->setCellValue($cell, 'PDF');
                        $sheet->getCell($cell)->getHyperlink()->setUrl(route('evidence.show', $evidence));
                        $sheet->getStyle($cell)->getFont()->setUnderline(true)->getColor()->setRGB('0369A1');
                    }
                }

                $sheet->getStyle($cell)->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                    ->setVertical(Alignment::VERTICAL_CENTER)
                    ->setWrapText(true);
                $column++;
            }
            $row++;
        }

        if ($paOrders->isEmpty()) {
            $sheet->mergeCells('A5:' . $lastColumn . '5');
            $sheet->setCellValue('A5', 'Belum ada data QC untuk petugas ini.');
        }

        $filename = 'export-qc-' . Str::slug($officer->name) . '-' . now()->format('Ymd-His') . '.xlsx';

        return response()->streamDownload(function () use ($spreadsheet, $tempPaths) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
            foreach ($tempPaths as $tempPath) {
                @unlink($tempPath);
            }
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Ambil evidence dari disk evidence (S3 di production) ke file sementara
     * lokal agar bisa ditempel ke Excel, lalu file sementara dihapus setelah
     * export selesai. Fallback ke disk public untuk evidence lama.
     */
    private function qcEvidenceTempPath(string $relativePath, array &$tempPaths): string
    {
        if ($relativePath === '') {
            return '';
        }

        foreach (['evidence', 'public'] as $disk) {
            try {
                if (! Storage::disk($disk)->exists($relativePath)) {
                    continue;
                }

                $contents = Storage::disk($disk)->get($relativePath);
            } catch (\Throwable) {
                continue;
            }

            if (! is_string($contents) || $contents === '') {
                continue;
            }

            $extension = pathinfo($relativePath, PATHINFO_EXTENSION);
            $tempPath = tempnam(sys_get_temp_dir(), 'qc-evidence-')
                . ($extension !== '' ? '.' . $extension : '');

            if (file_put_contents($tempPath, $contents) === false) {
                @unlink($tempPath);
                return '';
            }

            $tempPaths[] = $tempPath;

            return $tempPath;
        }

        return '';
    }

    /** Buat thumbnail JPEG kecil agar export tidak membengkak oleh foto asli. */
    private function qcExportThumbnail(string $absolutePath, array &$tempPaths): string
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')) {
            return $absolutePath;
        }

        $contents = @file_get_contents($absolutePath);
        $source = $contents !== false ? @imagecreatefromstring($contents) : false;
        if ($source === false) {
            return $absolutePath;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(360 / max($width, 1), 270 / max($height, 1), 1);
        $thumbWidth = max(1, (int) round($width * $scale));
        $thumbHeight = max(1, (int) round($height * $scale));
        $thumb = imagecreatetruecolor($thumbWidth, $thumbHeight);
        $white = imagecolorallocate($thumb, 255, 255, 255);
        imagefill($thumb, 0, 0, $white);
        imagecopyresampled($thumb, $source, 0, 0, 0, 0, $thumbWidth, $thumbHeight, $width, $height);

        $tempPath = tempnam(sys_get_temp_dir(), 'qc-export-') . '.jpg';
        imagejpeg($thumb, $tempPath, 78);
        imagedestroy($source);
        imagedestroy($thumb);

        if (! is_file($tempPath)) {
            return $absolutePath;
        }

        $tempPaths[] = $tempPath;

        return $tempPath;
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
                'qc_note' => filled($validated['qc_note'] ?? null) ? trim((string) $validated['qc_note']) : $rejectMessage,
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
