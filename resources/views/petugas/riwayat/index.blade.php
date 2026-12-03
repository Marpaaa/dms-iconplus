@extends('layouts.petugas')

@php
    $active = 'history';
    $title = 'Riwayat Tugas';
    $subtitle = 'Daftar PA yang sudah selesai atau dengan kendala.';
@endphp

@section('title', 'Riwayat Tugas')

@section('content')
    <div class="space-y-4" data-reveal>
        <x-mobile.page-header eyebrow="Aktivitas lapangan" title="Riwayat Tugas" subtitle="Daftar PA yang sudah selesai atau dengan kendala." />

        @if (method_exists($history, 'perPage'))
            <x-mobile.card class="px-4">
                <x-pagination-size-form :per-page="$perPage" />
            </x-mobile.card>
        @endif

        <div class="space-y-3">
            @forelse ($history as $task)
                <x-mobile.card class="p-4">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0 flex-1">
                            <h2 class="break-all font-mono text-sm font-extrabold text-slate-950">{{ $task->pa_number }}</h2>
                            <p class="mt-1 text-[10px] font-extrabold uppercase tracking-wide text-slate-400">ID Pelanggan</p>
                            <p class="break-all font-mono text-xs font-bold text-slate-700">{{ $task->customer_id ?? '-' }}</p>
                        </div>
                        <div class="text-right">
                            <x-mobile.status-badge :status="$task->current_status" />
                            <p class="mt-2 text-xs font-semibold text-slate-500">{{ $task->completed_at?->translatedFormat('d F Y') ?? '-' }}</p>
                        </div>
                    </div>
                </x-mobile.card>
            @empty
                <x-mobile.empty-state title="Belum ada riwayat pekerjaan." description="PA yang selesai, dibayar, atau memiliki kendala akan tampil di sini." />
            @endforelse
        </div>

        @if (method_exists($history, 'hasPages') && $history->hasPages())
            <x-mobile.card class="px-4 py-2">
                {{ $history->links() }}
            </x-mobile.card>
        @endif
    </div>
@endsection
