@extends('layouts.petugas')

@php
    $active = 'tasks';
    $title = 'Tugas Saya';
    $subtitle = 'Tugas hari ini dan carry-over';
    $completion = $target > 0 ? round(($progress / $target) * 100) : 0;
    $routeData = $routeData ?? [];
    $routeOrigin = $routeOrigin ?? null;
    $routeOriginName = $routeOriginName ?? null;
    $profileOfficer = auth()->user()->officer;
    $workerName = $profileOfficer?->name ?? auth()->user()->name;
    $nameParts = preg_split('/\s+/', trim((string) $workerName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $initials = strtoupper(substr($nameParts[0] ?? 'P', 0, 1) . (count($nameParts) > 1 ? substr(end($nameParts), 0, 1) : ''));
    $hour = now()->hour;
    $greeting = $hour < 11 ? 'Selamat Pagi' : ($hour < 15 ? 'Selamat Siang' : ($hour < 18 ? 'Selamat Sore' : 'Selamat Malam'));
    $completeStatuses = ['DONE', 'PENDING_QC', 'PASSED', 'BAST_ISSUED', 'BAST_VOID', 'PAID'];
    $taskFilters = [
        'all' => ['Semua', $tasks->count()],
        'revision' => ['Revisi QC', $tasks->where('current_status', 'REJECTED')->count()],
        'assigned' => ['Ditugaskan', $tasks->where('current_status', 'ASSIGNED')->count()],
        'progress' => ['Diproses', $tasks->whereIn('current_status', ['ON_PROGRESS', 'CLOSE_ICRM'])->count()],
        'done' => ['Selesai', $tasks->whereIn('current_status', $completeStatuses)->count()],
        'kendala' => ['Kendala', $tasks->where('current_status', 'KENDALA')->count()],
    ];
@endphp

@section('title', 'Tugas Saya')

@section('content')
    <div class="space-y-5" data-reveal>
        <section class="flex items-center gap-3 px-1 py-1">
            <div class="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl bg-sky-100 text-lg font-extrabold text-sky-800 ring-4 ring-white">
                {{ $initials }}
            </div>
            <div class="min-w-0 flex-1">
                <p class="text-sm font-bold text-slate-500">{{ $greeting }},</p>
                <h1 class="truncate text-xl font-extrabold text-slate-950">{{ $workerName }}</h1>
                <div class="mt-1 flex flex-wrap gap-1.5">
                    @if ($profileOfficer?->kantorPerwakilan?->nama)
                        <x-mobile.pill-label>{{ $profileOfficer->kantorPerwakilan->nama }}</x-mobile.pill-label>
                    @endif
                    @if ($profileOfficer?->region?->kabupaten_kota)
                        <x-mobile.pill-label tone="slate">{{ $profileOfficer->region->kabupaten_kota }}</x-mobile.pill-label>
                    @endif
                    @if (! $profileOfficer?->kantorPerwakilan?->nama && ! $profileOfficer?->region?->kabupaten_kota)
                        <x-mobile.pill-label tone="slate">Petugas Lapangan</x-mobile.pill-label>
                    @endif
                </div>
            </div>
        </section>

        <x-mobile.card class="p-5">
            <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                    <x-mobile.pill-label tone="blue">Operasional Hari Ini</x-mobile.pill-label>
                    <p class="mt-3 text-sm font-semibold text-slate-500">{{ now()->translatedFormat('l, d F Y') }}</p>
                </div>
                <div class="shrink-0 text-right">
                    <p class="text-2xl font-extrabold leading-tight text-slate-950">{{ $progress }}<span class="text-base font-bold text-slate-400"> / {{ $target }}</span></p>
                    <p class="text-[10px] font-extrabold uppercase tracking-[0.13em] text-slate-500">Selesai / Total</p>
                </div>
            </div>
            <x-mobile.progress-bar class="mt-5" :percent="$completion" label="Progress aktivasi" />
            <div class="mt-5 grid grid-cols-3 gap-2.5">
                <x-mobile.stat-box label="Total" :value="$target" />
                <x-mobile.stat-box label="Selesai" :value="$progress" tone="green" />
                <x-mobile.stat-box label="Kendala" :value="$taskFilters['kendala'][1]" tone="orange" />
            </div>
        </x-mobile.card>

        <x-mobile.card class="space-y-4 overflow-hidden p-5">
            <div class="flex items-center justify-between gap-3">
                <div>
                    <x-mobile.pill-label tone="slate">Rute Kerja Terpadu</x-mobile.pill-label>
                    <p class="mt-2 text-sm font-extrabold text-slate-900">{{ $routeStopCount }} Stop Belum Selesai</p>
                </div>
                @if ($nextTask)
                    <x-mobile.status-badge status="ASSIGNED" label="Tujuan berikutnya" />
                @endif
            </div>

            @if ($nextTask)
                @php
                    $nextRouteMeta = $routeData[$nextTask->id] ?? [];
                    $nextAddress = $nextTask->address ?: $nextTask->region?->kabupaten_kota;
                @endphp
                <div class="rounded-2xl bg-slate-50 p-4">
                    <p class="text-[10px] font-extrabold uppercase tracking-[0.13em] text-slate-500">Tujuan berikutnya</p>
                    <p class="mt-1 break-words font-mono text-base font-extrabold text-slate-950">{{ $nextTask->pa_number }}</p>
                    <p class="mt-1 break-words text-sm leading-5 text-slate-600">{{ $nextAddress ?: 'Alamat belum tersedia' }}</p>
                    <p class="mt-2 text-xs font-bold text-sky-800">
                        {{ $nextRouteMeta['distance'] ?? 'Jarak belum dihitung' }}
                    </p>
                </div>
            @else
                <p class="rounded-2xl bg-slate-50 p-4 text-sm text-slate-600">Belum ada tujuan aktif. Daftar PA hari ini akan muncul di bawah.</p>
            @endif

            <div class="grid gap-2">
                @if ($nextTask && $nextTaskNavigationUrl)
                    <x-mobile.btn-dark :href="$nextTaskNavigationUrl" target="_blank" rel="noopener noreferrer" class="w-full">
                        Lanjut ke PA Terdekat (Maps)
                    </x-mobile.btn-dark>
                @endif
                <div class="grid gap-2 {{ $nextTaskWazeUrl ? 'grid-cols-2' : 'grid-cols-1' }}">
                    <button id="route-location-button" type="button" class="inline-flex min-h-11 items-center justify-center rounded-2xl border border-slate-200 bg-white px-3 text-xs font-extrabold text-slate-700 hover:bg-slate-50" aria-label="Gunakan lokasi saya">
                        <x-dashboard-icon name="location" class="mr-1.5 h-4 w-4" />Lokasi Saya
                    </button>
                    @if ($nextTaskWazeUrl)
                        <x-mobile.btn-outline :href="$nextTaskWazeUrl" target="_blank" rel="noopener noreferrer" class="px-2 text-xs">
                            Buka di Waze
                        </x-mobile.btn-outline>
                    @endif
                </div>
                @if ($workRouteUrl)
                    <a href="{{ $workRouteUrl }}" target="_blank" rel="noopener noreferrer" class="block pt-1 text-center text-xs font-bold text-sky-800">Semua Rute ({{ min($routeStopCount, 10) }}) &rarr;</a>
                @endif
            </div>
            <p id="route-location-status" class="text-xs leading-5 text-slate-500">
                @if ($routeOrigin === 'lokasi')
                    Rute diurutkan dari lokasimu.
                @elseif ($routeOrigin === 'kp')
                    Rute diurutkan dari kantor {{ $routeOriginName }}.
                @else
                    Lokasi belum digunakan; urutan mengikuti data wilayah.
                @endif
            </p>
        </x-mobile.card>

        <section class="space-y-3">
            <div class="flex items-end justify-between gap-3">
                <x-mobile.page-header eyebrow="Tugas lapangan" title="Daftar PA" subtitle="Tugas hari ini dan carry-over" />
                <a href="{{ route('petugas.tasks.history') }}" class="mb-1 inline-flex min-h-11 shrink-0 items-center rounded-2xl border border-slate-200 bg-white px-3 text-xs font-extrabold text-slate-700 shadow-sm">Riwayat</a>
            </div>

            <div class="-mx-1 flex gap-2 overflow-x-auto px-1 pb-1" role="group" aria-label="Filter tugas">
                @foreach ($taskFilters as $filterKey => [$filterLabel, $filterCount])
                    <button type="button" data-task-filter="{{ $filterKey }}" aria-pressed="{{ $filterKey === 'all' ? 'true' : 'false' }}"
                        class="inline-flex min-h-10 shrink-0 items-center gap-1.5 rounded-full px-3.5 text-xs font-extrabold {{ $filterKey === 'all' ? 'bg-slate-900 text-white' : 'bg-white text-slate-600' }}">
                        {{ $filterLabel }} <span class="opacity-70">{{ $filterCount }}</span>
                    </button>
                @endforeach
            </div>

            <div class="space-y-3">
                @forelse ($tasks as $task)
                    @php
                        $meta = $routeData[$task->id] ?? null;
                        $isPriority = $nextTask && (int) $task->id === (int) $nextTask->id;
                        $statusFilter = match ($task->current_status) {
                            'ASSIGNED' => 'assigned',
                            'REJECTED' => 'revision',
                            'ON_PROGRESS', 'CLOSE_ICRM' => 'progress',
                            'KENDALA' => 'kendala',
                            default => in_array($task->current_status, $completeStatuses, true) ? 'done' : 'all',
                        };
                    @endphp
                    <article class="rounded-3xl border border-slate-100 bg-white p-4 shadow-[0_12px_34px_-24px_rgba(15,23,42,0.3)]" data-task-card data-task-status="{{ $statusFilter }}">
                        <div class="flex items-start gap-3">
                            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl {{ $isPriority ? 'bg-sky-600 text-white' : 'bg-sky-50 text-sky-800' }} text-sm font-extrabold">
                                {{ $meta['order'] ?? $loop->iteration }}
                            </span>
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h3 class="min-w-0 flex-1 break-all font-mono text-sm font-extrabold text-slate-950">{{ $task->pa_number }}</h3>
                                    <x-mobile.status-badge :status="$task->current_status" />
                                </div>
                                @if ($isPriority)
                                    <x-mobile.pill-label class="mt-2">Prioritas #1</x-mobile.pill-label>
                                @endif
                                <p class="mt-2 text-xs text-slate-500">ID Pelanggan <span class="break-all font-mono font-bold text-slate-700">{{ $task->customer_id ?? '-' }}</span></p>
                            </div>
                        </div>

                        <div class="mt-4 rounded-2xl bg-slate-50 p-3.5">
                            <p class="text-[10px] font-extrabold uppercase tracking-[0.12em] text-slate-400">Alamat</p>
                            <p class="mt-1 break-words text-sm leading-5 text-slate-700">{{ $task->address ?: 'Alamat belum tersedia' }}</p>
                        </div>
                        @if ($task->current_status === 'REJECTED')
                            @php
                                $failedQcChecks = collect($task->qc_checklist ?? [])
                                    ->filter(fn ($passed) => ! $passed)
                                    ->keys()
                                    ->map(fn ($key) => \App\Models\PaOrder::blueprintQcChecklist()[$key] ?? $key)
                                    ->values();
                            @endphp
                            <div class="mt-3 rounded-2xl border border-rose-200 bg-rose-50 p-3.5 text-rose-900">
                                <p class="text-[10px] font-extrabold uppercase tracking-[0.12em] text-rose-500">Revisi QC</p>
                                <p class="mt-1 text-sm font-extrabold">{{ $task->qcRejectReason?->label ?? 'QC ditolak' }}</p>
                                @if ($task->qc_note)
                                    <p class="mt-1 break-words text-xs leading-5">{{ $task->qc_note }}</p>
                                @endif
                                @if ($failedQcChecks->isNotEmpty())
                                    <p class="mt-2 text-xs leading-5"><span class="font-extrabold">Perbaiki:</span> {{ $failedQcChecks->implode(', ') }}</p>
                                @endif
                            </div>
                        @endif
                        <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-xs">
                            <span class="font-semibold text-slate-500">{{ $task->wilayah_display ?? '-' }}</span>
                            <span class="font-bold text-sky-800">{{ $meta['distance'] ?? 'Jarak belum dihitung' }}</span>
                        </div>

                        <div class="mt-4 grid grid-cols-2 gap-2 border-t border-slate-100 pt-3">
                            <x-mobile.btn-outline :href="route('petugas.tasks.show', $task)" class="px-2 text-xs">
                                Detail Informasi
                            </x-mobile.btn-outline>
                            @can('start', $task)
                                <form method="POST" action="{{ route('petugas.tasks.start', $task) }}">
                                    @csrf
                                    <x-mobile.btn-primary type="submit" class="w-full px-2 text-xs">
                                        Mulai Pengerjaan <span aria-hidden="true">›</span>
                                    </x-mobile.btn-primary>
                                </form>
                            @elseif ($task->current_status === 'ON_PROGRESS' || $task->current_status === 'CLOSE_ICRM')
                                <x-mobile.btn-primary :href="route('petugas.tasks.show', $task) . '#close-icrm'" class="px-2 text-xs">
                                    Perbarui Status <span aria-hidden="true">›</span>
                                </x-mobile.btn-primary>
                            @elseif ($task->current_status === 'REJECTED')
                                <x-mobile.btn-primary :href="route('petugas.tasks.show', $task)" class="px-2 text-xs">
                                    Kerjakan Revisi <span aria-hidden="true">›</span>
                                </x-mobile.btn-primary>
                            @else
                                <span class="inline-flex min-h-11 items-center justify-center rounded-2xl bg-slate-50 px-2 text-center text-xs font-bold text-slate-500">
                                    {{ $task->current_status === 'KENDALA' ? 'Lihat Kendala' : 'Status diperbarui' }}
                                </span>
                            @endcan
                        </div>
                    </article>
                @empty
                    <x-mobile.empty-state title="Belum ada PA yang ditugaskan hari ini." description="Tugas baru akan muncul setelah Admin melakukan assignment." />
                @endforelse
            </div>
        </section>
    </div>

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
@endsection
