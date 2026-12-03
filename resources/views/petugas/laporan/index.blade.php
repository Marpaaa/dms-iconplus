@extends('layouts.petugas')

@php
    $active = 'report';
    $title = 'Laporan Kepatuhan Harian';
    $subtitle = 'Ringkasan harian petugas';
@endphp

@section('title', 'Laporan Kepatuhan Harian')

@section('content')
    <div class="space-y-4" data-reveal>
        <section class="overflow-hidden rounded-3xl bg-gradient-to-br from-slate-950 to-slate-800 p-5 text-white shadow-[0_18px_40px_-24px_rgba(15,23,42,0.65)]">
            <x-mobile.pill-label tone="white">Operasional Harian</x-mobile.pill-label>
            <h1 class="mt-3 text-2xl font-extrabold tracking-tight">Laporan Kepatuhan Harian</h1>
            <p class="mt-1 text-sm text-slate-300">{{ now()->translatedFormat('l, d F Y') }}</p>
        </section>

        <div class="grid grid-cols-2 gap-3">
            <x-mobile.stat-box label="Total PA" :value="$summary['total_tasks']" />
            <x-mobile.stat-box label="Tingkat Penyelesaian" :value="$summary['completion_rate'] . '%'" tone="green" />
            <x-mobile.stat-box label="Menunggu QC" :value="$summary['pending_qc']" tone="blue" />
            <x-mobile.stat-box label="Kendala" :value="$summary['kendala_tasks']" tone="orange" />
        </div>

        <x-mobile.card class="p-5">
            <div class="flex items-start justify-between gap-3">
                <x-mobile.page-header title="Indikator Kepatuhan" subtitle="Kelengkapan bukti dan keselamatan kerja." />
                <a href="{{ route('petugas.tasks.index') }}" class="shrink-0 pt-1 text-xs font-extrabold text-sky-700">Kembali ke tugas</a>
            </div>
            <div class="mt-5 space-y-5">
                <x-mobile.progress-bar :percent="$summary['document_compliance']" label="Dokumentasi lengkap" />
                <x-mobile.progress-bar :percent="$summary['k3_compliance']" label="Checklist K3 selesai" tone="green" />
            </div>
        </x-mobile.card>

        <x-mobile.card class="p-5">
            <div class="flex items-start justify-between gap-3">
                <x-mobile.page-header title="Daftar PA Hari Ini" subtitle="Ringkasan tugas yang ditugaskan hari ini." />
                <x-mobile.pill-label tone="slate">{{ $tasks->count() }} item</x-mobile.pill-label>
            </div>
            <div class="mt-4 space-y-3">
                @forelse ($tasks as $task)
                    <article class="rounded-2xl border border-slate-100 bg-slate-50 p-4">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <h3 class="break-all font-mono text-sm font-extrabold text-slate-950">{{ $task->pa_number }}</h3>
                                <p class="mt-1 break-words text-sm font-semibold text-slate-700">{{ $task->customer_name ?? '-' }}</p>
                                <p class="mt-1 break-all font-mono text-xs text-slate-500">{{ $task->customer_id ?? '-' }}</p>
                            </div>
                            <x-mobile.status-badge :status="$task->current_status" />
                        </div>
                        <div class="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-3 text-xs text-slate-500">
                            <span>{{ $task->wilayah_display ?? '-' }}</span>
                            <span>{{ $task->evidences->count() }} bukti</span>
                        </div>
                    </article>
                @empty
                    <x-mobile.empty-state title="Belum ada PA yang ditugaskan hari ini." description="Tugas yang sudah ditetapkan akan muncul di daftar ini." />
                @endforelse
            </div>
        </x-mobile.card>
    </div>
@endsection
