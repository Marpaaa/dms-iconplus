@extends('layouts.petugas')

@php
    $active = 'dashboard';
    $title = 'Tugas Saya';
    $subtitle = 'Eksekusi deaktivasi hari ini';
    $completion = $target > 0 ? round(($progress / $target) * 100) : 0;
    $routeData = $routeData ?? [];
    $routeOrigin = $routeOrigin ?? null;
    $routeOriginName = $routeOriginName ?? null;
@endphp

@section('title', 'Tugas Saya')

@section('content')
    <div class="mx-auto w-full max-w-[440px] px-4 pb-2 pt-5 lg:mx-0 lg:max-w-none" data-reveal>
        {{-- Hero ringkas --}}
        <section class="page-panel p-5">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <span class="page-kicker">Operasional hari ini</span>
                    <h2 class="mt-3 text-2xl font-extrabold tracking-tight text-slate-900">Tugas Saya</h2>
                    <p class="mt-1 text-sm text-slate-500">{{ now()->translatedFormat('l, d F Y') }}</p>
                </div>
                <div class="text-right">
                    <p class="text-3xl font-extrabold text-brand-600">{{ $progress }}<span class="text-lg font-semibold text-slate-400">/{{ $target }}</span></p>
                    <p class="mt-0.5 text-[11px] font-bold uppercase tracking-wider text-slate-400">Selesai</p>
                </div>
            </div>

            <div class="mt-6">
                <div class="mb-2 flex justify-between text-xs font-semibold text-slate-500">
                    <span>Progress pekerjaan</span>
                    <span class="text-slate-700">{{ $completion }}%</span>
                </div>
                <div class="h-2 overflow-hidden rounded-full bg-slate-100">
                    <div class="h-full rounded-full bg-brand-500 transition-all duration-700" style="width: {{ $completion }}%"></div>
                </div>
            </div>
        </section>

        {{-- Statistik ringkas --}}
        <div class="mt-4 grid grid-cols-3 gap-3">
            <div class="page-panel p-3.5">
                <p class="text-[10px] font-bold uppercase tracking-[0.14em] text-slate-400">Total</p>
                <p class="mt-1.5 text-2xl font-extrabold text-slate-900">{{ $target }}</p>
            </div>
            <div class="page-panel p-3.5">
                <p class="text-[10px] font-bold uppercase tracking-[0.14em] text-slate-400">Selesai</p>
                <p class="mt-1.5 text-2xl font-extrabold text-emerald-600">{{ $progress }}</p>
            </div>
            <div class="page-panel p-3.5">
                <p class="text-[10px] font-bold uppercase tracking-[0.14em] text-slate-400">Kendala</p>
                <p class="mt-1.5 text-2xl font-extrabold text-amber-600">{{ $tasks->where('current_status', 'KENDALA')->count() }}</p>
            </div>
        </div>

        {{-- Judul daftar --}}
        <div class="mt-6 flex items-center justify-between">
            <div>
                <h2 class="text-lg font-extrabold text-slate-900">Daftar PA</h2>
                <p class="text-sm text-slate-500">{{ $tasks->count() }} tugas hari ini dan carry-over</p>
            </div>
            <a href="{{ route('petugas.tasks.history') }}" class="flex min-h-11 items-center rounded-xl border border-slate-200 bg-white px-3.5 text-sm font-bold text-slate-700 shadow-sm hover:bg-slate-50">Riwayat</a>
        </div>

        {{-- Rute kerja: kartu putih, satu aksi utama --}}
        <section class="mt-4 rounded-[20px] border border-slate-200 bg-white p-5 shadow-sm" aria-label="Rute kerja">
            <p class="text-[10px] font-bold uppercase tracking-[0.14em] text-brand-700">Rute kerja hari ini</p>
            <p class="mt-1.5 text-sm font-bold text-slate-900">
                {{ $routeStopCount }} PA yang masih perlu dikunjungi
                @if ($nextTask) <span class="font-medium text-slate-500">· berikutnya {{ $nextTask->pa_number }}</span> @endif
            </p>
            <p id="route-location-status" class="mt-1 text-xs leading-relaxed text-slate-500">
                @if ($routeOrigin === 'lokasi')
                    Lokasi aktif: {{ number_format($originLat, 5) }}, {{ number_format($originLng, 5) }}@if ($locationAccuracy !== null) · akurasi ±{{ round($locationAccuracy) }} m @endif
                @elseif ($routeOrigin === 'kp')
                    Rute diurutkan dari kantor {{ $routeOriginName }}. Ketuk "Gunakan lokasi saya" untuk rute dari lokasimu.
                @else
                    Lokasi belum digunakan; urutan mengikuti data wilayah.
                @endif
            </p>
            @if ($routeOrigin === 'lokasi')
                <p class="mt-2 text-xs font-semibold text-brand-700">Diurutkan sebagai rute dari lokasimu — ikuti nomor urut dari atas ke bawah.</p>
            @elseif ($routeOrigin === 'kp')
                <p class="mt-2 text-xs font-semibold text-brand-700">Diurutkan sebagai rute dari kantor {{ $routeOriginName }} — ikuti nomor urut dari atas ke bawah.</p>
            @endif

            <div class="mt-4 space-y-2">
                @if ($nextTask && $nextTaskNavigationUrl)
                    <a href="{{ $nextTaskNavigationUrl }}" target="_blank" rel="noopener noreferrer" class="flex min-h-12 w-full items-center justify-center rounded-xl bg-brand-600 px-4 text-sm font-bold text-white shadow-sm hover:bg-brand-700">Lanjut ke PA Terdekat &rarr;</a>
                @endif
                <div class="flex gap-2">
                    <button id="route-location-button" type="button" class="inline-flex min-h-11 flex-1 items-center justify-center rounded-xl border border-slate-200 bg-white px-3 text-sm font-bold text-slate-700 hover:bg-slate-50">Gunakan lokasi saya</button>
                    @if ($nextTaskWazeUrl)
                        <a href="{{ $nextTaskWazeUrl }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 flex-1 items-center justify-center rounded-xl border border-slate-200 bg-white px-3 text-sm font-bold text-slate-700 hover:bg-slate-50">Buka di Waze</a>
                    @endif
                </div>
                @if ($workRouteUrl)
                    <a href="{{ $workRouteUrl }}" target="_blank" rel="noopener noreferrer" class="flex min-h-11 w-full items-center justify-center rounded-xl bg-slate-100 px-4 text-sm font-bold text-slate-700 hover:bg-slate-200">Buka rute lengkap ({{ min($routeStopCount, 10) }} stop)</a>
                @endif
            </div>
        </section>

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
