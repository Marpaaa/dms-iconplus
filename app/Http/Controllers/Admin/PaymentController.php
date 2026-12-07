<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Officer;
use App\Models\PaOrder;
use App\Models\PaymentBatch;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class PaymentController extends Controller
{
    public const AMOUNT_PER_PA = 40000;

    public function index(Request $request)
    {
        $officers = Officer::query()->where('is_active', true)->orderBy('name')->get();
        $selectedOfficer = $officers->firstWhere('id', $request->integer('officer_id'));
        $eligiblePaOrders = collect();

        if ($selectedOfficer) {
            $eligiblePaOrders = $this->unpaidQcPassedQuery($selectedOfficer)
                ->with(['region', 'currentOfficer'])
                ->orderBy('pa_number')
                ->get();
        }

        $amountPerPa = self::AMOUNT_PER_PA;

        return view('admin.payments.index', compact(
            'officers',
            'selectedOfficer',
            'eligiblePaOrders',
            'amountPerPa'
        ));
    }

    /** PA lolos QC milik petugas yang belum pernah dibayar. */
    private function unpaidQcPassedQuery(Officer $officer): Builder
    {
        return PaOrder::query()
            ->where('current_officer_id', $officer->id)
            ->where('qc_status', PaOrder::QC_STATUS_PASSED)
            ->where(function ($query) {
                $query->whereNull('payment_status')->orWhere('payment_status', '!=', 'PAID');
            })
            ->whereDoesntHave('paymentItems');
    }

    public function storeBatch(Request $request)
    {
        $validated = $request->validate([
            'officer_id' => ['required', 'integer', 'exists:officers,id'],
            'pa_ids' => ['required', 'array', 'min:1'],
            'pa_ids.*' => ['required', 'integer', 'distinct', 'exists:pa_orders,id'],
        ]);

        $officer = Officer::findOrFail($validated['officer_id']);

        $batch = DB::transaction(function () use ($request, $validated, $officer) {
            /** @var \Illuminate\Database\Eloquent\Collection<int, PaOrder> $paOrders */
            $paOrders = PaOrder::query()
                ->whereIn('id', $validated['pa_ids'])
                ->lockForUpdate()
                ->get();

            $eligibleOrders = $paOrders->filter(fn (PaOrder $paOrder) =>
                (int) $paOrder->current_officer_id === (int) $officer->id
                && $paOrder->qc_status === PaOrder::QC_STATUS_PASSED
                && $paOrder->payment_status !== 'PAID'
                && ! $paOrder->paymentItems()->exists()
            );

            if ($eligibleOrders->count() !== count($validated['pa_ids'])) {
                throw ValidationException::withMessages([
                    'pa_ids' => 'Semua PA harus milik petugas yang dipilih, sudah lolos QC, dan belum lunas.',
                ]);
            }

            // Kolom lama tetap diisi nilai internal agar skema database
            // yang sudah ada tidak perlu dimigrasi; form pembayaran
            // tidak lagi meminta tanggal, metode, referensi, bukti,
            // atau catatan batch.
            $batch = PaymentBatch::create([
                'payment_date' => now()->toDateString(),
                'method' => 'OTHER',
                'reference_no' => null,
                'proof_path' => '',
                'notes' => null,
                'created_by' => $request->user()->id,
            ]);
            $totalAmount = 0.0;

            foreach ($eligibleOrders as $paOrder) {
                $amount = (float) self::AMOUNT_PER_PA;
                $totalAmount += $amount;
                $batch->items()->create([
                    'pa_id' => $paOrder->id,
                    'amount' => $amount,
                ]);

                // Status operasional tidak diubah: pembayaran diambil
                // dari PA lolos QC, bukan dari BAST, jadi PA yang sudah
                // dibayar tetap bisa dibuatkan BAST setelahnya.
                $paOrder->update(['payment_status' => 'PAID']);
                $paOrder->statusLogs()->create([
                    'from_status' => $paOrder->current_status,
                    'to_status' => $paOrder->current_status,
                    'changed_by' => $request->user()->id,
                    'note' => "Pembayaran petugas {$officer->name} batch #{$batch->id} lunas sebesar Rp " . number_format($amount, 0, ',', '.') . '.',
                    'changed_at' => now(),
                ]);
            }

            AuditLogger::log(
                'payment_batch_created',
                'PaymentBatch',
                $batch->id,
                sprintf(
                    'Batch pembayaran #%d petugas %s untuk %d PA lolos QC, total Rp %s.',
                    $batch->id,
                    $officer->name,
                    $eligibleOrders->count(),
                    number_format($totalAmount, 0, ',', '.')
                )
            );

            return $batch;
        });

        return Redirect::route('admin.payments.index', ['officer_id' => $officer->id])
            ->with('success', "Pembayaran {$officer->name} berhasil dicatat. PA yang lunas sudah hilang dari daftar belum dibayar.");
    }

    public function proof(PaymentBatch $paymentBatch)
    {
        abort_unless(Storage::disk('local')->exists($paymentBatch->proof_path), 404);

        return response()->file(Storage::disk('local')->path($paymentBatch->proof_path));
    }

    public function export(Request $request)
    {
        $validated = $request->validate([
            'officer_id' => ['required', 'integer', 'exists:officers,id'],
        ]);

        $officer = Officer::with(['region', 'kantorPerwakilan'])->findOrFail($validated['officer_id']);
        $paOrders = $this->unpaidQcPassedQuery($officer)
            ->with(['region', 'currentOfficer'])
            ->orderBy('pa_number')
            ->get();

        $spreadsheet = new Spreadsheet();
        $this->fillPaymentDetailSheet($spreadsheet->getActiveSheet(), $officer, $paOrders);
        $this->fillPaymentSummarySheet($spreadsheet->createSheet(), $officer, $paOrders);
        $spreadsheet->setActiveSheetIndex(0);

        $filename = 'pembayaran-' . Str::slug($officer->name) . '-' . now()->format('Y-m-d') . '.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function fillPaymentDetailSheet($sheet, Officer $officer, Collection $paOrders): void
    {
        $sheet->setTitle('Detail PA');
        $sheet->mergeCells('A1:G1');
        $sheet->setCellValue('A1', 'Pembayaran ' . $officer->name);
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 14],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '174F5F']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(26);

        $sheet->setCellValue('A2', 'Petugas');
        $sheet->mergeCells('B2:G2');
        $sheet->setCellValue('B2', $officer->name);
        $sheet->setCellValue('A3', 'Total PA');
        $sheet->setCellValue('B3', $paOrders->count());
        $sheet->setCellValue('C3', 'Nominal per PA');
        $sheet->setCellValue('D3', self::AMOUNT_PER_PA);
        $sheet->setCellValue('E3', 'Total Nominal');
        $sheet->mergeCells('F3:G3');
        $sheet->setCellValue('F3', '=B3*D3');
        $sheet->getStyle('A2:A3')->getFont()->setBold(true);
        $sheet->getStyle('C3')->getFont()->setBold(true);
        $sheet->getStyle('E3')->getFont()->setBold(true);
        $sheet->getStyle('D3')->getNumberFormat()->setFormatCode('"Rp"#,##0');
        $sheet->getStyle('F3')->getNumberFormat()->setFormatCode('"Rp"#,##0');
        $sheet->getStyle('F3')->getFont()->setBold(true);

        $headers = ['No PA', 'ID Pelanggan', 'Nama Pelanggan', 'Kabupaten', 'Kecamatan', 'Kelurahan', 'Nominal'];
        $sheet->fromArray([$headers], null, 'A5');
        $sheet->getStyle('A5:G5')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '2F6F7E']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '7A9BA8']]],
        ]);
        $sheet->freezePane('A6');
        $sheet->setAutoFilter('A5:G5');

        $row = 6;
        foreach ($paOrders as $paOrder) {
            $sheet->fromArray([[
                $paOrder->pa_number,
                $paOrder->customer_id ?: '-',
                $paOrder->customer_name ?: '-',
                $paOrder->kabupaten_display ?: '-',
                $paOrder->kecamatan_display ?: '-',
                $paOrder->kelurahan_display ?: '-',
                self::AMOUNT_PER_PA,
            ]], null, 'A' . $row);
            $sheet->getStyle('G' . $row)->getNumberFormat()->setFormatCode('"Rp"#,##0');
            $sheet->getStyle('A' . $row . ':G' . $row)->getBorders()->getAllBorders()
                ->setBorderStyle(Border::BORDER_THIN)
                ->getColor()->setRGB('B7CDD6');
            $row++;
        }

        if ($paOrders->isEmpty()) {
            $sheet->mergeCells('A6:G6');
            $sheet->setCellValue('A6', 'Tidak ada PA lolos QC yang belum dibayar untuk petugas ini.');
            $sheet->getStyle('A6')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        foreach (['A' => 24, 'B' => 22, 'C' => 30, 'D' => 24, 'E' => 24, 'F' => 24, 'G' => 18] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);
    }

    private function fillPaymentSummarySheet($sheet, Officer $officer, Collection $paOrders): void
    {
        $sheet->setTitle('Rekap Pembayaran');

        $areaCounts = $paOrders
            ->groupBy(fn (PaOrder $paOrder) => $paOrder->kabupaten_display
                ?: $officer->region?->kabupaten_kota
                ?: $officer->kantorPerwakilan?->nama
                ?: '-')
            ->map(fn (Collection $items) => $items->count())
            ->sortKeys();

        if ($areaCounts->isEmpty()) {
            $areaCounts = collect([($officer->region?->kabupaten_kota ?: $officer->kantorPerwakilan?->nama ?: '-') => 0]);
        }

        $months = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
        $title = 'Pembayaran Freelance Dismantle ' . $months[now()->month] . ' ' . $paOrders->count() . ' ONT + Dus';

        $sheet->mergeCells('A1:H1');
        $sheet->setCellValue('A1', $title);
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'italic' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 13],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '174F5F']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(26);

        $sheet->fromArray([['AREA', 'Nama Petugas', 'VALUE', 'HARGA', 'TOTAL', 'NO. REKENING', 'BANK', 'PEMILIK REKENING']], null, 'A2');
        $sheet->getStyle('A2:H2')->applyFromArray([
            'font' => ['bold' => true, 'italic' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '2F6F7E']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '7A9BA8']]],
        ]);

        $row = 3;
        $subtotalRows = [];
        foreach ($areaCounts as $area => $count) {
            $detailRow = $row;
            $sheet->fromArray([[
                Str::upper((string) $area),
                $officer->name,
                $count,
                self::AMOUNT_PER_PA,
                '=C' . $detailRow . '*D' . $detailRow,
                null,
                null,
                null,
            ]], null, 'A' . $detailRow);
            $sheet->getStyle('A' . $detailRow)->applyFromArray([
                'font' => ['bold' => true],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DCEBF2']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getStyle('B' . $detailRow . ':E' . $detailRow)->getFill()
                ->setFillType(Fill::FILL_SOLID)
                ->getStartColor()->setRGB('EAF3F8');
            $row++;

            $subtotalRow = $row;
            $subtotalRows[] = $subtotalRow;
            $areaLabel = Str::title(Str::lower((string) $area));
            $sheet->fromArray([[
                null,
                $areaLabel . ' Total',
                '=C' . $detailRow,
                null,
                '=E' . $detailRow,
                null,
                null,
                null,
            ]], null, 'A' . $subtotalRow);
            $sheet->getStyle('A' . $subtotalRow . ':H' . $subtotalRow)->applyFromArray([
                'font' => ['bold' => true],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DCEBF2']],
            ]);
            $row++;
        }

        $grandRow = $row;
        $sheet->setCellValue('A' . $grandRow, 'Grand Total');
        $sheet->setCellValue('C' . $grandRow, '=' . collect($subtotalRows)->map(fn ($subtotalRow) => 'C' . $subtotalRow)->implode('+'));
        $sheet->setCellValue('E' . $grandRow, '=' . collect($subtotalRows)->map(fn ($subtotalRow) => 'E' . $subtotalRow)->implode('+'));
        $sheet->getStyle('A' . $grandRow . ':H' . $grandRow)->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'B9D2DE']],
        ]);

        $sheet->getStyle('D3:E' . $grandRow)->getNumberFormat()->setFormatCode('"Rp"#,##0');
        $sheet->getStyle('F3:H' . $grandRow)->getNumberFormat()->setFormatCode('@');
        $sheet->getStyle('A3:H' . $grandRow)->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)
            ->getColor()->setRGB('7A9BA8');
        $sheet->getStyle('C3:C' . $grandRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        foreach (['A' => 20, 'B' => 30, 'C' => 12, 'D' => 16, 'E' => 18, 'F' => 26, 'G' => 18, 'H' => 30] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(1);
    }

    public function update(Request $request, PaOrder $paOrder)
    {
        if ($paOrder->current_status === PaOrder::BLUEPRINT_STATUS_BAST_VOID || $paOrder->bastDocument?->status === 'VOID') {
            return back()->withErrors(['payment_status' => 'Pembayaran tidak dapat diperbarui karena BAST sudah dibatalkan.']);
        }
        if ($paOrder->paymentItems()->exists()) {
            return back()->withErrors(['payment_status' => 'Status PA sudah memiliki transaksi pembayaran. Koreksi ledger harus melalui alur pembatalan pembayaran.']);
        }

        $validated = $request->validate([
            'payment_status' => 'required|in:PAID,REJECTED,PENDING',
            'payment_note' => 'nullable|string|max:1000',
        ]);

        if ($validated['payment_status'] === 'PAID') {
            return back()->withErrors(['payment_status' => 'Catat pembayaran melalui daftar PA petugas agar nominal tercatat.']);
        }

        $previousStatus = $paOrder->current_status;
        $previousPaymentStatus = $paOrder->payment_status;
        $nextOperationalStatus = $validated['payment_status'] === 'PENDING' && $paOrder->bast_document_id
            ? PaOrder::BLUEPRINT_STATUS_BAST_ISSUED
            : $previousStatus;
        $note = trim((string) ($validated['payment_note'] ?? ''));

        DB::transaction(function () use ($request, $paOrder, $validated, $previousStatus, $previousPaymentStatus, $nextOperationalStatus, $note) {
            $paOrder->update([
                'payment_status' => $validated['payment_status'],
                'current_status' => $nextOperationalStatus,
                'notes' => $note !== '' ? trim(($paOrder->notes ?? '') . PHP_EOL . $note) : $paOrder->notes,
            ]);

            $paOrder->statusLogs()->create([
                'from_status' => $previousStatus,
                'to_status' => $nextOperationalStatus,
                'changed_by' => $request->user()->id,
                'note' => $note !== '' ? $note : 'Status pembayaran diperbarui.',
                'changed_at' => now(),
            ]);

            AuditLogger::log(
                'payment_status_updated',
                'PaOrder',
                $paOrder->id,
                "Status pembayaran PA {$paOrder->pa_number} berubah dari " . ($previousPaymentStatus ?? 'PENDING') . " menjadi {$validated['payment_status']}. " . $note
            );
        });

        return Redirect::route('admin.payments.index')->with('success', "Status pembayaran PA {$paOrder->pa_number} berhasil diperbarui.");
    }

}