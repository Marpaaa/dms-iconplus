<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Officer;
use App\Models\PaOrder;
use App\Models\PaymentBatch;
use App\Models\PaymentItem;
use App\Services\AuditLogger;
use App\Support\PaginationOptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class PaymentController extends Controller
{
    public const AMOUNT_PER_PA = 40000;

    public function index(Request $request)
    {
        $filters = $this->dateFilters($request);
        $perPage = PaginationOptions::resolve($request->query('per_page'), 10);
        $officers = Officer::query()->where('is_active', true)->orderBy('name')->get();
        $selectedOfficer = $officers->firstWhere('id', $request->integer('officer_id'));
        $eligiblePaOrders = collect();

        if ($selectedOfficer) {
            $eligiblePaOrders = $this->unpaidQcPassedQuery($selectedOfficer)
                ->with(['region', 'currentOfficer'])
                ->orderBy('pa_number')
                ->get();
        }

        $batches = PaymentBatch::with(['creator', 'items.paOrder.currentOfficer'])
            ->withSum('items', 'amount')
            ->when($filters['from_date'] ?? null, fn (Builder $query, $date) => $query->whereDate('payment_date', '>=', $date))
            ->when($filters['to_date'] ?? null, fn (Builder $query, $date) => $query->whereDate('payment_date', '<=', $date))
            ->latest('payment_date')
            ->latest('id')
            ->paginate($perPage)
            ->withQueryString();

        $summaryQuery = PaymentItem::query()
            ->whereHas('paymentBatch', function (Builder $query) use ($filters) {
                $query->when($filters['from_date'] ?? null, fn (Builder $batchQuery, $date) => $batchQuery->whereDate('payment_date', '>=', $date))
                    ->when($filters['to_date'] ?? null, fn (Builder $batchQuery, $date) => $batchQuery->whereDate('payment_date', '<=', $date));
            });
        $summary = (clone $summaryQuery)
            ->selectRaw('COUNT(*) as item_count, COALESCE(SUM(amount), 0) as total_amount')
            ->first();
        $methodTotals = (clone $summaryQuery)
            ->join('payment_batches', 'payment_batches.id', '=', 'payment_items.payment_batch_id')
            ->selectRaw('payment_batches.method, COUNT(*) as item_count, SUM(payment_items.amount) as total_amount')
            ->groupBy('payment_batches.method')
            ->orderBy('payment_batches.method')
            ->get();

        $amountPerPa = self::AMOUNT_PER_PA;

        return view('admin.payments.index', compact(
            'officers',
            'selectedOfficer',
            'eligiblePaOrders',
            'amountPerPa',
            'batches',
            'filters',
            'summary',
            'methodTotals',
            'perPage'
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
            'payment_date' => ['required', 'date'],
            'method' => ['required', 'in:BANK_TRANSFER,CASH,E_WALLET,OTHER'],
            'reference_no' => ['nullable', 'string', 'max:120'],
            'proof_file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:8192'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'pa_ids' => ['required', 'array', 'min:1'],
            'pa_ids.*' => ['required', 'integer', 'distinct', 'exists:pa_orders,id'],
        ]);

        $officer = Officer::findOrFail($validated['officer_id']);
        $proofPath = $request->file('proof_file')->store('payments/' . now()->format('Y'), 'local');

        try {
            $batch = DB::transaction(function () use ($request, $validated, $officer, $proofPath) {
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

                $batch = PaymentBatch::create([
                    'payment_date' => $validated['payment_date'],
                    'method' => $validated['method'],
                    'reference_no' => $validated['reference_no'] ?? null,
                    'proof_path' => $proofPath,
                    'notes' => $validated['notes'] ?? null,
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
                        'Batch pembayaran #%d petugas %s untuk %d PA lolos QC, total Rp %s, metode %s.',
                        $batch->id,
                        $officer->name,
                        $eligibleOrders->count(),
                        number_format($totalAmount, 0, ',', '.'),
                        $batch->method
                    )
                );

                return $batch;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($proofPath);
            throw $exception;
        }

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
            'officer_id' => ['nullable', 'integer', 'exists:officers,id'],
            'status' => ['nullable', 'in:unpaid,paid'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
        ]);
        $officer = isset($validated['officer_id']) ? Officer::find($validated['officer_id']) : null;

        if (($validated['status'] ?? null) === 'unpaid') {
            abort_unless($officer, 422, 'Pilih petugas untuk export PA belum dibayar.');
            $paOrders = $this->unpaidQcPassedQuery($officer)
                ->with('currentOfficer')
                ->orderBy('pa_number')
                ->get();
            $totalAmount = $paOrders->count() * self::AMOUNT_PER_PA;

            $callback = function () use ($officer, $paOrders, $totalAmount) {
                $handle = fopen('php://output', 'w');
                fwrite($handle, "\xEF\xBB\xBF");
                fputcsv($handle, ['Petugas', 'Total PA', 'Nominal per PA', 'Total Nominal']);
                fputcsv($handle, [$officer->name, $paOrders->count(), self::AMOUNT_PER_PA, $totalAmount]);
                fputcsv($handle, []);
                fputcsv($handle, ['No PA', 'ID Pelanggan', 'Nama Pelanggan', 'Kabupaten', 'Kecamatan', 'Kelurahan', 'Nominal']);
                foreach ($paOrders as $paOrder) {
                    fputcsv($handle, [
                        $paOrder->pa_number,
                        $paOrder->customer_id,
                        $paOrder->customer_name,
                        $paOrder->kabupaten_display,
                        $paOrder->kecamatan_display,
                        $paOrder->kelurahan_display,
                        self::AMOUNT_PER_PA,
                    ]);
                }
                fclose($handle);
            };

            return Response::streamDownload($callback, 'pembayaran-belum-lunas-' . $officer->id . '-' . now()->format('Y-m-d') . '.csv', [
                'Content-Type' => 'text/csv; charset=UTF-8',
            ]);
        }

        $filters = [
            'from_date' => $validated['from_date'] ?? null,
            'to_date' => $validated['to_date'] ?? null,
        ];
        $items = PaymentItem::with([
            'paymentBatch' => fn ($query) => $query->withSum('items', 'amount'),
            'paOrder.currentOfficer',
        ])
            ->when($officer, fn (Builder $query) => $query->whereHas(
                'paOrder',
                fn (Builder $paQuery) => $paQuery->where('current_officer_id', $officer->id)
            ))
            ->whereHas('paymentBatch', function (Builder $query) use ($filters) {
                $query->when($filters['from_date'] ?? null, fn (Builder $batchQuery, $date) => $batchQuery->whereDate('payment_date', '>=', $date))
                    ->when($filters['to_date'] ?? null, fn (Builder $batchQuery, $date) => $batchQuery->whereDate('payment_date', '<=', $date));
            })
            ->orderBy('id')
            ->lazy(500);

        $callback = function () use ($items) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, ['Tanggal', 'Batch', 'Petugas', 'Referensi', 'Metode', 'No PA', 'ID Pelanggan', 'Nama Pelanggan', 'Kabupaten', 'Kecamatan', 'Kelurahan', 'Nominal PA', 'Total Batch', 'Catatan Batch']);

            foreach ($items as $item) {
                fputcsv($handle, [
                    $item->paymentBatch->payment_date?->format('Y-m-d'),
                    $item->payment_batch_id,
                    $item->paOrder?->currentOfficer?->name,
                    $item->paymentBatch->reference_no,
                    $item->paymentBatch->method,
                    $item->paOrder?->pa_number,
                    $item->paOrder?->customer_id,
                    $item->paOrder?->customer_name,
                    $item->paOrder?->kabupaten_display,
                    $item->paOrder?->kecamatan_display,
                    $item->paOrder?->kelurahan_display,
                    number_format((float) $item->amount, 2, '.', ''),
                    number_format((float) $item->paymentBatch->items_sum_amount, 2, '.', ''),
                    $item->paymentBatch->notes,
                ]);
            }

            fclose($handle);
        };

        return Response::streamDownload($callback, 'rekap-pembayaran-' . now()->format('Y-m-d') . '.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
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
            return back()->withErrors(['payment_status' => 'Catat pembayaran melalui formulir batch agar nominal dan bukti tersimpan.']);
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

    private function dateFilters(Request $request): array
    {
        return $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
        ]);
    }
}