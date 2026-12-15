@extends('layouts.admin')

@php
    $active = 'dashboard';
    $title = 'Dashboard — PLN ICON PLUS';
    $subtitle = 'Monitoring operasional & tracking SLA penarikan perangkat ONT';
@endphp

@section('title', 'Dashboard')

@section('content')
    <div class="mb-6 flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
        <div>
            <span class="page-kicker">
                <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                Dashboard
            </span>
            <h2 class="mt-3 text-2xl font-extrabold tracking-tight text-slate-900">Ringkasan Hari Ini</h2>
            <p class="mt-1 text-sm text-slate-500">{{ now()->translatedFormat('l, d F Y') }}</p>
        </div>

        @can('exportReport')
            <a href="{{ route('reports.export', array_filter($filters)) }}" class="inline-flex items-center gap-2 rounded-xl bg-sky-600 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-sky-600/20 hover:bg-sky-700">
                <x-dashboard-icon name="export" class="h-4 w-4" />
                Ekspor Laporan (.csv)
            </a>
        @endcan
    </div>

    <form method="GET" action="{{ route('dashboard') }}" class="mb-5 grid grid-cols-1 gap-3 border-b border-slate-200 pb-4 md:grid-cols-2 xl:grid-cols-[minmax(0,1.2fr)_minmax(0,1.8fr)_minmax(0,0.8fr)_auto_auto]">
        <label class="block text-xs font-semibold text-slate-600">KP<select name="kantor_perwakilan_id" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"><option value="">Semua KP</option>@foreach($kantorPerwakilan as $kp)<option value="{{ $kp->id }}" @selected((string) ($filters['kantor_perwakilan_id'] ?? '') === (string) $kp->id)>{{ $kp->kode }} · {{ $kp->nama }}</option>@endforeach</select></label>
        <div class="grid grid-cols-2 gap-3 md:col-span-2 xl:col-span-1">
            <label class="block text-xs font-semibold text-slate-600">Tanggal PA dari<input type="date" name="from_date" value="{{ $filters['from_date'] ?? '' }}" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></label>
            <label class="block text-xs font-semibold text-slate-600">Tanggal PA sampai<input type="date" name="to_date" value="{{ $filters['to_date'] ?? '' }}" class="mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></label>
        </div>
        <label class="block text-xs font-semibold text-slate-600">Kategori PA<select name="kategori_pa" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"><option value="">Semua Kategori</option><option value="All" @selected(($filters['kategori_pa'] ?? '') === 'All')>All</option><option value="Prioritas" @selected(($filters['kategori_pa'] ?? '') === 'Prioritas')>Prioritas</option></select></label>
        <div class="flex items-end gap-2 md:justify-end xl:justify-start">
            <button type="submit" class="w-full rounded-lg bg-slate-800 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-700 md:w-auto">Terapkan</button>
        </div>
        <div class="flex items-end md:justify-end xl:justify-start">
            <a href="{{ route('dashboard') }}" class="inline-flex w-full items-center justify-center rounded-lg px-3 py-2.5 text-sm font-semibold text-slate-600 hover:bg-slate-100 md:w-auto">Reset</a>
        </div>
    </form>

    <div x-data="{ showOthers: false }">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-5">
            <x-stat-card label="Total PA Deaktivasi" :value="number_format($total)" icon="list" tone="slate" />
            <x-stat-card label="Selesai / Done" :value="number_format($done).' ('.$statusPercentages['DONE'].'%)'" icon="list" tone="emerald" />
            <x-stat-card label="Diproses" :value="number_format($onProgress).' ('.$statusPercentages['ON_PROGRESS'].'%)'" icon="sync" tone="sky" />
            <x-stat-card label="Kendala" :value="number_format($kendala).' ('.$statusPercentages['KENDALA'].'%)'" icon="alert" tone="amber" />
            <button type="button" @click="showOthers = ! showOthers" :aria-expanded="showOthers.toString()" class="page-panel p-5 text-left transition hover:bg-slate-50">
                <span class="flex items-start justify-between gap-3">
                    <span class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">Lainnya</span>
                    <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-slate-100 text-slate-600 transition" :class="showOthers ? 'rotate-180' : ''">
                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" /></svg>
                    </span>
                </span>
                <span class="mt-3 block text-2xl font-extrabold tracking-tight text-slate-900" x-text="showOthers ? 'Sembunyikan' : 'Lihat detail'"></span>
                <span class="mt-1 block text-xs text-slate-400">Over SLA sampai Penolakan SN</span>
            </button>
        </div>

        <div x-show="showOthers" x-cloak x-transition class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
            <x-stat-card label="Over SLA" :value="number_format($overSla)" icon="clock" tone="red" />
            <x-stat-card label="QC Pending" :value="number_format($pendingQc)" icon="clock" tone="amber" />
            <x-stat-card label="BAST final" :value="number_format($bastIssued)" icon="list" tone="sky" />
            <x-stat-card label="Pembayaran tercatat" :value="'Rp '.number_format($paymentTotal, 0, ',', '.')" icon="list" tone="emerald" />
            <x-stat-card label="K3 awal & akhir lengkap" :value="$k3Compliance['percentage'].'%'" icon="check" tone="emerald" />
            <x-stat-card label="Penolakan SN" :value="number_format($snRejected)" icon="alert" tone="red" />
        </div>
    </div>

    <section class="mt-4 page-panel p-5 shadow-sm">
        <div class="mb-4">
            <h3 class="text-sm font-semibold text-slate-900">Funnel operasional</h3>
            <p class="text-xs text-slate-400">Jumlah PA pada setiap tahap siklus saat ini.</p>
        </div>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-6">
            @foreach($funnel as $stage)
                <div class="border-l-2 border-sky-500 pl-3">
                    <p class="text-xs text-slate-500">{{ $stage['label'] }}</p>
                    <p class="mt-1 text-xl font-bold text-slate-900">{{ number_format($stage['count']) }}</p>
                </div>
            @endforeach
        </div>
    </section>

    <div class="mt-6 grid grid-cols-2 gap-3 sm:grid-cols-4">
        <div class="page-panel p-4">
            <p class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">Assigned</p>
            <p class="mt-2 text-2xl font-extrabold tracking-tight text-slate-900">{{ number_format($todaySummary['assigned']) }}</p>
        </div>
        <div class="page-panel p-4">
            <p class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">Done</p>
            <p class="mt-2 text-2xl font-extrabold tracking-tight text-emerald-600">{{ number_format($todaySummary['done']) }}</p>
        </div>
        <div class="page-panel p-4">
            <p class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">On Progress</p>
            <p class="mt-2 text-2xl font-extrabold tracking-tight text-sky-600">{{ number_format($todaySummary['progress']) }}</p>
        </div>
        <div class="page-panel p-4">
            <p class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">Kendala</p>
            <p class="mt-2 text-2xl font-extrabold tracking-tight text-amber-600">{{ number_format($todaySummary['kendala']) }}</p>
        </div>
    </div>

    <section class="mt-6 page-panel p-5 shadow-sm">
        <div class="mb-5 flex flex-wrap items-start justify-between gap-3">
            <div>
                <h3 class="text-base font-bold text-slate-900">Monitoring Dismantle</h3>
                <p class="text-xs text-slate-400">Kategori PA: {{ $filters['kategori_pa'] ?? 'Semua Kategori' }} · grafik Done per minggu {{ $monitoring['weekly']['month_label'] }}</p>
            </div>
            <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-bold text-slate-600">Total {{ number_format($total) }} PA</span>
        </div>

        <div class="grid gap-5 xl:grid-cols-[minmax(0,2fr)_minmax(280px,1fr)]">
            <div class="rounded-2xl border border-slate-200 p-4">
                <div class="mb-4 flex items-center justify-between gap-3">
                    <h4 class="text-sm font-bold text-slate-800">Done per Minggu</h4>
                    <span class="text-xs font-semibold text-slate-400">Week 1 = tanggal 1–7, Week 2 = 8–14, dan seterusnya</span>
                </div>
                <div class="flex h-64 items-end gap-3 border-b border-slate-200 px-2 pt-6 sm:gap-6">
                    @foreach($monitoring['weekly']['weeks'] as $week)
                        <div class="flex h-full min-w-0 flex-1 flex-col items-center justify-end gap-2">
                            <span class="text-sm font-extrabold text-slate-800">{{ number_format($week['count']) }}</span>
                            <div class="w-full max-w-20 rounded-t-xl bg-gradient-to-t from-sky-700 to-sky-400" style="height: {{ max(2, round($week['count'] / $monitoring['weekly']['max'] * 82)) }}%"></div>
                            <div class="pb-2 text-center">
                                <p class="text-xs font-bold text-slate-700">{{ $week['label'] }}</p>
                                <p class="text-[10px] text-slate-400">{{ $week['range'] }}</p>
                            </div>
                        </div>
                    @endforeach
                </div>
                <p class="mt-3 text-right text-xs font-bold text-slate-600">Total Keseluruhan: {{ number_format($monitoring['weekly']['total']) }}</p>
            </div>

            <div class="overflow-hidden rounded-2xl border border-slate-200">
                <div class="bg-slate-800 px-4 py-3 text-sm font-bold text-white">Status</div>
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-50 text-[11px] uppercase tracking-[0.12em] text-slate-500"><tr><th class="px-4 py-3">Status</th><th class="px-4 py-3 text-right">Jumlah</th><th class="px-4 py-3 text-right">%</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr><td class="px-4 py-3 font-semibold text-emerald-700">● Done</td><td class="px-4 py-3 text-right font-bold">{{ number_format($monitoring['status']['done']['count']) }}</td><td class="px-4 py-3 text-right">{{ number_format($monitoring['status']['done']['percentage'], 2, ',', '.') }}%</td></tr>
                        <tr><td class="px-4 py-3 font-semibold text-amber-600">● On Progress</td><td class="px-4 py-3 text-right font-bold">{{ number_format($monitoring['status']['on_progress']['count']) }}</td><td class="px-4 py-3 text-right">{{ number_format($monitoring['status']['on_progress']['percentage'], 2, ',', '.') }}%</td></tr>
                        <tr><td class="px-4 py-3 font-semibold text-red-600">● Anomali</td><td class="px-4 py-3 text-right font-bold">{{ number_format($monitoring['status']['anomali']['count']) }}</td><td class="px-4 py-3 text-right">{{ number_format($monitoring['status']['anomali']['percentage'], 2, ',', '.') }}%</td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="mt-5 grid gap-5 lg:grid-cols-3">
            @foreach([
                ['title' => 'Detail Done', 'rows' => $monitoring['detail_done'], 'head' => 'Bulan PA', 'tone' => 'bg-emerald-600'],
                ['title' => 'Detail On Progress', 'rows' => $monitoring['detail_on_progress'], 'head' => 'On Progress', 'tone' => 'bg-amber-500'],
                ['title' => 'Detail Kendala', 'rows' => $monitoring['detail_kendala'], 'head' => 'Kendala', 'tone' => 'bg-red-600'],
            ] as $detail)
                <div class="overflow-hidden rounded-2xl border border-slate-200">
                    <div class="{{ $detail['tone'] }} px-4 py-3 text-sm font-bold text-white">{{ $detail['title'] }}</div>
                    <table class="w-full text-left text-sm">
                        <thead class="bg-slate-50 text-[11px] uppercase tracking-[0.12em] text-slate-500"><tr><th class="px-4 py-3">{{ $detail['head'] }}</th><th class="px-4 py-3 text-right">Total PA</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse($detail['rows'] as $row)
                                <tr><td class="px-4 py-3 text-slate-600">{{ $row['label'] }}</td><td class="px-4 py-3 text-right font-bold text-slate-800">{{ number_format($row['count']) }}</td></tr>
                            @empty
                                <tr><td colspan="2" class="px-4 py-6 text-center text-slate-400">Belum ada data</td></tr>
                            @endforelse
                        </tbody>
                        <tfoot class="bg-slate-50"><tr><td class="px-4 py-3 font-bold text-slate-700">Grand Total</td><td class="px-4 py-3 text-right font-extrabold text-slate-900">{{ number_format(collect($detail['rows'])->sum('count')) }}</td></tr></tfoot>
                    </table>
                </div>
            @endforeach
        </div>
    </section>

@endsection
