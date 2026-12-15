@extends('layouts.petugas')

@php($active = 'tugas')

@section('title', 'Notifikasi')

@section('content')
    <div class="space-y-4">
        <div>
            <h1 class="text-xl font-extrabold text-slate-900">Notifikasi</h1>
            <p class="mt-1 text-sm text-slate-500">Penugasan baru dari Admin akan muncul di sini.</p>
        </div>

        @forelse ($notifications as $notification)
            <a href="{{ route('petugas.tasks.index') }}" class="block rounded-3xl border {{ $notification->read_at ? 'border-slate-100 bg-white' : 'border-sky-200 bg-sky-50' }} p-4 shadow-sm">
                <div class="flex items-start gap-3">
                    <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-2xl bg-sky-100 text-sky-700">
                        <x-dashboard-icon name="bell" class="h-5 w-5" />
                    </span>
                    <span class="min-w-0">
                        <span class="block text-sm font-semibold leading-relaxed text-slate-800">{{ $notification->message }}</span>
                        <span class="mt-1 block text-xs text-slate-400">{{ $notification->created_at?->translatedFormat('d M Y, H:i') }}</span>
                    </span>
                    @unless ($notification->read_at)
                        <span class="mt-1 h-2.5 w-2.5 shrink-0 rounded-full bg-sky-500"></span>
                    @endunless
                </div>
            </a>
        @empty
            <div class="rounded-3xl border border-slate-100 bg-white p-6 text-center shadow-sm">
                <p class="text-sm font-semibold text-slate-700">Belum ada notifikasi</p>
                <p class="mt-1 text-sm text-slate-400">Kalau Admin menugaskan PA baru, kabarnya muncul di sini.</p>
            </div>
        @endforelse
    </div>
@endsection
