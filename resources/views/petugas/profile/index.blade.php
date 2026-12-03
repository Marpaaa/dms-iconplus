@extends('layouts.petugas')

@php
    $active = 'profile';
    $title = 'Profil Petugas';
    $subtitle = 'Info akun dan data operasional';
    $profileName = $officer?->name ?? $user->name;
    $nameParts = preg_split('/\s+/', trim((string) $profileName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $initials = strtoupper(substr($nameParts[0] ?? 'P', 0, 1) . (count($nameParts) > 1 ? substr(end($nameParts), 0, 1) : ''));
@endphp

@section('title', 'Profil Petugas')

@section('content')
    <div class="space-y-4" data-reveal>
        <section class="overflow-hidden rounded-3xl bg-gradient-to-br from-[#0F5E73] to-slate-950 p-5 text-white shadow-[0_18px_40px_-24px_rgba(15,94,115,0.7)]">
            <div class="flex items-center gap-4">
                <div class="flex h-[72px] w-[72px] shrink-0 items-center justify-center rounded-3xl bg-white/10 text-2xl font-extrabold ring-1 ring-white/20">{{ $initials }}</div>
                <div class="min-w-0">
                    <x-mobile.pill-label tone="white">Petugas</x-mobile.pill-label>
                    <h1 class="mt-2 break-words text-xl font-extrabold">{{ $profileName }}</h1>
                    <p class="mt-0.5 break-all font-mono text-sm text-cyan-100">{{ $officer?->employee_code ?? 'Belum ada NIP' }}</p>
                </div>
            </div>
        </section>

        <x-mobile.card class="p-5">
            <x-mobile.page-header title="Data Akun" />
            <dl class="mt-3 divide-y divide-slate-100">
                <div class="flex items-start justify-between gap-4 py-3">
                    <dt class="shrink-0 text-sm text-slate-500">Nama</dt>
                    <dd class="min-w-0 break-words text-right text-sm font-bold text-slate-800">{{ $profileName }}</dd>
                </div>
                <div class="flex items-start justify-between gap-4 py-3">
                    <dt class="shrink-0 text-sm text-slate-500">Email</dt>
                    <dd class="min-w-0 break-all text-right text-sm font-bold text-slate-800">{{ $user->email }}</dd>
                </div>
                <div class="flex items-start justify-between gap-4 py-3">
                    <dt class="shrink-0 text-sm text-slate-500">Nomor HP</dt>
                    <dd class="min-w-0 break-words text-right text-sm font-bold text-slate-800">{{ $officer?->phone ?? '-' }}</dd>
                </div>
                <div class="flex items-start justify-between gap-4 py-3">
                    <dt class="shrink-0 text-sm text-slate-500">NIP / Kode Petugas</dt>
                    <dd class="min-w-0 break-all text-right font-mono text-sm font-bold text-slate-800">{{ $officer?->employee_code ?? '-' }}</dd>
                </div>
                <div class="flex items-start justify-between gap-4 py-3">
                    <dt class="shrink-0 text-sm text-slate-500">Wilayah</dt>
                    <dd class="min-w-0 break-words text-right text-sm font-bold text-slate-800">{{ $officer?->region?->kabupaten_kota ?? 'Belum ditentukan' }}</dd>
                </div>
            </dl>
        </x-mobile.card>

        <x-mobile.card class="p-5">
            <x-mobile.page-header title="Target Harian" />
            <div class="mt-4 grid grid-cols-2 gap-3">
                <x-mobile.stat-box label="Target" :value="$officer?->daily_target ?? 0" />
                <x-mobile.stat-box label="Status" :value="$officer?->is_active ? 'Aktif' : 'Nonaktif'" :tone="$officer?->is_active ? 'green' : 'red'" />
            </div>
        </x-mobile.card>

        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <x-mobile.btn-danger-soft type="submit" class="w-full">
                <x-dashboard-icon name="logout" class="h-4 w-4" />Keluar
            </x-mobile.btn-danger-soft>
        </form>
    </div>
@endsection
