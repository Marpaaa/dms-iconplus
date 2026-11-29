@extends('layouts.admin')

@php
    $active = 'qc';
    $title = 'QC PA';
    $subtitle = 'Cari PA berdasarkan ID pelanggan, lalu review satu per satu';
@endphp

@section('title', 'QC PA')

@section('content')
    <div class="mb-6 flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
        <div>
            <span class="page-kicker">Quality Control</span>
            <h2 class="mt-3 text-2xl font-extrabold tracking-tight text-slate-900">QC PA</h2>
            <p class="mt-1 text-sm text-slate-500">Cari PA berdasarkan ID pelanggan atau No PA, lalu buka halaman QC-nya.</p>
        </div>
        <div class="page-panel px-4 py-3">
            <p class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">Menunggu QC</p>
            <p class="mt-1 text-2xl font-extrabold text-amber-600">{{ $pendingQcCount }} PA</p>
        </div>
    </div>

    <form method="GET" action="{{ route('admin.qc.index') }}" class="page-panel mb-5 flex flex-col gap-3 p-4 sm:flex-row">
        <input name="q" value="{{ $search }}" placeholder="Cari ID pelanggan, No PA, atau nama pelanggan..." class="min-w-0 flex-1 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700 placeholder:text-slate-400 focus:border-sky-400 focus:bg-white">
        <button class="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">Cari PA</button>
    </form>

    @if ($search !== '')
        <div class="page-panel overflow-x-auto">
            <div class="min-w-[800px]">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-50 text-[11px] uppercase tracking-[0.12em] text-slate-500">
                        <tr>
                            <th class="px-5 py-3 font-medium">No PA</th>
                            <th class="px-5 py-3 font-medium">ID Pelanggan</th>
                            <th class="px-5 py-3 font-medium">Nama Pelanggan</th>
                            <th class="px-5 py-3 font-medium">Wilayah</th>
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
                                <td class="px-5 py-4 text-slate-500">{{ $paOrder->region?->kabupaten_kota ?? '-' }}</td>
                                <td class="px-5 py-4">
                                    @if($paOrder->qc_status === 'PASSED')
                                        <span class="rounded-full bg-emerald-100 px-2.5 py-1 text-[11px] font-semibold text-emerald-700 ring-1 ring-emerald-200">PASSED</span>
                                    @elseif($paOrder->qc_status === 'REJECTED')
                                        <span class="rounded-full bg-red-100 px-2.5 py-1 text-[11px] font-semibold text-red-700 ring-1 ring-red-200">REJECTED</span>
                                    @else
                                        <span class="rounded-full bg-amber-100 px-2.5 py-1 text-[11px] font-semibold text-amber-700 ring-1 ring-amber-200">PENDING</span>
                                    @endif
                                </td>
                                <td class="px-5 py-4 text-right">
                                    <a href="{{ route('admin.qc.show', $paOrder) }}" class="inline-flex items-center rounded-lg bg-sky-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-sky-700">Buka QC</a>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-5 py-10 text-center text-sm text-slate-400">Tidak ada PA yang cocok dengan "{{ $search }}".</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif
@endsection
