@extends('layouts.admin')

@section('content')
<div class="space-y-5">
    <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
        <div>
            <span class="page-kicker">Pembayaran</span>
            <h1 class="mt-3 text-2xl font-extrabold tracking-tight text-slate-900">Pembayaran per Petugas</h1>
            <p class="mt-1 text-sm text-slate-500">Diambil dari PA yang lolos QC, bukan dari BAST. Nominal tetap Rp {{ number_format($amountPerPa, 0, ',', '.') }} per PA.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            @if($selectedOfficer)
                <a href="{{ route('admin.payments.export', ['officer_id' => $selectedOfficer->id, 'status' => 'unpaid']) }}" class="inline-flex items-center gap-2 rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-2 text-sm font-semibold text-emerald-800 hover:bg-emerald-100">Export Belum Dibayar</a>
            @endif
            <a href="{{ route('admin.payments.export', array_filter(['officer_id' => $selectedOfficer?->id, 'from_date' => $filters['from_date'] ?? null, 'to_date' => $filters['to_date'] ?? null])) }}" class="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">Export Riwayat Lunas</a>
        </div>
    </div>

    @if(session('success'))
        <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-700">{{ session('success') }}</div>
    @endif
    @if($errors->any())
        <div role="alert" class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ $errors->first() }}</div>
    @endif

    <form method="GET" action="{{ route('admin.payments.index') }}" class="flex flex-wrap items-end gap-3 border-b border-slate-200 pb-4">
        <label class="block min-w-[260px] flex-1 text-xs font-semibold text-slate-600">Petugas
            <select name="officer_id" onchange="this.form.submit()" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                <option value="">Pilih petugas</option>
                @foreach($officers as $officer)
                    <option value="{{ $officer->id }}" @selected($selectedOfficer?->id === $officer->id)>{{ $officer->name }}{{ $officer->employee_code ? ' · ' . $officer->employee_code : '' }}</option>
                @endforeach
            </select>
        </label>
        <label class="block text-xs font-semibold text-slate-600">Riwayat dari tanggal<input type="date" name="from_date" value="{{ $filters['from_date'] ?? '' }}" class="mt-1 block rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"></label>
        <label class="block text-xs font-semibold text-slate-600">Sampai tanggal<input type="date" name="to_date" value="{{ $filters['to_date'] ?? '' }}" class="mt-1 block rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"></label>
        <button type="submit" class="rounded-lg bg-slate-800 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-700">Terapkan</button>
        <a href="{{ route('admin.payments.index') }}" class="rounded-lg px-3 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-100">Reset</a>
    </form>

    <x-pagination-size-form :per-page="$perPage" />

    <div class="grid gap-3 sm:grid-cols-3">
        <div class="page-panel p-4"><div class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">Total transaksi lunas</div><div class="mt-2 text-2xl font-extrabold text-slate-900">{{ number_format((int) ($summary?->item_count ?? 0)) }}</div></div>
        <div class="page-panel p-4"><div class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">Total nominal lunas</div><div class="mt-2 text-2xl font-extrabold text-emerald-700">Rp {{ number_format((float) ($summary?->total_amount ?? 0), 0, ',', '.') }}</div></div>
        <div class="page-panel p-4"><div class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">Batch tercatat</div><div class="mt-2 text-2xl font-extrabold text-slate-900">{{ $batches->total() }}</div></div>
    </div>
    <div class="flex flex-wrap gap-x-6 gap-y-2 border-b border-slate-200 pb-4 text-xs text-slate-600">
        <span class="font-semibold text-slate-800">Rekap metode:</span>
        @forelse($methodTotals as $methodTotal)
            <span>{{ str_replace('_', ' ', $methodTotal->method) }} · {{ $methodTotal->item_count }} PA · Rp {{ number_format((float) $methodTotal->total_amount, 0, ',', '.') }}</span>
        @empty
            <span>Belum ada transaksi pada rentang ini.</span>
        @endforelse
    </div>

    <section class="page-panel p-5">
        <div class="mb-4">
            <h2 class="text-lg font-bold text-slate-900">PA lolos QC belum dibayar</h2>
            <p class="mt-1 text-xs text-slate-500">Pilih petugas di atas. Semua PA lolos QC milik petugas itu tampil di sini; setelah dicatat lunas, PA hilang dari daftar ini.</p>
        </div>

        @if(! $selectedOfficer)
            <p class="rounded-xl bg-slate-50 px-4 py-6 text-center text-sm text-slate-500">Pilih petugas dulu untuk melihat total PA, ID pelanggan, dan total nominalnya.</p>
        @else
            <div class="mb-4 grid gap-3 sm:grid-cols-3">
                <div class="rounded-xl bg-sky-50 p-4"><div class="text-[11px] font-bold uppercase tracking-[0.12em] text-sky-500">Petugas</div><div class="mt-2 text-lg font-extrabold text-slate-900">{{ $selectedOfficer->name }}</div></div>
                <div class="rounded-xl bg-sky-50 p-4"><div class="text-[11px] font-bold uppercase tracking-[0.12em] text-sky-500">Total PA</div><div class="mt-2 text-2xl font-extrabold text-slate-900">{{ number_format($eligiblePaOrders->count()) }}</div></div>
                <div class="rounded-xl bg-emerald-50 p-4"><div class="text-[11px] font-bold uppercase tracking-[0.12em] text-emerald-600">Total nominal</div><div class="mt-2 text-2xl font-extrabold text-emerald-800">Rp {{ number_format($eligiblePaOrders->count() * $amountPerPa, 0, ',', '.') }}</div><div class="mt-1 text-xs text-emerald-700">{{ number_format($eligiblePaOrders->count()) }} PA × Rp {{ number_format($amountPerPa, 0, ',', '.') }}</div></div>
            </div>

            <form method="POST" action="{{ route('admin.payments.batches.store') }}" enctype="multipart/form-data" class="space-y-4">
                @csrf
                <input type="hidden" name="officer_id" value="{{ $selectedOfficer->id }}">
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <label class="block text-xs font-semibold text-slate-600">Tanggal pembayaran<input type="date" name="payment_date" value="{{ old('payment_date', now()->toDateString()) }}" required class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></label>
                    <label class="block text-xs font-semibold text-slate-600">Metode<select name="method" required class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"><option value="">Pilih metode</option><option value="BANK_TRANSFER" @selected(old('method') === 'BANK_TRANSFER')>Transfer bank</option><option value="CASH" @selected(old('method') === 'CASH')>Tunai</option><option value="E_WALLET" @selected(old('method') === 'E_WALLET')>E-wallet</option><option value="OTHER" @selected(old('method') === 'OTHER')>Lainnya</option></select></label>
                    <label class="block text-xs font-semibold text-slate-600">Referensi transaksi<input type="text" name="reference_no" value="{{ old('reference_no') }}" maxlength="120" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" placeholder="Nomor transfer / referensi"></label>
                    <label class="block text-xs font-semibold text-slate-600">Bukti transfer / pembayaran<input type="file" name="proof_file" accept=".pdf,image/jpeg,image/png" required class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm"></label>
                </div>

                <div>
                    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                        <div class="text-sm font-semibold text-slate-800">ID pelanggan dari semua PA</div>
                        @if($eligiblePaOrders->isNotEmpty())
                            <label class="flex cursor-pointer items-center gap-2 text-sm font-bold text-sky-800">
                                <input type="checkbox" id="payment-select-all" checked class="h-4 w-4 rounded border-sky-300 text-sky-600">
                                Pilih semua ({{ $eligiblePaOrders->count() }} PA)
                            </label>
                        @endif
                    </div>
                    <div class="max-h-96 overflow-auto rounded-lg border border-slate-200">
                        <table class="w-full min-w-[760px] text-left text-sm">
                            <thead class="sticky top-0 bg-slate-50 text-xs text-slate-500"><tr><th class="px-3 py-2">No PA</th><th class="px-3 py-2">ID Pelanggan</th><th class="px-3 py-2">Nama Pelanggan</th><th class="px-3 py-2">Wilayah</th><th class="px-3 py-2">Nominal</th></tr></thead>
                            <tbody class="divide-y divide-slate-100">
                                @forelse($eligiblePaOrders as $paOrder)
                                    <tr>
                                        <td class="px-3 py-2"><label class="flex items-center gap-2"><input type="checkbox" name="pa_ids[]" value="{{ $paOrder->id }}" checked class="payment-pa-checkbox h-4 w-4 rounded border-slate-300 text-sky-600"><span class="font-semibold">{{ $paOrder->pa_number }}</span></label></td>
                                        <td class="px-3 py-2 font-semibold text-slate-700">{{ $paOrder->customer_id ?: '-' }}</td>
                                        <td class="px-3 py-2 text-slate-600">{{ $paOrder->customer_name ?: '-' }}</td>
                                        <td class="px-3 py-2 text-slate-600">{{ $paOrder->wilayah_display ?: '-' }}</td>
                                        <td class="px-3 py-2 font-semibold">Rp {{ number_format($amountPerPa, 0, ',', '.') }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="px-3 py-6 text-center text-sm text-slate-500">Tidak ada PA lolos QC yang belum dibayar untuk petugas ini. PA yang sudah lunas tidak tampil lagi.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <p id="payment-selected-summary" class="mt-2 text-sm font-bold text-slate-700"></p>
                </div>

                <label class="block text-xs font-semibold text-slate-600">Catatan batch<textarea name="notes" rows="2" maxlength="1000" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" placeholder="Catatan opsional">{{ old('notes') }}</textarea></label>
                <div class="flex justify-end"><button type="submit" @disabled($eligiblePaOrders->isEmpty()) class="rounded-lg bg-sky-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-sky-800 disabled:cursor-not-allowed disabled:bg-slate-300">Catat Lunas</button></div>
            </form>
        @endif
    </section>

    <section class="page-panel overflow-hidden">
        <div class="border-b border-slate-200 px-5 py-4"><h2 class="text-lg font-bold text-slate-900">Riwayat pembayaran lunas</h2></div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500"><tr><th class="px-4 py-3">Tanggal</th><th class="px-4 py-3">Petugas</th><th class="px-4 py-3">Metode / Referensi</th><th class="px-4 py-3">Total PA</th><th class="px-4 py-3">Nominal</th><th class="px-4 py-3">Bukti</th><th class="px-4 py-3">Pencatat</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($batches as $batch)
                        <tr class="align-top">
                            <td class="px-4 py-3">{{ $batch->payment_date->format('d/m/Y') }}<span class="block text-xs text-slate-400">Batch #{{ $batch->id }}</span></td>
                            <td class="px-4 py-3 font-semibold">{{ $batch->items->first()?->paOrder?->currentOfficer?->name ?? '-' }}</td>
                            <td class="px-4 py-3">{{ str_replace('_', ' ', $batch->method) }}<span class="block text-xs text-slate-500">{{ $batch->reference_no ?? '-' }}</span></td>
                            <td class="px-4 py-3">{{ $batch->items->count() }} PA</td>
                            <td class="px-4 py-3 font-semibold">Rp {{ number_format((float) $batch->items_sum_amount, 0, ',', '.') }}</td>
                            <td class="px-4 py-3"><a href="{{ route('admin.payments.batches.proof', $batch) }}" target="_blank" rel="noopener" class="font-semibold text-sky-700 underline">Lihat bukti</a></td>
                            <td class="px-4 py-3">{{ $batch->creator?->name ?? '-' }}<span class="block max-w-52 whitespace-pre-wrap break-words text-xs text-slate-500">{{ $batch->notes }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="px-4 py-8 text-center text-sm text-slate-500">Belum ada transaksi pembayaran pada rentang tanggal ini.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($batches->hasPages())<div class="border-t border-slate-100 px-5 py-3">{{ $batches->links() }}</div>@endif
    </section>
</div>
<script>
    const paymentSelectAll = document.getElementById('payment-select-all');
    const paymentCheckboxes = Array.from(document.querySelectorAll('.payment-pa-checkbox'));
    const paymentSummary = document.getElementById('payment-selected-summary');
    const amountPerPa = {{ $amountPerPa }};
    const syncPaymentSelection = () => {
        const selected = paymentCheckboxes.filter((checkbox) => checkbox.checked).length;
        if (paymentSelectAll) {
            paymentSelectAll.checked = paymentCheckboxes.length > 0 && selected === paymentCheckboxes.length;
            paymentSelectAll.indeterminate = selected > 0 && selected < paymentCheckboxes.length;
        }
        if (paymentSummary) {
            paymentSummary.textContent = selected + ' PA terpilih · total Rp ' + (selected * amountPerPa).toLocaleString('id-ID');
        }
    };
    paymentSelectAll?.addEventListener('change', () => {
        paymentCheckboxes.forEach((checkbox) => checkbox.checked = paymentSelectAll.checked);
        syncPaymentSelection();
    });
    paymentCheckboxes.forEach((checkbox) => checkbox.addEventListener('change', syncPaymentSelection));
    syncPaymentSelection();
</script>
@endsection
