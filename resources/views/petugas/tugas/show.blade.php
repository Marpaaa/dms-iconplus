@extends('layouts.petugas')

@php
    $active = 'tasks';
    $title = 'Detail PA';
    $subtitle = $paOrder->pa_number;
@endphp

@section('title', 'Detail PA')

@section('content')
    <div class="space-y-4" data-reveal>
        <x-mobile.card class="bg-gradient-to-br from-slate-950 to-slate-800 p-5 text-white">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <x-mobile.pill-label tone="white">PA Aktif</x-mobile.pill-label>
                    <h1 class="mt-3 break-all font-mono text-2xl font-extrabold tracking-tight">{{ $paOrder->pa_number }}</h1>
                    <p class="mt-1 break-words text-sm text-slate-300">{{ $paOrder->customer_name ?? '-' }}</p>
                </div>
                <x-mobile.status-badge :status="$paOrder->current_status" />
            </div>
        </x-mobile.card>

        <x-mobile.card class="p-5">
            <x-mobile.page-header eyebrow="Ringkasan pelanggan" title="Informasi PA" />
            <dl class="mt-4 divide-y divide-slate-100">
                <div class="flex items-start justify-between gap-4 py-3">
                    <dt class="shrink-0 text-sm text-slate-500">Wilayah</dt>
                    <dd class="min-w-0 break-words text-right text-sm font-bold text-slate-800">{{ $paOrder->wilayah_display ?: '-' }}</dd>
                </div>
                <div class="flex items-start justify-between gap-4 py-3">
                    <dt class="shrink-0 text-sm text-slate-500">Alamat</dt>
                    <dd class="min-w-0 max-w-[68%] break-words text-right text-sm font-bold leading-5 text-slate-800">{{ $paOrder->address ?: '-' }}</dd>
                </div>
                <div class="flex items-start justify-between gap-4 py-3">
                    <dt class="shrink-0 text-sm text-slate-500">NOC</dt>
                    <dd class="min-w-0 break-words text-right font-mono text-sm font-bold text-slate-800">{{ $paOrder->noc_number ?: '-' }}</dd>
                </div>
                <div class="flex items-start justify-between gap-4 py-3">
                    <dt class="shrink-0 text-sm text-slate-500">Tanggal PA</dt>
                    <dd class="text-right text-sm font-bold text-slate-800">{{ $paOrder->pa_date?->translatedFormat('d F Y') ?? '-' }}</dd>
                </div>
            </dl>
        </x-mobile.card>

        <x-mobile.card class="p-5">
            <x-mobile.page-header eyebrow="Navigasi lapangan" title="Lokasi" />
            <div class="mt-4 rounded-2xl bg-slate-50 p-4">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-xs font-extrabold uppercase tracking-wide text-slate-500">Lokasi petugas</p>
                        <p id="detail-location-status" class="mt-1 break-words text-sm font-semibold text-slate-800">
                            @if ($originLat !== null && $originLng !== null)
                                {{ number_format($originLat, 5) }}, {{ number_format($originLng, 5) }}@if ($locationAccuracy !== null) · akurasi ±{{ round($locationAccuracy) }} m @endif
                            @else
                                Lokasi belum digunakan.
                            @endif
                        </p>
                    </div>
                    <button id="detail-location-button" type="button" aria-label="Gunakan lokasi saya" class="inline-flex min-h-11 shrink-0 items-center justify-center rounded-xl border border-sky-200 bg-white px-3 text-xs font-extrabold text-sky-800">
                        Gunakan lokasi saya
                    </button>
                </div>
                <div class="mt-4 border-t border-slate-200 pt-3">
                    <p class="text-xs font-extrabold uppercase tracking-wide text-slate-500">Lokasi PA</p>
                    <p class="mt-1 break-words font-mono text-sm font-semibold text-slate-700">
                        @if ($currentTaskCoordinates)
                            {{ number_format($currentTaskCoordinates['lat'], 5) }}, {{ number_format($currentTaskCoordinates['lng'], 5) }}
                        @else
                            -
                        @endif
                    </p>
                </div>
            </div>
        </x-mobile.card>

        <x-mobile.card class="p-5">
            <x-mobile.page-header eyebrow="Aksi" title="Aksi Operasional" />
            <div class="mt-4 grid grid-cols-2 gap-2">
                @if ($currentTaskNavigationUrl)
                    <x-mobile.btn-dark :href="$currentTaskNavigationUrl" target="_blank" rel="noopener noreferrer" class="w-full px-2 text-xs">
                        Navigasi ke PA ini
                    </x-mobile.btn-dark>
                @endif
                @can('start', $paOrder)
                    <form method="POST" action="{{ route('petugas.tasks.start', $paOrder) }}">
                        @csrf
                        <x-mobile.btn-primary type="submit" class="w-full px-2 text-xs">
                            {{ $paOrder->current_status === \App\Models\PaOrder::QC_STATUS_REJECTED ? 'Mulai Ulang' : 'Mulai' }}
                        </x-mobile.btn-primary>
                    </form>
                @endcan
                @can('complete', $paOrder)
                    <x-mobile.btn-primary href="#close-icrm" class="col-span-2 w-full bg-emerald-600 hover:bg-emerald-700">
                        Lanjutkan Checklist
                    </x-mobile.btn-primary>
                @endcan
                @if ($currentTaskWazeUrl)
                    <x-mobile.btn-outline :href="$currentTaskWazeUrl" target="_blank" rel="noopener noreferrer" class="col-span-2 w-full">
                        Buka di Waze
                    </x-mobile.btn-outline>
                @endif
            </div>

            @if ($nextTask)
                <div class="mt-4 border-t border-slate-100 pt-4">
                    <p class="mb-2 text-xs font-extrabold uppercase tracking-wide text-slate-500">Tugas berikutnya</p>
                    <div class="grid gap-2">
                        @if ($nextTaskNavigationUrl)
                            <x-mobile.btn-outline :href="$nextTaskNavigationUrl" target="_blank" rel="noopener noreferrer" class="w-full">
                                Lanjut ke PA Terdekat
                            </x-mobile.btn-outline>
                        @endif
                        @if ($nextTaskWazeUrl)
                            <x-mobile.btn-outline :href="$nextTaskWazeUrl" target="_blank" rel="noopener noreferrer" class="w-full">
                                Waze Berikutnya
                            </x-mobile.btn-outline>
                        @endif
                        @if ($nextTaskDetailUrl)
                            <x-mobile.btn-outline :href="$nextTaskDetailUrl" class="w-full">
                                Buka PA Berikutnya · {{ $nextTask->pa_number }}
                            </x-mobile.btn-outline>
                        @endif
                    </div>
                </div>
            @endif
        </x-mobile.card>

        @can('reportKendala', $paOrder)
            <x-mobile.bottom-sheet title="Laporkan Kendala">
                <form method="POST" action="{{ route('petugas.tasks.kendala', $paOrder) }}" enctype="multipart/form-data" class="space-y-3">
                    @csrf
                    @if ($originLat !== null && $originLng !== null)
                        <input type="hidden" name="lat" value="{{ $originLat }}">
                        <input type="hidden" name="lng" value="{{ $originLng }}">
                    @endif
                    @if ($locationAccuracy !== null)
                        <input type="hidden" name="accuracy" value="{{ $locationAccuracy }}">
                    @endif
                    <label class="block text-xs font-extrabold text-slate-700" for="kendala_reason_id">Alasan Kendala
                        <select id="kendala_reason_id" name="kendala_reason_id" required class="mt-1">
                            <option value="">Pilih alasan kendala</option>
                            @foreach ($kendalaReasons as $reason)
                                <option value="{{ $reason->id }}" @selected((string) old('kendala_reason_id') === (string) $reason->id)>{{ $reason->label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block text-xs font-extrabold text-slate-700" for="kendala-notes">Keterangan
                        <textarea id="kendala-notes" name="notes" required rows="3" placeholder="Jelaskan kendala yang ditemui" class="mt-1">{{ old('notes') }}</textarea>
                    </label>
                    <x-mobile.file-upload id="foto-kendala" name="foto_kendala" label="Foto Kendala" accept="image/*" hint="Lampirkan foto jika diperlukan" />
                    <x-mobile.btn-danger-soft type="submit" class="w-full">Simpan Kendala</x-mobile.btn-danger-soft>
                </form>
            </x-mobile.bottom-sheet>
        @endcan

        @can('complete', $paOrder)
            @php
                $savedStep = (int) str_replace('STEP_', '', (string) $paOrder->close_icrm_step);
                $currentStep = min($savedStep + 1, 6);
                $stepLabels = [
                    1 => 'K3 Safety First',
                    2 => 'Dismantle — ONT',
                    3 => 'Dismantle — Kabel',
                    4 => 'Konfirmasi ID PLN',
                    5 => 'K3 Safety Final',
                    6 => 'BA Pengambilan Perangkat',
                ];
                $stepProgress = (int) round(($savedStep / 6) * 100);
            @endphp
            <x-mobile.card id="close-icrm" class="scroll-mt-24 p-5">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <x-mobile.pill-label tone="blue">Close ICRM</x-mobile.pill-label>
                        <h2 class="mt-2 text-lg font-extrabold text-slate-950">Langkah {{ $currentStep }} dari 6</h2>
                    </div>
                    <x-mobile.status-badge :status="$savedStep >= 6 ? 'DONE' : ($savedStep > 0 ? 'ON_PROGRESS' : 'ASSIGNED')" :label="$savedStep >= 6 ? 'Selesai' : ($savedStep > 0 ? 'Berjalan' : 'Belum dimulai')" />
                </div>
                <x-mobile.progress-bar class="mt-4" :percent="$stepProgress" label="Progres checklist" />

                <ol class="mt-4 grid grid-cols-2 gap-2" aria-label="Tahapan checklist Close ICRM">
                    @foreach ($stepLabels as $stepNo => $stepLabel)
                        @php
                            $stepClass = $stepNo <= $savedStep
                                ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                : ($stepNo === $currentStep ? 'border-sky-300 bg-sky-50 text-sky-900' : 'border-slate-100 bg-slate-50 text-slate-500');
                        @endphp
                        <li class="flex min-h-[68px] min-w-0 items-center gap-2 rounded-2xl border p-2.5 {{ $stepClass }}">
                            <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-extrabold {{ $stepNo <= $savedStep ? 'bg-emerald-600 text-white' : ($stepNo === $currentStep ? 'bg-sky-600 text-white' : 'bg-slate-200 text-slate-600') }}">
                                {{ $stepNo <= $savedStep ? '✓' : $stepNo }}
                            </span>
                            <span class="min-w-0 break-words text-xs font-bold leading-4">{{ $stepLabel }}</span>
                        </li>
                    @endforeach
                </ol>

                @if ($currentStep <= 6)
                    <form method="POST" action="{{ route('petugas.tasks.close-icrm', $paOrder) }}" enctype="multipart/form-data" class="mt-5 space-y-4" data-loading-form>
                        @csrf
                        <input type="hidden" name="step_number" value="{{ $currentStep }}">
                        @if ($originLat !== null && $originLng !== null)
                            <input type="hidden" name="lat" value="{{ $originLat }}">
                            <input type="hidden" name="lng" value="{{ $originLng }}">
                        @endif
                        @if ($locationAccuracy !== null)
                            <input type="hidden" name="accuracy" value="{{ $locationAccuracy }}">
                        @endif

                        @if ($currentStep === 1)
                            <div>
                                <h3 class="text-sm font-extrabold text-slate-900">Foto APD lengkap sebelum bekerja</h3>
                                <p class="mb-3 mt-1 text-xs leading-5 text-slate-500">Pastikan helm, rompi, dan sepatu terlihat jelas.</p>
                                <x-mobile.file-upload id="foto-k3-awal" name="foto_k3_awal" label="Unggah foto K3 awal" required />
                            </div>
                        @elseif ($currentStep === 2)
                            <div class="space-y-3">
                                <x-mobile.file-upload id="foto-ont-depan" name="foto_ont_depan" label="Foto ONT tampak depan" required />
                                <x-mobile.file-upload id="foto-ont-belakang-sn" name="foto_ont_belakang_sn" label="Foto belakang ONT dengan SN terlihat" required />
                            </div>
                            <label class="block text-sm font-bold text-slate-800" for="serial-number-ont">Serial Number ONT
                                <input type="text" id="serial-number-ont" name="serial_number_ont" value="{{ old('serial_number_ont', $paOrder->serial_number_ont) }}" maxlength="120" required class="mt-1">
                            </label>
                            <x-mobile.toast type="warning">Keterbacaan SN diperiksa QC dari foto belakang ONT. Nilai ketikan tidak menggantikan bukti foto.</x-mobile.toast>
                        @elseif ($currentStep === 3)
                            <label class="block text-sm font-bold text-slate-800" for="kabel-panjang-meter">Panjang kabel (meter)
                                <input id="kabel-panjang-meter" type="number" name="kabel_panjang_meter" min="0" step="0.01" value="{{ old('kabel_panjang_meter', $paOrder->kabel_panjang_meter ?? 0) }}" required class="mt-1">
                            </label>
                            <x-mobile.file-upload id="foto-fat-terdekat" name="foto_fat_terdekat" label="Foto FAT terdekat" required />
                            <label class="block text-sm font-bold text-slate-800" for="fat-point-select">FAT
                                <select id="fat-point-select" name="fat_point_id" required class="mt-1">
                                    <option value="">Pilih FAT</option>
                                    @foreach ($fatPoints as $fatPoint)
                                        <option value="{{ $fatPoint->id }}" @selected((string) old('fat_point_id', $paOrder->fat_point_id) === (string) $fatPoint->id)>{{ $fatPoint->kode_fat }} — {{ $fatPoint->nama_fat }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="block text-sm font-bold text-slate-800" for="splitter-select">Splitter
                                <select id="splitter-select" name="splitter_id" required class="mt-1">
                                    <option value="">Pilih splitter</option>
                                    @foreach ($fatPoints as $fatPoint)
                                        @foreach ($fatPoint->splitters as $splitter)
                                            <option value="{{ $splitter->id }}" data-fat="{{ $fatPoint->id }}" @selected((string) old('splitter_id', $paOrder->splitter_id) === (string) $splitter->id)>{{ $splitter->kode_splitter }}</option>
                                        @endforeach
                                    @endforeach
                                </select>
                            </label>
                            <label class="block text-sm font-bold text-slate-800" for="port-select">Port
                                <select id="port-select" name="port_number" required class="mt-1">
                                    <option value="">Pilih port tersedia</option>
                                    @foreach ($fatPoints as $fatPoint)
                                        @foreach ($fatPoint->splitters as $splitter)
                                            @php $usedPorts = $splitter->paOrders->pluck('port_number')->map(fn ($port) => (int) $port)->all(); @endphp
                                            @for ($port = 1; $port <= $splitter->capacity_port; $port++)
                                                <option value="{{ $port }}" data-splitter="{{ $splitter->id }}" @disabled(in_array($port, $usedPorts, true)) @selected((string) old('port_number', $paOrder->port_number) === (string) $port && (string) old('splitter_id', $paOrder->splitter_id) === (string) $splitter->id)>{{ $splitter->kode_splitter }} / Port {{ $port }}{{ in_array($port, $usedPorts, true) ? ' (terpakai)' : '' }}</option>
                                            @endfor
                                        @endforeach
                                    @endforeach
                                </select>
                            </label>
                        @elseif ($currentStep === 4)
                            <div class="rounded-2xl bg-slate-50 p-4">
                                <p class="text-xs font-extrabold uppercase tracking-wide text-slate-500">ID PLN dari Plan Harian</p>
                                <p class="mt-1 break-all font-mono text-lg font-extrabold text-slate-950">{{ $paOrder->id_pln ?: 'Belum tersedia' }}</p>
                            </div>
                            <label class="flex items-start gap-3 rounded-2xl bg-sky-50 p-4 text-sm font-semibold text-slate-800">
                                <input type="checkbox" name="id_pln_confirmed" value="1" required class="mt-1 h-5 w-5 shrink-0">
                                Saya memastikan ID PLN di atas sesuai dengan pelanggan.
                            </label>
                            <label class="block text-sm font-bold text-slate-800" for="kwh-status-select">Status KWH Meter
                                <select id="kwh-status-select" name="kwh_status" required class="mt-1">
                                    <option value="">Pilih status</option>
                                    <option value="ADA" @selected(old('kwh_status', $paOrder->kwh_status) === 'ADA')>Ada</option>
                                    <option value="TIDAK_DITEMUKAN" @selected(old('kwh_status', $paOrder->kwh_status) === 'TIDAK_DITEMUKAN')>KWH tidak ditemukan</option>
                                </select>
                            </label>
                            <label class="block text-sm font-bold text-slate-800" for="kwh-note">Catatan KWH
                                <textarea id="kwh-note" name="kwh_note" required maxlength="255" rows="2" class="mt-1">{{ old('kwh_note', $paOrder->kwh_note) }}</textarea>
                            </label>
                            <div id="kwh-photo-field" class="{{ old('kwh_status', $paOrder->kwh_status) === 'ADA' ? '' : 'hidden' }}">
                                <x-mobile.file-upload id="foto-kwh-meter" name="foto_kwh_meter" label="Foto KWH Meter" />
                            </div>
                            <p class="text-xs leading-5 text-slate-500">Foto KWH wajib jika statusnya Ada. Jika tidak ditemukan, isi catatan kondisi/lokasi pemeriksaan.</p>
                            <script>
                                const kwhStatus = document.getElementById('kwh-status-select');
                                const kwhPhotoField = document.getElementById('kwh-photo-field');
                                const kwhPhoto = kwhPhotoField.querySelector('input[type="file"]');
                                const updateKwhPhoto = () => {
                                    const isPresent = kwhStatus.value === 'ADA';
                                    kwhPhotoField.classList.toggle('hidden', !isPresent);
                                    kwhPhoto.required = isPresent;
                                };
                                kwhStatus.addEventListener('change', updateKwhPhoto);
                                updateKwhPhoto();
                            </script>
                        @elseif ($currentStep === 5)
                            <div>
                                <h3 class="text-sm font-extrabold text-slate-900">Foto APD lengkap setelah pekerjaan</h3>
                                <x-mobile.file-upload id="foto-k3-akhir" name="foto_k3_akhir" label="Unggah foto K3 akhir" required />
                            </div>
                        @else
                            <x-mobile.file-upload id="ba-pengambilan-perangkat" name="ba_pengambilan_perangkat" label="BA Pengambilan ditandatangani pelanggan" accept=".pdf,image/*" required hint="Pilih dokumen PDF atau foto" />
                            <label class="block text-sm font-bold text-slate-800" for="receiver-name">Nama penerima perangkat
                                <input type="text" id="receiver-name" name="receiver_name" value="{{ old('receiver_name') }}" required maxlength="150" class="mt-1">
                            </label>
                            <p class="text-xs leading-5 text-slate-500">Waktu pengambilan dicatat otomatis saat dokumen dikirim. BA ini terpisah dari BAST batch Admin.</p>
                        @endif

                        <x-mobile.toast type="info">Bukti langkah wajib diperiksa sebelum melanjutkan.</x-mobile.toast>
                        <x-mobile.btn-primary type="submit" class="w-full" data-loading-button data-loading-text="{{ $currentStep === 6 ? 'Mengirim...' : 'Menyimpan...' }}">
                            {{ $currentStep === 6 ? 'Kirim BA & Selesaikan PA' : 'Simpan & Lanjutkan' }}
                        </x-mobile.btn-primary>
                    </form>
                @else
                    <x-mobile.toast type="success">Checklist lengkap dan BA Pengambilan tersimpan. PA menunggu pemeriksaan QC.</x-mobile.toast>
                @endif
            </x-mobile.card>
        @endcan
    </div>

    <script>
        document.getElementById('detail-location-button')?.addEventListener('click', function () {
            const button = this;
            const status = document.getElementById('detail-location-status');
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
                    ? 'Izin lokasi ditolak. Navigasi tetap dapat memakai alamat PA.'
                    : 'Lokasi tidak berhasil diperoleh. Periksa GPS dan coba lagi.';
            }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 });
        });
    </script>
@endsection
