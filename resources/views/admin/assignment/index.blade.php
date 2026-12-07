@extends('layouts.admin')

@php
	$active = 'assignment';
	$title = 'Auto-Assignment';
	$subtitle = 'Upload batch PA, pilih KP dan petugas, lalu generate tugas';
@endphp

@section('title', 'Auto-Assignment')

@section('content')
	<div class="mb-6 flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
		<div>
			<span class="page-kicker">Auto Assignment</span>
			<h2 class="mt-3 text-2xl font-extrabold tracking-tight text-slate-900">Generate Tugas dari Batch PA</h2>
			<p class="mt-1 text-sm text-slate-500">Pilih KP untuk melihat daftar PA yang belum ditugaskan, centang yang mau dibagikan, lalu pilih petugas. Bisa juga upload file Excel batch.</p>
		</div>
		<a href="{{ route('admin.assignments.template') }}" class="inline-flex items-center rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">Unduh Template Excel</a>
	</div>

	@if(session('status'))
		<div class="mb-4 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>
	@endif

	@if(session('error'))
		<div class="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ session('error') }}</div>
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

	{{-- Pilih KP dulu untuk melihat daftar PA unassigned (tanpa upload file) --}}
	<form method="GET" action="{{ route('admin.assignments.index') }}" class="page-panel mb-5 flex flex-wrap items-end gap-3 p-4">
		<div class="min-w-[240px] flex-1">
			<label class="mb-1 block text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">Kantor Perwakilan</label>
			<select name="kantor_perwakilan_id" required class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
				<option value="">Pilih Kantor Perwakilan</option>
				@foreach ($kantorPerwakilan as $kp)
					<option value="{{ $kp->id }}" @selected($selectedKantorPerwakilan?->id === $kp->id)>{{ $kp->kode }} · {{ $kp->nama }}</option>
				@endforeach
			</select>
		</div>
		<button class="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">Tampilkan Daftar PA</button>
	</form>
	@if($kantorPerwakilan->isEmpty())
		<div class="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">Master KP belum dikonfigurasi. <a class="font-semibold underline" href="{{ route('admin.kantor-perwakilan.index') }}">Atur data KP</a> dulu.</div>
	@elseif($selectedKantorPerwakilan)
		{{-- Langkah 1: upload batch untuk KP yang sudah dipilih di atas --}}
		<form method="POST" action="{{ route('admin.assignments.batch-preview') }}" enctype="multipart/form-data" class="page-panel mb-5 grid grid-cols-1 gap-3 p-4 md:grid-cols-2">
			@csrf
			<input type="hidden" name="kantor_perwakilan_id" value="{{ $selectedKantorPerwakilan->id }}">
			<div>
				<label class="mb-1 block text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">File Excel Batch PA — {{ $selectedKantorPerwakilan->kode }} · {{ $selectedKantorPerwakilan->nama }}</label>
				<input type="file" name="pa_file" accept=".xlsx,.xls,.csv" required class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
				<p class="mt-1 text-xs text-slate-400">Kolom pertama: NO PA. PA dari file otomatis masuk Master Data PA. <a href="{{ route('admin.assignments.template') }}" class="font-semibold text-sky-600 hover:text-sky-800">Unduh template</a></p>
			</div>
			<div class="flex items-end">
				<button class="w-full rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">Preview Batch</button>
			</div>
		</form>
	@else
		<div class="mb-5 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-500">Pilih Kantor Perwakilan di atas dulu untuk upload file batch.</div>
	@endif

	@if ($selectedKantorPerwakilan)
		<div class="mb-4 text-sm font-semibold text-slate-700">KP: {{ $selectedKantorPerwakilan->kode }} · {{ $selectedKantorPerwakilan->nama }}</div>

		<div class="mb-5 grid grid-cols-2 gap-3 sm:grid-cols-4">
			<div class="page-panel p-4"><p class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">Petugas aktif</p><p class="mt-2 text-2xl font-extrabold text-slate-900">{{ $officers->count() }}</p></div>
			<div class="page-panel p-4"><p class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">PA di batch</p><p class="mt-2 text-2xl font-extrabold text-slate-900">{{ $batchTotal }}</p></div>
			<div class="page-panel p-4"><p class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">PA baru di Master PA</p><p class="mt-2 text-2xl font-extrabold text-slate-900">{{ $batch['created_count'] ?? 0 }}</p></div>
			<div class="page-panel p-4"><p class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">PA dilewati</p><p class="mt-2 text-2xl font-extrabold text-slate-900">{{ count($batch['skipped'] ?? []) }}</p></div>
		</div>

		<div class="grid grid-cols-1 gap-5 xl:grid-cols-2">
			<section class="page-panel p-5">
				<div class="mb-4 flex items-center justify-between">
					<div>
						<h3 class="text-lg font-bold text-slate-900">Petugas</h3>
						<p class="text-xs text-slate-400">Centang dulu petugas yang menerima tugas. Tidak ada yang tercentang otomatis.</p>
					</div>
				</div>
				<div class="space-y-3">
					@forelse ($officers as $officer)
						<div class="rounded-2xl border border-slate-200 bg-slate-50 px-3 py-3">
							<div class="flex items-center justify-between gap-3">
								<label class="flex items-center gap-2">
									<input type="checkbox" name="officer_ids[]" value="{{ $officer->id }}" form="generate-form" class="h-4 w-4 rounded border-slate-300 text-sky-600 focus:ring-sky-500">
									<span>
										<span class="block text-sm font-semibold text-slate-800">{{ $officer->name }}</span>
										<span class="block text-xs text-slate-400">{{ $officer->employee_code }}</span>
									</span>
								</label>
															</div>
							<div class="mt-3 flex flex-wrap gap-2">
								<button type="button" data-copy-message="📢 Tugas Deaktivasi Hari Ini\nHalo {{ $officer->name }}, ada tugas PA baru untukmu.\nSilakan akses sistem PLN ICON PLUS untuk proses deaktivasi layanan ICONNET.\nWilayah: {{ $selectedKantorPerwakilan?->nama ?? '-' }}\nLink: {{ url('/my/tasks') }}" class="rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-100">Salin pesan WhatsApp</button>
								<form method="POST" action="{{ route('admin.assignments.remind', $officer) }}" class="inline-block">
									@csrf
									<input type="hidden" name="kantor_perwakilan_id" value="{{ $selectedKantorPerwakilan->id }}">
									<button type="submit" class="rounded-xl bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700">Kirim reminder</button>
								</form>
							</div>
						</div>
					@empty
						<p class="text-sm text-slate-400">Tidak ada petugas aktif di KP ini.</p>
					@endforelse
				</div>
			</section>

			<section class="page-panel p-5">
				<div class="mb-4">
					<h3 class="text-lg font-bold text-slate-900">PA dari File Batch</h3>
					<p class="text-xs text-slate-400">PA baru dari file langsung masuk Master PA. Hanya PA UNASSIGNED di KP ini yang bisa dibagikan.</p>
				</div>
				@if ($batchPas->isEmpty() && empty($batch['skipped']))
					<p class="text-sm text-slate-400">Belum ada PA di batch. Upload file Excel di atas, atau centang PA dari daftar di bawah.</p>
				@else
					<div class="max-h-80 space-y-2 overflow-y-auto">
						@forelse ($batchPas as $pa)
							<div class="flex items-center justify-between border-b border-slate-100 pb-2 text-sm">
								<div>
									<p class="font-semibold text-slate-700">{{ $pa->pa_number }}</p>
									<p class="text-xs text-slate-400">{{ $pa->wilayah_display ?? '-' }} · {{ $pa->pa_date?->format('d/m/Y') }}</p>
								</div>
								<span class="text-xs font-semibold text-slate-500">{{ $pa->aging }} hari</span>
							</div>
						@empty
							<p class="text-sm text-slate-400">Tidak ada PA yang siap dibagikan dari file ini.</p>
						@endforelse
					</div>
					@if ($batchTotal > $batchPas->count())
						<p class="mt-3 text-xs text-slate-400">Menampilkan {{ $batchPas->count() }} dari {{ $batchTotal }} PA di batch.</p>
					@endif
					@if (! empty($batch['skipped']))
						<div class="mt-4">
							<h4 class="text-sm font-semibold text-slate-700">Dilewati ({{ count($batch['skipped']) }})</h4>
							<div class="mt-2 max-h-40 space-y-1 overflow-y-auto text-xs text-slate-500">
								@foreach ($batch['skipped'] as $skip)
									<p><span class="font-semibold text-slate-700">{{ $skip['pa_number'] }}</span> — {{ $skip['alasan'] }}</p>
								@endforeach
							</div>
						</div>
					@endif
				@endif
			</section>
		</div>

		{{-- Daftar PA yang belum ditugaskan di KP ini: cari, centang, tambah ke batch --}}
		<section class="page-panel mt-5 p-5">
			<div class="mb-4 flex items-center justify-between gap-3">
				<div>
					<h3 class="text-lg font-bold text-slate-900">PA Belum Ditugaskan</h3>
					<p class="text-xs text-slate-400">Hanya PA di {{ $selectedKantorPerwakilan->nama }}. Centang yang mau dibagikan, lalu pencet Tambah ke Batch.</p>
				</div>
				<span class="shrink-0 rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-600">{{ $unassignedTotal }} PA</span>
			</div>
			<form method="GET" action="{{ route('admin.assignments.index') }}" class="mb-4 grid grid-cols-1 gap-2 md:grid-cols-2 xl:grid-cols-4">
				<input type="hidden" name="kantor_perwakilan_id" value="{{ $selectedKantorPerwakilan->id }}">
				<input type="search" name="q" value="{{ $search }}" placeholder="Cari No PA / ID Pelanggan / Nama..." class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700 md:col-span-2">
				<select name="sort" onchange="this.form.submit()" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
					<option value="tertua" @selected($sort === 'tertua')>PA tertua</option>
					<option value="rute" @selected($sort === 'rute')>Rute terdekat</option>
				</select>
				<div class="flex gap-2">
					<button class="flex-1 rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">Cari</button>
					@if ($search !== '' || $kabupaten !== '' || $kecamatan !== '' || $kelurahan !== '' || $sort !== 'tertua')
						<a href="{{ route('admin.assignments.index', ['kantor_perwakilan_id' => $selectedKantorPerwakilan->id]) }}" class="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">Reset</a>
					@endif
				</div>
				<label class="block text-xs font-semibold text-slate-600">Kabupaten
					<input type="search" name="kabupaten" value="{{ $kabupaten }}" list="kabupaten-options" autocomplete="off" placeholder="Ketik/cari kabupaten" class="mt-1 w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
				</label>
				<label class="block text-xs font-semibold text-slate-600">Kecamatan
					<input type="search" name="kecamatan" value="{{ $kecamatan }}" list="kecamatan-options" autocomplete="off" placeholder="Ketik/cari kecamatan" class="mt-1 w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
				</label>
				<label class="block text-xs font-semibold text-slate-600">Kelurahan
					<input type="search" name="kelurahan" value="{{ $kelurahan }}" list="kelurahan-options" autocomplete="off" placeholder="Ketik/cari kelurahan" class="mt-1 w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
				</label>
				<p class="self-end text-xs text-slate-400">Filter wilayah bisa diketik sebagian, atau dipilih dari saran yang muncul.</p>
				<datalist id="kabupaten-options">
					@foreach ($kabupatenOptions as $option)<option value="{{ $option }}"></option>@endforeach
				</datalist>
				<datalist id="kecamatan-options">
					@foreach ($kecamatanOptions as $option)<option value="{{ $option }}"></option>@endforeach
				</datalist>
				<datalist id="kelurahan-options">
					@foreach ($kelurahanOptions as $option)<option value="{{ $option }}"></option>@endforeach
				</datalist>
			</form>
			@if ($sort === 'rute')
				<p class="mb-4 text-xs text-slate-400">Diurutkan sebagai rute: berangkat dari kantor KP, lalu ke PA terdekat berikutnya — supaya alamat yang dikunjungi berurutan dan berdekatan.</p>
			@endif
			@if ($unassignedPas->isEmpty())
				<p class="text-sm text-slate-400">Tidak ada PA yang belum ditugaskan di KP ini untuk filter yang dipilih.</p>
			@else
				<div class="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-xl bg-slate-50 px-3 py-2.5">
					<label class="flex cursor-pointer items-center gap-2 text-sm font-semibold text-slate-700">
						<input type="checkbox" id="select-all-unassigned" class="h-4 w-4 rounded border-slate-300 text-sky-600 focus:ring-sky-500">
						Pilih semua yang tampil ({{ $unassignedPas->count() }} PA)
					</label>
					<span id="selected-unassigned-count" class="text-xs font-semibold text-slate-500">0 terpilih</span>
				</div>
				<div class="max-h-80 space-y-2 overflow-y-auto">
					@foreach ($unassignedPas as $pa)
						<div class="flex items-center justify-between gap-3 border-b border-slate-100 pb-2 text-sm">
							<label class="flex min-w-0 flex-1 cursor-pointer items-center gap-2">
								<input type="checkbox" name="pa_ids[]" value="{{ $pa->id }}" form="add-to-batch-form" class="unassigned-pa-checkbox h-4 w-4 shrink-0 rounded border-slate-300 text-sky-600 focus:ring-sky-500">
								<span class="min-w-0">
									<span class="block truncate font-semibold text-slate-700">{{ $pa->pa_number }}</span>
									<span class="block truncate text-xs text-slate-400">{{ $pa->wilayah_display ?? '-' }} · {{ $pa->customer_id ?? '-' }} · {{ $pa->pa_date?->format('d/m/Y') }}</span>
								</span>
							</label>
							<span class="shrink-0 text-xs font-semibold text-slate-500">
									@if ($sort === 'rute')
										{{ $pa->jarak_km !== null ? '±' . number_format($pa->jarak_km, 1, ',', '.') . ' km ' . (($pa->jarak_dari_awal ?? false) ? 'dari KP' : 'dari PA sebelumnya') : 'Tanpa koordinat' }}
									@else
										{{ $pa->aging }} hari
									@endif
								</span>
						</div>
					@endforeach
				</div>
				@if ($unassignedTotal > $unassignedPas->count())
					<p class="mt-3 text-xs text-slate-400">Menampilkan {{ $unassignedPas->count() }} dari {{ $unassignedTotal }} PA.</p>
				@endif
				<form id="add-to-batch-form" method="POST" action="{{ route('admin.assignments.add-to-batch') }}" class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-sky-200 bg-sky-50 p-4">
					@csrf
					<input type="hidden" name="kantor_perwakilan_id" value="{{ $selectedKantorPerwakilan->id }}">
					<input type="hidden" name="q" value="{{ $search }}">
					<input type="hidden" name="kabupaten" value="{{ $kabupaten }}">
					<input type="hidden" name="kecamatan" value="{{ $kecamatan }}">
					<input type="hidden" name="kelurahan" value="{{ $kelurahan }}">
					<input type="hidden" name="sort" value="{{ $sort }}">
					<div class="space-y-2">
						<p class="text-sm text-sky-800">PA yang dicentang akan masuk ke batch dan siap dibagikan saat Generate Tugas.</p>
						<label class="flex cursor-pointer items-center gap-2 text-sm font-bold text-sky-900">
							<input type="checkbox" name="select_all_filtered" value="1" class="h-4 w-4 rounded border-sky-300 text-sky-600 focus:ring-sky-500">
							Pilih semua hasil filter ({{ number_format($unassignedTotal) }} PA)
						</label>
					</div>
					<button class="rounded-xl bg-sky-600 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-sky-600/20 hover:bg-sky-700">Tambah ke Batch</button>
				</form>
			@endif
		</section>
		@if ($batchTotal > 0)
		<form id="generate-form" method="POST" action="{{ route('admin.assignments.generate') }}" class="mt-5 rounded-2xl border border-sky-200 bg-sky-50 p-5">
			@csrf
			<input type="hidden" name="kantor_perwakilan_id" value="{{ $selectedKantorPerwakilan->id }}">
			<div class="flex flex-wrap items-center justify-between gap-3">
				<div>
					<h3 class="font-bold text-sky-900">Konfirmasi pembagian</h3>
					<p class="text-sm text-sky-700">{{ $batchTotal }} PA di batch akan dibagikan ke petugas yang dicentang di {{ $selectedKantorPerwakilan->nama }}.</p>
				</div>
				<div class="flex items-center gap-2">
					<button class="rounded-xl bg-sky-600 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-sky-600/20 hover:bg-sky-700" onclick="return confirm('Generate assignment untuk batch ini sekarang?')">Generate Tugas</button>
				</div>
			</div>
		</form>
		@endif
	@endif
