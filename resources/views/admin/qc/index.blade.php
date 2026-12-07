@extends('layouts.admin')

@php
    $active = 'qc';
    $title = 'QC PA';
    $subtitle = 'Periksa PA berdasarkan kesiapan QC, kendala, revisi, dan hasil pemeriksaan';
@endphp

@section('title', 'QC PA')

@section('content')
    <div class="mb-6 flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
        <div>
            <span class="page-kicker">Quality Control</span>
            <h2 class="mt-3 text-2xl font-extrabold tracking-tight text-slate-900">QC PA</h2>
            <p class="mt-1 text-sm text-slate-500">Pilih PA untuk membuka detail dan memuat bukti foto sebelum melakukan pemeriksaan.</p>
        </div>
    </div>

    <div class="mb-5 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        @foreach($categories as $key => $label)
            <a href="{{ route('admin.qc.index', ['filter' => $key, 'q' => $search ?: null, 'per_page' => $perPage]) }}"
                @class([
                    'page-panel flex items-center justify-between gap-3 border p-4 transition hover:border-sky-300',
                    'border-sky-300 bg-sky-50 ring-1 ring-sky-100' => $filter === $key,
                    'border-transparent' => $filter !== $key,
                ])>
                <span class="text-sm font-bold {{ $filter === $key ? 'text-sky-800' : 'text-slate-700' }}">{{ $label }}</span>
                <span class="rounded-full px-3 py-1 text-xs font-bold {{ $filter === $key ? 'bg-sky-600 text-white' : 'bg-slate-100 text-slate-600' }}">{{ $categoryCounts[$key] }}</span>
            </a>
        @endforeach
    </div>

    <form method="GET" action="{{ route('admin.qc.export') }}" class="page-panel mb-5 p-4">
        <label class="mb-2 block text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">Export Data QC Lolos per Petugas</label>
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
            <select name="officer_id" required class="h-11 min-w-0 flex-1 rounded-xl border border-slate-200 bg-slate-50 px-3 text-sm text-slate-700">
                <option value="">Pilih petugas</option>
                @foreach($officers as $officer)
                    <option value="{{ $officer->id }}" @selected($selectedOfficerId === $officer->id)>{{ $officer->name }}{{ $officer->employee_code ? ' · ' . $officer->employee_code : '' }}</option>
                @endforeach
            </select>
            <button class="h-11 shrink-0 whitespace-nowrap rounded-xl bg-emerald-600 px-5 text-sm font-semibold text-white hover:bg-emerald-700">Export Excel</button>
        </div>
        <p class="mt-2 text-xs text-slate-400">Hanya PA yang sudah lolos QC. Excel berisi No PA, ID Pelanggan, Nama Pelanggan, dan gambar per bagian.</p>
    </form>

    <form method="GET" action="{{ route('admin.qc.index') }}" class="page-panel mb-5 flex flex-col gap-3 p-4 lg:flex-row">
        <input type="hidden" name="filter" value="{{ $filter }}">
        <input name="q" value="{{ $search }}" placeholder="Cari ID pelanggan, No PA, atau nama pelanggan..." class="min-w-0 flex-1 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700 placeholder:text-slate-400 focus:border-sky-400 focus:bg-white">
        <div class="flex flex-col gap-3 sm:flex-row">
            <label class="flex items-center gap-2 text-sm text-slate-600">
                Tampilkan
                <select name="per_page" class="rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm text-slate-700">
                    @foreach(\App\Support\PaginationOptions::PAGE_SIZES as $option)
                        <option value="{{ $option }}" @selected($perPage === $option)>{{ $option }}</option>
                    @endforeach
                </select>
                per halaman
            </label>
            <button class="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">Cari PA</button>
        </div>
    </form>

    <div class="page-panel overflow-x-auto">
        <div class="min-w-[900px]">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 text-[11px] uppercase tracking-[0.12em] text-slate-500">
                    <tr>
                        <th class="px-5 py-3 font-medium">No PA</th>
                        <th class="px-5 py-3 font-medium">ID Pelanggan</th>
                        <th class="px-5 py-3 font-medium">Nama Pelanggan</th>
                        <th class="px-5 py-3 font-medium">Wilayah</th>
                        <th class="px-5 py-3 font-medium">Status PA</th>
                        <th class="px-5 py-3 font-medium">Status QC</th>
                        <th class="px-5 py-3 font-medium text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($results as $paOrder)
                        <tr class="hover:bg-slate-50/70">
                            <td class="px-5 py-4 font-semibold text-slate-800">{{ $paOrder->pa_number }}</td>
                            <td class="px-5 py-4 text-slate-500">{{ $paOrder->customer_id ?? '-' }}</td>
                            <td class="px-5 py-4 text-slate-500">{{ $paOrder->customer_name ?? '-' }}</td>
                            <td class="px-5 py-4 text-slate-500">{{ $paOrder->wilayah_display ?? '-' }}</td>
                            <td class="px-5 py-4 text-slate-500">{{ $paOrder->current_status }}</td>
                            <td class="px-5 py-4">
                                @if($paOrder->qc_status === 'PASSED' || $paOrder->current_status === 'PASSED')
                                    <span class="rounded-full bg-emerald-100 px-2.5 py-1 text-[11px] font-semibold text-emerald-700 ring-1 ring-emerald-200">PASSED</span>
                                @elseif($paOrder->qc_status === 'REJECTED' || $paOrder->current_status === 'REJECTED')
                                    <span class="rounded-full bg-red-100 px-2.5 py-1 text-[11px] font-semibold text-red-700 ring-1 ring-red-200">REJECTED</span>
                                @elseif($paOrder->qc_status === 'PENDING')
                                    <span class="rounded-full bg-amber-100 px-2.5 py-1 text-[11px] font-semibold text-amber-700 ring-1 ring-amber-200">PENDING</span>
                                @elseif($filter === 'kendala')
                                    <span class="rounded-full bg-orange-100 px-2.5 py-1 text-[11px] font-semibold text-orange-700 ring-1 ring-orange-200">KENDALA</span>
                                @else
                                    <span class="rounded-full bg-amber-100 px-2.5 py-1 text-[11px] font-semibold text-amber-700 ring-1 ring-amber-200">BELUM QC</span>
                                @endif
                            </td>
                            <td class="px-5 py-4 text-right">
                                <a href="{{ route('admin.qc.show', $paOrder) }}" class="inline-flex items-center rounded-lg bg-sky-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-sky-700">
                                    {{ $filter === 'ready' ? 'Mulai QC' : ($filter === 'revisi' ? 'Lihat Revisi' : ($filter === 'reviewed' ? 'Lihat QC' : 'Buka PA')) }}
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-5 py-10 text-center text-sm text-slate-400">
                                Tidak ada PA pada kategori {{ strtolower($categories[$filter]) }}{{ $search !== '' ? ' yang cocok dengan "' . $search . '"' : '' }}.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($results->hasPages())
            <div class="border-t border-slate-100 px-5 py-3">{{ $results->links() }}</div>
        @endif
    </div>
@endsection
