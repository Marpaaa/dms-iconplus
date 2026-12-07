@extends('layouts.admin')

@section('content')
<div class="space-y-5">
    <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
        <div>
            <span class="page-kicker">Pembayaran</span>
            <h1 class="mt-3 text-2xl font-extrabold tracking-tight text-slate-900">Pembayaran per Petugas</h1>
            <p class="mt-1 text-sm text-slate-500">Diambil dari PA yang lolos QC, bukan dari BAST. Nominal tetap Rp {{ number_format($amountPerPa, 0, ',', '.') }} per PA.</p>
        </div>
        @if($selectedOfficer)
            <a href="{{ route('admin.payments.export', ['officer_id' => $selectedOfficer->id]) }}" class="inline-flex items-center gap-2 rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-2 text-sm font-semibold text-emerald-800 hover:bg-emerald-100">Export Petugas</a>
        @endif
    </div>

    @if(session('success'))
        <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-700">{{ session('success') }}</div>
    @endif
    @if($errors->any())
        <div role="alert" class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ $errors->first() }}</div>
    @endif

    <form method="GET" action="{{ route('admin.payments.index') }}" class="border-b border-slate-200 pb-4">
        <label class="block max-w-xl text-xs font-semibold text-slate-600">Petugas
            <select name="officer_id" onchange="this.form.submit()" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                <option value="">Pilih petugas</option>
                @foreach($officers as $officer)
                    <option value="{{ $officer->id }}" @selected($selectedOfficer?->id === $officer->id)>{{ $officer->name }}{{ $officer->employee_code ? ' · ' . $officer->employee_code : '' }}</option>
                @endforeach
            </select>
        </label>
    </form>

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

            <form method="POST" action="{{ route('admin.payments.batches.store') }}" class="space-y-4">
                @csrf
                <input type="hidden" name="officer_id" value="{{ $selectedOfficer->id }}">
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

                <div class="flex justify-end"><button type="submit" @disabled($eligiblePaOrders->isEmpty()) class="rounded-lg bg-sky-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-sky-800 disabled:cursor-not-allowed disabled:bg-slate-300">Catat Lunas</button></div>
            </form>
        @endif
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
