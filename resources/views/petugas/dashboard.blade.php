@extends('layouts.petugas')

@php
    $active = 'dashboard';
    $title = 'Tugas Saya';
    $completion = $target > 0 ? round(($progress / $target) * 100) : 0;
    $routeData = $routeData ?? [];
    $routeOrigin = $routeOrigin ?? null;
    $routeOriginName = $routeOriginName ?? null;
    $officer = $officer ?? null;

    $hour = (int) now()->format('H');
    $greeting = $hour < 11 ? 'Selamat pagi' : ($hour < 15 ? 'Selamat siang' : ($hour < 19 ? 'Selamat sore' : 'Selamat malam'));
    $officerName = $officer?->name ?? 'Petugas';
    $nameParts = preg_split('/\s+/', trim($officerName)) ?: [];
    $initials = strtoupper(mb_substr($nameParts[0] ?? 'P', 0, 1) . mb_substr($nameParts[1] ?? '', 0, 1));
    $kpName = $officer?->kantorPerwakilan?->nama;
    $regionName = $officer?->region?->kabupaten_kota;
    $nextMeta = $nextTask ? ($routeData[$nextTask->id] ?? null) : null;
    $kendalaCount = $tasks->where('current_status', 'KENDALA')->count();
@endphp

@section('title', 'Tugas Saya')