@endsection

@push('scripts')
	<script>
		const selectAllUnassigned = document.getElementById('select-all-unassigned');
		const unassignedCheckboxes = Array.from(document.querySelectorAll('.unassigned-pa-checkbox'));
		const selectedUnassignedCount = document.getElementById('selected-unassigned-count');
		const updateSelectedUnassigned = () => {
			const selected = unassignedCheckboxes.filter((checkbox) => checkbox.checked).length;
			if (selectedUnassignedCount) {
				selectedUnassignedCount.textContent = selected + ' terpilih';
			}
			if (selectAllUnassigned) {
				selectAllUnassigned.checked = unassignedCheckboxes.length > 0 && selected === unassignedCheckboxes.length;
				selectAllUnassigned.indeterminate = selected > 0 && selected < unassignedCheckboxes.length;
			}
		};
		selectAllUnassigned?.addEventListener('change', () => {
			unassignedCheckboxes.forEach((checkbox) => checkbox.checked = selectAllUnassigned.checked);
			updateSelectedUnassigned();
		});
		unassignedCheckboxes.forEach((checkbox) => checkbox.addEventListener('change', updateSelectedUnassigned));
		updateSelectedUnassigned();

		document.querySelectorAll('[data-copy-message]').forEach((button) => {
			button.addEventListener('click', async () => {
				await navigator.clipboard.writeText(button.dataset.copyMessage);
				const original = button.textContent;
				button.textContent = 'Pesan tersalin';
				window.setTimeout(() => button.textContent = original, 1500);
			});
		});
	</script>
@endpush
