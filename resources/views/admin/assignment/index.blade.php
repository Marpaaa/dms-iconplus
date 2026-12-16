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
						<p class="text-xs text-slate-400">Centang dulu petugas yang menerima tugas. Tidak ada yang tercentang otomatis. Salin reminder berisi PA yang sedang ada di batch, bisa disalin sebelum Generate.</p>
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
								@php($waMessage = app(\App\Services\WhatsappReminderService::class)->buildPaListMessage($batchReminderPas))
								<button type="button" data-copy-message="{{ $waMessage }}" @disabled($waMessage === '') class="rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-50">Salin reminder batch</button>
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
					<form id="remove-batch-form" method="POST" action="{{ route('admin.assignments.remove-from-batch') }}" class="mb-3 flex items-center justify-between gap-2">
						@csrf
						<input type="hidden" name="kantor_perwakilan_id" value="{{ $selectedKantorPerwakilan->id }}">
						<label class="flex items-center gap-2 text-xs font-medium text-slate-600">
							<input type="checkbox" id="batch-select-all" name="select_all_batch" value="1" class="h-4 w-4 rounded border-slate-300 text-sky-600 focus:ring-sky-500">
							Pilih semua di batch
						</label>
						<button type="submit" class="rounded-xl border border-rose-200 bg-rose-50 px-3 py-1.5 text-xs font-semibold text-rose-600 hover:bg-rose-100">Keluarkan yang dipilih</button>
					</form>
					<div class="max-h-80 space-y-2 overflow-y-auto">
						@forelse ($batchPas as $pa)
							<div class="flex items-center justify-between gap-2 border-b border-slate-100 pb-2 text-sm">
								<input type="checkbox" name="pa_ids[]" value="{{ $pa->id }}" form="remove-batch-form" class="batch-pa-check h-4 w-4 shrink-0 rounded border-slate-300 text-sky-600 focus:ring-sky-500" aria-label="Pilih {{ $pa->pa_number }}">
								<form method="POST" action="{{ route('admin.assignments.remove-from-batch') }}" class="shrink-0">
									@csrf
									<input type="hidden" name="kantor_perwakilan_id" value="{{ $selectedKantorPerwakilan->id }}">
									<input type="hidden" name="pa_id" value="{{ $pa->id }}">
									<button type="submit" title="Keluarkan dari batch" aria-label="Keluarkan {{ $pa->pa_number }} dari batch" class="flex h-6 w-6 items-center justify-center rounded-full border border-rose-200 bg-rose-50 text-xs font-bold text-rose-600 hover:bg-rose-100">✕</button>
								</form>
								<div class="min-w-0 flex-1">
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
			<form method="GET" action="{{ route('admin.assignments.index') }}" class="mb-4 flex flex-col gap-2 sm:flex-row">
				<input type="hidden" name="kantor_perwakilan_id" value="{{ $selectedKantorPerwakilan->id }}">
				<input type="search" name="q" value="{{ $search }}" placeholder="Cari No PA / ID Pelanggan / Nama / Kabupaten / Kecamatan / Kelurahan..." class="min-w-0 flex-1 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
				<div class="flex gap-2">
					<button class="flex-1 rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800 sm:flex-none">Cari</button>
					@if ($search !== '')
						<a href="{{ route('admin.assignments.index', ['kantor_perwakilan_id' => $selectedKantorPerwakilan->id]) }}" class="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">Reset</a>
					@endif
				</div>
			</form>
			@if ($unassignedPas->isEmpty())
				<p class="text-sm text-slate-400">Tidak ada PA yang belum ditugaskan di KP ini untuk pencarian yang dipilih.</p>
			@else
				<div class="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-xl bg-slate-50 px-3 py-2.5">
					<label class="flex cursor-pointer items-center gap-2 text-sm font-semibold text-slate-700">
						<input type="checkbox" id="select-all-unassigned" class="h-4 w-4 rounded border-slate-300 text-sky-600 focus:ring-sky-500">
						Pilih semua halaman ini ({{ $unassignedPas->count() }} PA)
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
								<span class="shrink-0 text-xs font-semibold text-slate-500">{{ $pa->aging }} hari</span>
						</div>
					@endforeach
				</div>
				<div class="mt-4 flex flex-wrap items-center justify-between gap-3">
					<p class="text-xs text-slate-400">Halaman {{ $unassignedPas->currentPage() }} dari {{ $unassignedPas->lastPage() }} · menampilkan {{ $unassignedPas->firstItem() }}–{{ $unassignedPas->lastItem() }} dari {{ number_format($unassignedTotal) }} PA. Pilihan tetap tersimpan saat pindah halaman.</p>
					<div class="flex items-center gap-2">
						@if ($unassignedPas->onFirstPage())
							<span class="rounded-xl border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-300">Sebelumnya</span>
						@else
							<a href="{{ $unassignedPas->previousPageUrl() }}" class="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Sebelumnya</a>
						@endif
						<span class="text-xs font-bold text-slate-600">{{ $unassignedPas->currentPage() }} / {{ $unassignedPas->lastPage() }}</span>
						@if ($unassignedPas->hasMorePages())
							<a href="{{ $unassignedPas->nextPageUrl() }}" class="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Berikutnya</a>
						@else
							<span class="rounded-xl border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-300">Berikutnya</span>
						@endif
					</div>
				</div>
				<form id="add-to-batch-form" method="POST" action="{{ route('admin.assignments.add-to-batch') }}" class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-sky-200 bg-sky-50 p-4">
					@csrf
					<input type="hidden" name="kantor_perwakilan_id" value="{{ $selectedKantorPerwakilan->id }}">
					<input type="hidden" name="q" value="{{ $search }}">
					<p class="text-sm text-sky-800">PA yang dicentang dari semua halaman akan masuk ke batch dan siap dibagikan saat Generate Tugas. Satu halaman berisi 20 PA.</p>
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
		const addToBatchForm = document.getElementById('add-to-batch-form');
		const selectionParams = new URLSearchParams(window.location.search);
		const selectionKey = 'assignment-selected-' + (selectionParams.get('kantor_perwakilan_id') || '') + '-' + (selectionParams.get('q') || '');
		let selectedUnassignedIds = new Set(JSON.parse(sessionStorage.getItem(selectionKey) || '[]').map(String));
		unassignedCheckboxes.forEach((checkbox) => checkbox.checked = selectedUnassignedIds.has(String(checkbox.value)));
		const updateSelectedUnassigned = () => {
			sessionStorage.setItem(selectionKey, JSON.stringify(Array.from(selectedUnassignedIds)));
			const selectedOnPage = unassignedCheckboxes.filter((checkbox) => checkbox.checked).length;
			if (selectedUnassignedCount) {
				selectedUnassignedCount.textContent = selectedUnassignedIds.size + ' terpilih';
			}
			if (selectAllUnassigned) {
				selectAllUnassigned.checked = unassignedCheckboxes.length > 0 && selectedOnPage === unassignedCheckboxes.length;
				selectAllUnassigned.indeterminate = selectedOnPage > 0 && selectedOnPage < unassignedCheckboxes.length;
			}
		};
		selectAllUnassigned?.addEventListener('change', () => {
			unassignedCheckboxes.forEach((checkbox) => {
				checkbox.checked = selectAllUnassigned.checked;
				if (checkbox.checked) selectedUnassignedIds.add(String(checkbox.value));
				else selectedUnassignedIds.delete(String(checkbox.value));
			});
			updateSelectedUnassigned();
		});
		unassignedCheckboxes.forEach((checkbox) => checkbox.addEventListener('change', () => {
			if (checkbox.checked) selectedUnassignedIds.add(String(checkbox.value));
			else selectedUnassignedIds.delete(String(checkbox.value));
			updateSelectedUnassigned();
		}));
		addToBatchForm?.addEventListener('submit', () => {
			const onPage = new Set(unassignedCheckboxes.map((checkbox) => String(checkbox.value)));
			selectedUnassignedIds.forEach((id) => {
				if (!onPage.has(id)) {
					const input = document.createElement('input');
					input.type = 'hidden';
					input.name = 'pa_ids[]';
					input.value = id;
					addToBatchForm.appendChild(input);
				}
			});
			sessionStorage.removeItem(selectionKey);
		});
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
<script>
document.getElementById('batch-select-all')?.addEventListener('change', function () {
    document.querySelectorAll('.batch-pa-check').forEach(function (box) { box.checked = this.checked; }.bind(this));
});
</script>
