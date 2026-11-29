@extends('layouts.admin')

@php
    $active = 'qc';
    $title = 'QC PA ' . $paOrder->pa_number;
    $subtitle = 'Detail QC satu PA';
@endphp

@section('title', 'QC PA ' . $paOrder->pa_number)

@section('content')
    <div class="mb-6 flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
        <div>
            <span class="page-kicker">Quality Control</span>
            <h2 class="mt-3 text-2xl font-extrabold tracking-tight text-slate-900">QC PA {{ $paOrder->pa_number }}</h2>
            <p class="mt-1 text-sm text-slate-500">Review hasil kerja petugas sebelum dinyatakan siap BAST.</p>
        </div>
        <a href="{{ route('admin.qc.index') }}" class="inline-flex items-center rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">Kembali ke Pencarian QC</a>
    </div>

    @if(session('success'))
        <div class="mb-4 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
            {{ session('success') }}
        </div>
    @endif

    @if(session('error'))
        <div class="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
            {{ session('error') }}
        </div>
    @endif

    @if($errors->any())
        <div class="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
            <ul class="list-disc pl-5">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="mb-5 flex flex-wrap gap-2 text-xs text-slate-700">
        @foreach(App\Models\PaOrder::blueprintQcCategories() as $key => $category)
            <span class="rounded-full border border-sky-200 bg-white px-2.5 py-1 font-medium">{{ $key }}. {{ $category['label'] }}</span>
        @endforeach
    </div>

    <div class="page-panel overflow-x-auto">
        <div class="min-w-[1100px]">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 text-[11px] uppercase tracking-[0.12em] text-slate-500">
                    <tr>
                        <th class="px-5 py-3 font-medium">No PA</th>
                        <th class="px-5 py-3 font-medium">ID Pelanggan</th>
                        <th class="px-5 py-3 font-medium">Bukti Foto</th>
                        <th class="px-5 py-3 font-medium">Wilayah</th>
                        <th class="px-5 py-3 font-medium">Petugas</th>
                        <th class="px-5 py-3 font-medium">Status QC</th>
                        <th class="px-5 py-3 font-medium">Catatan</th>
                        <th class="w-[350px] max-w-[350px] px-5 py-3 text-left font-medium">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <tr class="align-top">
                        <td class="px-5 py-4">
                            <p class="font-semibold text-slate-800">{{ $paOrder->pa_number }}</p>
                            <p class="mt-1 text-xs text-slate-400">{{ $paOrder->customer_name ?? '-' }}</p>
                        </td>
                        <td class="px-5 py-4 text-slate-500">{{ $paOrder->customer_id ?? '-' }}</td>
                        <td class="px-5 py-4">
                            @if($paOrder->evidences->isNotEmpty())
                                <div class="flex flex-wrap gap-2">
                                    @foreach($paOrder->evidences as $evidence)
                                        <a href="{{ route('evidence.show', $evidence) }}" target="_blank" class="inline-block overflow-hidden rounded-lg border border-slate-200 bg-white shadow-sm hover:border-sky-300" title="{{ $evidence->type }}">
                                            <img src="{{ route('evidence.show', $evidence) }}" alt="Bukti {{ $evidence->type }}" class="h-16 w-16 object-cover">
                                        </a>
                                    @endforeach
                                </div>
                            @else
                                <span class="text-xs text-slate-400">Belum ada foto</span>
                            @endif
                        </td>
                        <td class="px-5 py-4 text-slate-500">{{ $paOrder->region?->kabupaten_kota ?? '-' }}</td>
                        <td class="px-5 py-4 text-slate-500">{{ $paOrder->currentOfficer?->user?->name ?? $paOrder->currentOfficer?->name ?? '-' }}</td>
                        <td class="px-5 py-4">
                            @if($paOrder->qc_status === 'PASSED')
                                <span class="rounded-full bg-emerald-100 px-2.5 py-1 text-[11px] font-semibold text-emerald-700 ring-1 ring-emerald-200">PASSED</span>
                            @elseif($paOrder->qc_status === 'REJECTED')
                                <span class="rounded-full bg-red-100 px-2.5 py-1 text-[11px] font-semibold text-red-700 ring-1 ring-red-200">REJECTED</span>
                            @else
                                <span class="rounded-full bg-amber-100 px-2.5 py-1 text-[11px] font-semibold text-amber-700 ring-1 ring-amber-200">PENDING</span>
                            @endif
                        </td>
                        <td class="px-5 py-4 text-slate-600">{{ $paOrder->qc_note ?? '-' }}</td>
                        <td class="w-[350px] max-w-[350px] px-5 py-4 align-top">
                            <form method="POST" action="{{ route('admin.qc.review', $paOrder) }}" class="flex w-full max-w-[320px] flex-col gap-3">
                                @csrf
                                <div class="grid w-full gap-2 rounded-xl border border-slate-200 bg-slate-50 p-3 text-left sm:grid-cols-2">
                                    @foreach(App\Models\PaOrder::blueprintQcChecklist() as $key => $label)
                                        <label class="flex items-center gap-2 text-xs text-slate-700">
                                            <input type="checkbox" name="qc_checks[{{ $key }}]" value="1" class="h-4 w-4 rounded border-slate-300 text-sky-600 focus:ring-sky-500" checked>
                                            <span>{{ $label }}</span>
                                        </label>
                                    @endforeach
                                </div>
                                <textarea name="qc_note" rows="3" class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 focus:border-sky-400 focus:outline-none" placeholder="Catatan QC untuk PA ini...">{{ old('qc_note', $paOrder->qc_note) }}</textarea>
                                <div class="flex w-full flex-col gap-2 sm:flex-row sm:items-center">
                                    <select name="reason_id" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-2.5 py-2 text-xs text-slate-700 sm:max-w-[180px]">
                                        <option value="">-- Pilih alasan --</option>
                                        @foreach($reasons as $reason)
                                            <option value="{{ $reason->id }}">{{ $reason->label }}</option>
                                        @endforeach
                                    </select>
                                    <div class="flex gap-2">
                                        <button type="submit" name="decision" value="approve" class="rounded-xl bg-emerald-600 px-3 py-2 text-xs font-semibold text-white hover:bg-emerald-500">Approve</button>
                                        <button type="submit" name="decision" value="reject" class="rounded-xl bg-red-600 px-3 py-2 text-xs font-semibold text-white hover:bg-red-500">Reject</button>
                                    </div>
                                </div>
                            </form>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
@endsection