@section('content')
    <div class="mx-auto w-full max-w-[440px] px-4 pb-6 pt-5" data-reveal>
        {{-- Sapaan --}}
        <header class="flex items-center gap-3.5">
            <div class="flex h-12 w-12 flex-none items-center justify-center rounded-2xl bg-brand-600 text-base font-extrabold text-white">{{ $initials }}</div>
            <div class="min-w-0">
                <p class="text-sm text-slate-500">{{ $greeting }},</p>
                <h1 class="truncate text-xl font-extrabold tracking-tight text-slate-900">{{ $officerName }}</h1>
            </div>
        </header>

        @if ($kpName || $regionName)
            <div class="mt-3 flex flex-wrap gap-2">
                @if ($kpName)
                    <span class="rounded-full bg-brand-50 px-3 py-1.5 text-xs font-bold text-brand-700">{{ $kpName }}</span>
                @endif
                @if ($regionName)
                    <span class="rounded-full bg-slate-100 px-3 py-1.5 text-xs font-bold text-slate-600">{{ $regionName }}</span>
                @endif
            </div>
        @endif

        {{-- Operasional hari ini: satu kartu, progres + 3 angka --}}
        <section class="page-panel mt-5 p-5">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <span class="page-kicker">Operasional hari ini</span>
                    <p class="mt-3 text-sm text-slate-500">{{ now()->translatedFormat('l, d F Y') }}</p>
                </div>
                <div class="text-right">
                    <p class="text-3xl font-extrabold text-slate-900">{{ $progress }}<span class="text-lg font-semibold text-slate-400">/{{ $target }}</span></p>
                    <p class="mt-0.5 text-[11px] font-bold uppercase tracking-wider text-slate-400">Selesai</p>
                </div>
            </div>

            <div class="mt-5">
                <div class="mb-2 flex justify-between text-xs font-semibold text-slate-500">
                    <span>Progress aktivasi</span>
                    <span class="text-slate-700">{{ $completion }}%</span>
                </div>
                <div class="h-2 overflow-hidden rounded-full bg-slate-100">
                    <div class="h-full rounded-full bg-brand-500 transition-all duration-700" style="width: {{ $completion }}%"></div>
                </div>
            </div>

            <div class="mt-5 grid grid-cols-3 divide-x divide-slate-100 border-t border-slate-100 pt-4 text-center">
                <div>
                    <p class="text-[10px] font-bold uppercase tracking-[0.14em] text-slate-400">Total</p>
                    <p class="mt-1 text-2xl font-extrabold text-slate-900">{{ $target }}</p>
                </div>
                <div>
                    <p class="text-[10px] font-bold uppercase tracking-[0.14em] text-slate-400">Selesai</p>
                    <p class="mt-1 text-2xl font-extrabold text-emerald-600">{{ $progress }}</p>
                </div>
                <div>
                    <p class="text-[10px] font-bold uppercase tracking-[0.14em] text-slate-400">Kendala</p>
                    <p class="mt-1 text-2xl font-extrabold text-amber-600">{{ $kendalaCount }}</p>
                </div>
            </div>
        </section>

        {{-- Tujuan berikutnya --}}
        @if ($nextTask)
            <section class="mt-4 rounded-[20px] bg-brand-50 p-5" aria-label="Tujuan berikutnya">
                <div class="flex items-center justify-between gap-3">
                    <p class="text-[10px] font-bold uppercase tracking-[0.14em] text-brand-700">Tujuan berikutnya</p>
                    @if ($nextMeta['distance'] ?? null)
                        <span class="rounded-full bg-white px-2.5 py-1 text-[11px] font-bold text-brand-700 shadow-sm">{{ $nextMeta['distance'] }}</span>
                    @endif
                </div>
                <p class="mt-2.5 text-lg font-extrabold text-slate-900">{{ $nextTask->pa_number }}</p>
                <p class="mt-0.5 text-sm leading-snug text-slate-600">{{ $nextTask->address ?: 'Alamat belum tersedia' }}</p>
                @if ($nextTask->region?->kabupaten_kota)
                    <p class="mt-1 text-xs text-slate-500">{{ $nextTask->region->kabupaten_kota }}</p>
                @endif

                <div class="mt-4 space-y-2">
                    @if ($nextTaskNavigationUrl)
                        <a href="{{ $nextTaskNavigationUrl }}" target="_blank" rel="noopener noreferrer" class="flex min-h-12 w-full items-center justify-center rounded-xl bg-brand-600 px-4 text-sm font-bold text-white shadow-sm hover:bg-brand-700">Navigasi &rarr;</a>
                    @endif
                    <div class="flex gap-2">
                        @if ($nextTaskWazeUrl)
                            <a href="{{ $nextTaskWazeUrl }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 flex-1 items-center justify-center rounded-xl border border-slate-200 bg-white px-3 text-sm font-bold text-slate-700 hover:bg-slate-50">Buka di Waze</a>
                        @endif
                        <button id="route-location-button" type="button" class="inline-flex min-h-11 flex-1 items-center justify-center rounded-xl border border-slate-200 bg-white px-3 text-sm font-bold text-slate-700 hover:bg-slate-50">Gunakan lokasi saya</button>
                    </div>
                </div>

                <p id="route-location-status" class="mt-3 text-xs leading-relaxed text-slate-500">
                    @if ($routeOrigin === 'lokasi')
                        Rute diurutkan dari lokasimu.
                    @elseif ($routeOrigin === 'kp')
                        Rute diurutkan dari kantor {{ $routeOriginName }}.
                    @else
                        Urutan mengikuti data wilayah.
                    @endif
                </p>
                @if ($workRouteUrl)
                    <a href="{{ $workRouteUrl }}" target="_blank" rel="noopener noreferrer" class="mt-1 inline-block text-xs font-bold text-brand-700">Lihat rute lengkap ({{ min($routeStopCount, 10) }} stop) &rarr;</a>
                @endif
            </section>
        @endif

        <script>
            document.getElementById('route-location-button')?.addEventListener('click', function () {
                const button = this;
                const status = document.getElementById('route-location-status');
                if (!navigator.geolocation) {
                    status.textContent = 'Perangkat ini tidak mendukung geolocation.';
                    return;
                }

                button.disabled = true;
                button.textContent = 'Mengambil lokasi...';
                status.textContent = 'Meminta izin lokasi perangkat.';
                navigator.geolocation.getCurrentPosition(function (position) {
                    const url = new URL(window.location.href);
                    url.searchParams.set('lat', position.coords.latitude);
                    url.searchParams.set('lng', position.coords.longitude);
                    url.searchParams.set('accuracy', position.coords.accuracy);
                    window.location.href = url.toString();
                }, function (error) {
                    button.disabled = false;
                    button.textContent = 'Coba lokasi lagi';
                    status.textContent = error.code === error.PERMISSION_DENIED
                        ? 'Izin lokasi ditolak. Rute tetap memakai koordinat kantor KP.'
                        : 'Lokasi tidak berhasil diperoleh. Periksa GPS dan coba lagi.';
                }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 });
            });
        </script>

        {{-- Judul daftar --}}
        <div class="mt-6 flex items-center justify-between">
            <div>
                <h2 class="text-lg font-extrabold text-slate-900">Daftar PA</h2>
                <p class="text-sm text-slate-500">{{ $tasks->count() }} tugas hari ini dan carry-over</p>
            </div>
            <a href="{{ route('petugas.tasks.history') }}" class="text-sm font-bold text-brand-700 hover:text-brand-600">Riwayat &rarr;</a>
        </div>

        {{-- Daftar tugas --}}
        <div class="mt-4 space-y-3">
            @forelse ($tasks as $task)
                @php $meta = $routeData[$task->id] ?? null; @endphp
                <a href="{{ $meta['detail_url'] ?? route('petugas.tasks.show', $task) }}" class="field-card app-card block p-4" data-reveal>
                    <div class="flex items-start gap-3.5">
                        <div class="flex h-12 w-12 flex-none items-center justify-center rounded-2xl bg-brand-50">
                            <span class="text-lg font-extrabold leading-none text-brand-700">{{ $meta['order'] ?? '–' }}</span>
                        </div>
                        <div class="min-w-0 flex-1">
                            <div class="flex items-start justify-between gap-2">
                                <p class="truncate text-[15px] font-extrabold text-slate-900">{{ $task->pa_number }}</p>
                                <x-badge-status :status="$task->current_status" />
                            </div>
                            <p class="mt-0.5 text-xs text-slate-500">ID Pelanggan <span class="font-semibold text-slate-600">{{ $task->customer_id ?? '-' }}</span></p>
                        </div>
                    </div>

                    <div class="mt-3.5 flex items-start gap-2 text-sm text-slate-600">
                        <x-dashboard-icon name="location" class="mt-0.5 h-4 w-4 flex-none text-slate-400" />
                        <span class="line-clamp-2 leading-snug">{{ $task->address ?: 'Alamat belum tersedia' }}</span>
                    </div>

                    <div class="mt-3.5 flex items-center justify-between border-t border-slate-100 pt-3">
                        <span class="text-xs font-semibold text-slate-500">{{ $task->region?->kabupaten_kota ?? '-' }}</span>
                        <span class="flex items-center gap-1 text-xs font-bold text-brand-700">{{ $meta['distance'] ?? 'Jarak belum dihitung' }} <span aria-hidden="true">&rsaquo;</span></span>
                    </div>
                </a>
            @empty
                <div class="app-card px-5 py-12 text-center">
                    <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-brand-50 text-brand-600"><x-dashboard-icon name="check" class="h-7 w-7" /></div>
                    <h3 class="mt-4 font-bold text-slate-800">Belum ada tugas hari ini</h3>
                    <p class="mt-1 text-sm text-slate-500">Tugas baru akan muncul setelah Admin melakukan assignment.</p>
                </div>
            @endforelse
        </div>
    </div>
@endsection
