@extends('layouts.admin')

@php
    $active = 'qc';
    $title = 'QC PA ' . $paOrder->pa_number;
    $subtitle = 'Detail QC satu PA';
    $qcStatus = $paOrder->qc_status;
    $statusStyle = $qcStatus === 'PASSED'
        ? 'bg-emerald-100 text-emerald-700 ring-emerald-200'
        : ($qcStatus === 'REJECTED'
            ? 'bg-red-100 text-red-700 ring-red-200'
            : 'bg-amber-100 text-amber-700 ring-amber-200');
    $statusLabel = $qcStatus === 'PASSED' ? 'LOLOS QC' : ($qcStatus === 'REJECTED' ? 'DITOLAK QC' : 'MENUNGGU QC');
@endphp

@section('title', 'QC PA ' . $paOrder->pa_number)

@section('content')
    <div class="mb-6 flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
        <div>
            <span class="page-kicker">Quality Control</span>
            <h2 class="mt-3 flex flex-wrap items-center gap-3 text-2xl font-extrabold tracking-tight text-slate-900">
                QC PA {{ $paOrder->pa_number }}
                <span class="rounded-full px-3 py-1 text-[11px] font-bold tracking-wide ring-1 {{ $statusStyle }}">{{ $statusLabel }}</span>
            </h2>
            <p class="mt-1 text-sm text-slate-500">{{ $paOrder->customer_name ?? 'Review hasil kerja petugas sebelum dinyatakan siap BAST.' }}</p>
        </div>
        <a href="{{ route('admin.qc.index') }}" class="inline-flex items-center rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">← Kembali ke Pencarian QC</a>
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

    {{-- Kartu info utama: NO PA, ID Pelanggan, Wilayah, Petugas, Status QC --}}
    <div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="page-panel p-4">
            <p class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">ID Pelanggan</p>
            <p class="mt-2 truncate text-lg font-extrabold text-slate-900" title="{{ $paOrder->customer_id ?? '' }}">{{ $paOrder->customer_id ?? '-' }}</p>
        </div>
        <div class="page-panel p-4">
            <p class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">Wilayah</p>
            <p class="mt-2 truncate text-lg font-extrabold text-slate-900" title="{{ $paOrder->kabupaten_display ?? '' }}">{{ $paOrder->kabupaten_display ?? '-' }}</p>
            <p class="mt-0.5 truncate text-xs text-slate-400">{{ $paOrder->kecamatan_display ?? '' }}{{ $paOrder->kelurahan_display ? ' · ' . $paOrder->kelurahan_display : '' }}</p>
        </div>
        <div class="page-panel p-4">
            <p class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">Petugas</p>
            <p class="mt-2 truncate text-lg font-extrabold text-slate-900">{{ $paOrder->currentOfficer?->user?->name ?? $paOrder->currentOfficer?->name ?? '-' }}</p>
            <p class="mt-0.5 truncate text-xs text-slate-400">{{ $paOrder->currentOfficer?->employee_code ?? '' }}</p>
        </div>
        <div class="page-panel p-4">
            <p class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">Status QC</p>
            <p class="mt-2"><span class="rounded-full px-3 py-1 text-xs font-bold ring-1 {{ $statusStyle }}">{{ $qcStatus ?? 'PENDING' }}</span></p>
            <p class="mt-2 truncate text-xs text-slate-400">{{ $paOrder->pa_date?->format('d M Y') ?? '' }} · {{ $paOrder->aging }} hari</p>
        </div>
    </div>

    {{-- Data & catatan yang diisi petugas di lapangan --}}
    <section class="page-panel mb-5 p-5">
        <h3 class="text-lg font-bold text-slate-900">Hasil Kerja Petugas</h3>
        <p class="text-xs text-slate-400">Data yang diisi petugas di lapangan — dicek di sini sebelum Approve.</p>
        <dl class="mt-4 grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
            <div class="rounded-2xl border border-slate-200 bg-slate-50 p-3"><dt class="text-slate-400">ID PLN</dt><dd class="mt-1 font-mono font-semibold text-slate-700">{{ $paOrder->id_pln ?: '-' }}</dd></div>
            <div class="rounded-2xl border border-slate-200 bg-slate-50 p-3"><dt class="text-slate-400">Status KWH Meter</dt><dd class="mt-1 font-semibold text-slate-700">{{ $paOrder->kwh_status ?: '-' }}</dd></div>
            <div class="sm:col-span-2 rounded-2xl border border-slate-200 bg-slate-50 p-3"><dt class="text-slate-400">Catatan KWH (petugas)</dt><dd class="mt-1 font-semibold text-slate-700">{{ $paOrder->kwh_note ?: '-' }}</dd></div>
            <div class="sm:col-span-2 rounded-2xl border border-slate-200 bg-slate-50 p-3"><dt class="text-slate-400">Keterangan Kendala (petugas)</dt><dd class="mt-1 font-semibold text-slate-700">{{ $paOrder->notes ?: '-' }}</dd></div>
            <div class="rounded-2xl border border-slate-200 bg-slate-50 p-3"><dt class="text-slate-400">SN ONT — ketik manual (biar tidak salah ambil ONT)</dt><dd class="mt-1">
                <form method="POST" action="{{ route('admin.qc.sn', $paOrder) }}" class="flex gap-2">
                    @csrf @method('PATCH')
                    <input type="text" name="serial_number_ont" value="{{ old('serial_number_ont', $paOrder->serial_number_ont) }}" maxlength="120" placeholder="Ketik SN ONT dari foto belakang ONT" class="min-w-0 flex-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 font-mono text-sm font-semibold text-slate-700">
                    <button type="submit" class="shrink-0 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white hover:bg-slate-800">Simpan</button>
                </form>
            </dd></div>
            <div class="rounded-2xl border border-slate-200 bg-slate-50 p-3"><dt class="text-slate-400">Kondisi ONT</dt><dd class="mt-1 font-semibold text-slate-700">{{ $paOrder->kondisi_ont ?: '-' }}</dd></div>
        </dl>
    </section>

    @if($paOrder->qc_note)
        <div class="mb-5 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            <span class="font-bold">Catatan:</span> {{ $paOrder->qc_note }}
        </div>
    @endif

    <form method="POST" action="{{ route('admin.qc.review', $paOrder) }}">
        @csrf
        <div class="grid grid-cols-1 gap-5 xl:grid-cols-5">
            {{-- Bukti Foto --}}
            <section class="page-panel p-5 xl:col-span-2">
                <div class="mb-4 flex items-center justify-between">
                    <h3 class="text-lg font-bold text-slate-900">Bukti Foto</h3>
                    <span class="rounded-full bg-slate-100 px-2.5 py-1 text-[11px] font-semibold text-slate-500">{{ $paOrder->evidences->count() }} foto</span>
                </div>
                @php $missingEvidence = $paOrder->missingRequiredEvidence(); @endphp
                @if(! empty($missingEvidence))
                    <div class="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                        <p class="font-bold">Foto wajib belum lengkap — Approve tidak bisa dilakukan:</p>
                        <ul class="mt-1 list-disc pl-5">
                            @foreach($missingEvidence as $label)
                                <li>{{ $label }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
                @if($paOrder->evidences->isNotEmpty())
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                        @foreach($paOrder->evidences as $evidence)
                            <a href="{{ route('evidence.show', $evidence) }}" target="_blank" class="group overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm hover:border-sky-300" title="{{ $evidence->type }}">
                                <img src="{{ route('evidence.show', $evidence) }}" alt="Bukti {{ $evidence->type }}" class="h-28 w-full object-cover transition group-hover:scale-[1.03]">
                                <p class="truncate px-2 py-1.5 text-center text-[11px] font-medium text-slate-500">{{ $evidence->type }}</p>
                            </a>
                        @endforeach
                    </div>
                @else
                    <div class="rounded-2xl border border-dashed border-slate-300 bg-slate-50 px-4 py-10 text-center">
                        <p class="text-sm font-semibold text-slate-500">Belum ada foto</p>
                        <p class="mt-1 text-xs text-slate-400">Bukti foto belum diunggah untuk PA ini.</p>
                    </div>
                @endif
            </section>

            {{-- Checklist QC per kategori --}}
            <section class="page-panel p-5 xl:col-span-3">
                <div class="mb-4">
                    <h3 class="text-lg font-bold text-slate-900">Checklist QC</h3>
                    <p class="text-xs text-slate-400">Centang yang sudah sesuai. Semua kategori harus lolos sebelum Approve.</p>
                </div>
                <div class="space-y-4">
                    @foreach(App\Models\PaOrder::blueprintQcCategories() as $key => $category)
                        @php
                            $checkKey = array_key_first($category['checks']);
                            $isChecked = old("qc_checks.{$checkKey}", true);
                            $isChecked = filter_var($isChecked, FILTER_VALIDATE_BOOLEAN);
                        @endphp
                        <div class="rounded-2xl border border-slate-200 bg-slate-50 p-4" data-qc-category="{{ $key }}">
                            <label class="flex items-start gap-3 text-sm font-bold text-slate-800">
                                <input type="checkbox" name="qc_checks[{{ $checkKey }}]" value="1" class="mt-0.5 h-5 w-5 shrink-0 rounded border-slate-300 text-sky-600 focus:ring-sky-500" data-qc-check @checked($isChecked)>
                                <span class="flex items-center gap-2">
                                    <span class="flex h-6 w-6 items-center justify-center rounded-full bg-sky-600 text-[11px] font-bold text-white">{{ $key }}</span>
                                    {{ $key }}. {{ $category['label'] }}
                                </span>
                            </label>
                            <div class="mt-3 grid gap-3 {{ $isChecked ? 'hidden' : '' }}" data-qc-failure>
                                <label class="block text-xs font-semibold text-slate-600">
                                    Alasan bagian {{ $key }}
                                    <select name="qc_failures[{{ $key }}][reason_id]" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm text-slate-700">
                                        <option value="">-- Pilih alasan --</option>
                                        @foreach($reasons->get($key, collect()) as $reason)
                                            <option value="{{ $reason->id }}" @selected((string) old("qc_failures.{$key}.reason_id") === (string) $reason->id)>{{ $reason->label }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <label class="block text-xs font-semibold text-slate-600">
                                    Catatan bagian {{ $key }}
                                    <textarea name="qc_failures[{{ $key }}][note]" rows="2" maxlength="1000" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700" placeholder="Catatan untuk petugas...">{{ old("qc_failures.{$key}.note") }}</textarea>
                                </label>
                            </div>
                        </div>
                    @endforeach
                </div>
                <script>
                    document.querySelectorAll('[data-qc-category]').forEach((category) => {
                        const check = category.querySelector('[data-qc-check]');
                        const failure = category.querySelector('[data-qc-failure]');
                        const update = () => failure.classList.toggle('hidden', check.checked);
                        check.addEventListener('change', update);
                        update();
                    });
                </script>
            </section>
        </div>

        {{-- Form keputusan --}}
        <section class="page-panel mt-5 p-5">
            <h3 class="text-lg font-bold text-slate-900">Keputusan QC</h3>
            <p class="mt-1 text-xs text-slate-400">Approve jika semua bagian A–F dicentang. Reject jika ada bagian yang tidak dicentang, lalu pilih alasan dan isi catatan pada bagian tersebut.</p>
            <div class="mt-4 flex gap-2">
                <button type="submit" name="decision" value="approve" class="flex-1 rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-emerald-600/20 hover:bg-emerald-500" onclick="return confirm('Approve QC untuk PA ini?')">✓ Approve</button>
                <button type="submit" name="decision" value="reject" class="flex-1 rounded-xl bg-red-600 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-red-600/20 hover:bg-red-500" onclick="return confirm('Reject QC untuk PA ini?')">✕ Reject</button>
            </div>
        </section>
    </form>
@endsection
