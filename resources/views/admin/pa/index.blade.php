@extends('layouts.admin')

@php
	$active = 'pa';
	$title = 'Master Data PA';
	$subtitle = 'Cari, filter, dan pantau seluruh data deaktivasi pelanggan';
@endphp

@section('title', 'Master Data PA')

@section('content')
	<div class="space-y-5">
		<div class="mb-6 flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
			<div>
				<span class="page-kicker">Master Data</span>
				<h2 class="mt-3 text-2xl font-extrabold tracking-tight text-slate-900">Master Data PA</h2>
				<p class="mt-1 text-sm text-slate-500">{{ number_format($paOrders->total()) }} data ditemukan</p>
			</div>
			@can('exportReport')
				<div class="flex flex-wrap gap-2">
					<a href="{{ route('reports.export', request()->query()) }}" class="inline-flex items-center rounded-xl bg-sky-600 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-sky-600/20 hover:bg-sky-700">Export Excel</a>
				</div>
			@endcan
		</div>

		<div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
			<div class="page-panel p-4">
				<p class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">Total PA</p>
				<p class="mt-2 text-2xl font-extrabold text-slate-900">{{ number_format($paOrders->total()) }}</p>
			</div>
			<div class="page-panel p-4">
				<p class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">Assigned</p>
				<p class="mt-2 text-2xl font-extrabold text-slate-900">{{ $paOrders->where('current_status', 'ASSIGNED')->count() }}</p>
			</div>
			<div class="page-panel p-4">
				<p class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">On Progress</p>
				<p class="mt-2 text-2xl font-extrabold text-amber-600">{{ $paOrders->where('current_status', 'ON_PROGRESS')->count() }}</p>
			</div>
			<div class="page-panel p-4">
				<p class="text-[11px] font-bold uppercase tracking-[0.12em] text-slate-400">Done</p>
				<p class="mt-2 text-2xl font-extrabold text-emerald-600">{{ $paOrders->where('current_status', 'DONE')->count() }}</p>
			</div>
		</div>

		@can('uploadPa')
		{{-- Upload Excel + tambah PA manual --}}
		@if(session('status'))
			<div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>
		@endif
		@if($errors->any())
			<div class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
				<ul class="list-disc pl-5">
					@foreach($errors->all() as $error)
						<li>{{ $error }}</li>
					@endforeach
				</ul>
			</div>
		@endif
		@if(session('pa_import_skipped'))
			<div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
				<p class="font-semibold">Dilewati saat import ({{ count(session('pa_import_skipped')) }}):</p>
				<ul class="mt-1 list-disc pl-5">
					@foreach(session('pa_import_skipped') as $skip)
						<li><span class="font-semibold">{{ $skip['pa_number'] }}</span> — {{ $skip['alasan'] }}</li>
					@endforeach
				</ul>
			</div>
		@endif
		<div class="grid grid-cols-1 gap-5 xl:grid-cols-2">
			<section class="page-panel p-5">
				<div class="mb-4">
					<h3 class="text-lg font-bold text-slate-900">Upload Excel</h3>
					<p class="text-xs text-slate-400">Import banyak PA sekaligus. Kolom: NO PA, ID PELANGGAN, WILAYAH, KP, CATATAN.</p>
				</div>
				<form method="POST" action="{{ route('admin.pa.import') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3">
					@csrf
					<div class="min-w-[220px] flex-1">
						<label class="mb-1 block text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">File Excel</label>
						<input type="file" name="pa_file" accept=".xlsx,.xls,.csv" required class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
					</div>
					<button class="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">Upload</button>
					<a href="{{ route('admin.pa.template') }}" class="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">Unduh Template Excel</a>
				</form>
			</section>
			<section class="page-panel p-5">
				<div class="mb-4">
					<h3 class="text-lg font-bold text-slate-900">Tambah PA Manual</h3>
					<p class="text-xs text-slate-400">Isi satu PA baru. Status awal UNASSIGNED.</p>
				</div>
				<form method="POST" action="{{ route('admin.pa.store') }}" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
					@csrf
					<div>
						<label class="mb-1 block text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">No PA *</label>
						<input type="text" name="pa_number" required value="{{ old('pa_number') }}" placeholder="PA-..." class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
					</div>
					<div>
						<label class="mb-1 block text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">ID Pelanggan</label>
						<input type="text" name="customer_id" value="{{ old('customer_id') }}" placeholder="ID pelanggan" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
					</div>
					<div>
						<label class="mb-1 block text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">ID PLN</label>
						<input type="text" name="id_pln" value="{{ old('id_pln') }}" placeholder="ID PLN dari plan harian" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
					</div>					<div>
						<label class="mb-1 block text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">Telepon</label>
						<input type="text" name="contact_phone" value="{{ old('contact_phone') }}" placeholder="No. telepon pelanggan" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
					</div>
					<div class="sm:col-span-2">
						<label class="mb-1 block text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">Alamat</label>
						<input type="text" name="address" value="{{ old('address') }}" placeholder="Alamat pelanggan" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
					</div>
					<div>
						<label class="mb-1 block text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">Kabupaten / Wilayah</label>
						<input type="text" name="wilayah" value="{{ old('wilayah') }}" placeholder="Kabupaten, Kecamatan, Kelurahan" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
					</div>
					<div>
						<label class="mb-1 block text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">Kecamatan</label>
						<input type="text" name="kecamatan" value="{{ old('kecamatan') }}" placeholder="Kecamatan" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
					</div>
					<div>
						<label class="mb-1 block text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">Kelurahan</label>
						<input type="text" name="kelurahan" value="{{ old('kelurahan') }}" placeholder="Kelurahan" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
					</div>					<div>
						<label class="mb-1 block text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">Latitude</label>
						<input type="number" step="any" name="latitude" value="{{ old('latitude') }}" placeholder="-6.9175" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
					</div>					<div>
						<label class="mb-1 block text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">Longitude</label>
						<input type="number" step="any" name="longitude" value="{{ old('longitude') }}" placeholder="107.6191" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
					</div>					<div>
						<label class="mb-1 block text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">Kantor Perwakilan (KP) *</label>
						<select name="kantor_perwakilan_id" required class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
							<option value="">Pilih KP</option>
							@foreach ($kantorPerwakilans as $kantor)
								<option value="{{ $kantor->id }}" @selected((string) old('kantor_perwakilan_id') === (string) $kantor->id)>{{ $kantor->nama }}</option>
							@endforeach
						</select>
					</div>
					<div>
						<label class="mb-1 block text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">Tanggal PA *</label>
						<input type="date" name="pa_date" required value="{{ old('pa_date', now()->toDateString()) }}" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
					</div>
					<div class="sm:col-span-2">
						<label class="mb-1 block text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">Catatan</label>
						<input type="text" name="notes" value="{{ old('notes') }}" placeholder="Catatan (opsional)" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700">
					</div>
					<div class="sm:col-span-2">
						<button class="rounded-xl bg-sky-600 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-sky-600/20 hover:bg-sky-700">Simpan PA</button>
					</div>
				</form>
			</section>
		</div>
	@endcan
	<form method="GET" action="{{ route('admin.pa.index') }}" class="page-panel mb-5 grid grid-cols-1 gap-3 p-4 md:grid-cols-2 xl:grid-cols-7">
		<input name="search" value="{{ request('search') }}" placeholder="Cari nomor PA, pelanggan, atau ID" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700 placeholder:text-slate-400 focus:border-sky-400 focus:bg-white">
		<select name="status" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700 focus:border-sky-400 focus:bg-white">
			<option value="">Semua status</option>
			@foreach ($statuses as $status)
				<option value="{{ $status }}" @selected(request('status') === $status)>{{ str_replace('_', ' ', $status) }}</option>
			@endforeach
		</select>
		<select name="geocode_status" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700 focus:border-sky-400 focus:bg-white">
			<option value="">Semua status lokasi</option>
			@foreach ($geocodeStatuses as $status => $label)
				<option value="{{ $status }}" @selected(request('geocode_status') === $status)>{{ $label }}</option>
			@endforeach
		</select>
		<input type="search" name="kabupaten" value="{{ request('kabupaten', request('wilayah')) }}" list="master-kabupaten-options" autocomplete="off" placeholder="Kabupaten" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700 focus:border-sky-400 focus:bg-white">
		<input type="search" name="kecamatan" value="{{ request('kecamatan') }}" list="master-kecamatan-options" autocomplete="off" placeholder="Kecamatan" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700 focus:border-sky-400 focus:bg-white">
		<input type="search" name="kelurahan" value="{{ request('kelurahan') }}" list="master-kelurahan-options" autocomplete="off" placeholder="Kelurahan" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700 focus:border-sky-400 focus:bg-white">
		<datalist id="master-kabupaten-options">@foreach ($kabupatenOptions as $option)<option value="{{ $option }}"></option>@endforeach</datalist>
		<datalist id="master-kecamatan-options">@foreach ($kecamatanOptions as $option)<option value="{{ $option }}"></option>@endforeach</datalist>
		<datalist id="master-kelurahan-options">@foreach ($kelurahanOptions as $option)<option value="{{ $option }}"></option>@endforeach</datalist>
		<select name="kantor_perwakilan_id" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700 focus:border-sky-400 focus:bg-white">
			<option value="">Semua KP</option>
			@foreach ($kantorPerwakilans as $kantor)
				<option value="{{ $kantor->id }}" @selected((string) request('kantor_perwakilan_id') === (string) $kantor->id)>{{ $kantor->nama }}</option>
			@endforeach
		</select>
		<select name="officer_id" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700 focus:border-sky-400 focus:bg-white">
			<option value="">Semua petugas</option>
			@foreach ($officers as $officer)
				<option value="{{ $officer->id }}" @selected((string) request('officer_id') === (string) $officer->id)>{{ $officer->name }}</option>
			@endforeach
		</select>
		<select name="per_page" aria-label="Jumlah data per halaman" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700 focus:border-sky-400 focus:bg-white">
			@foreach(\App\Support\PaginationOptions::PAGE_SIZES as $option)
				<option value="{{ $option }}" @selected($perPage === $option)>{{ $option }} per halaman</option>
			@endforeach
		</select>
		<div class="flex gap-2">
			<input type="date" name="pa_date" value="{{ request('pa_date') }}" class="min-w-0 flex-1 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-sm text-slate-700 focus:border-sky-400 focus:bg-white">
			<button class="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">Filter</button>
		</div>
	</form>

	<div class="page-panel overflow-hidden">
		<div class="overflow-x-auto">
			<table class="w-full text-left text-sm">
				<thead class="bg-slate-50 text-[11px] uppercase tracking-[0.12em] text-slate-500">
					<tr>
						<th class="px-5 py-3 font-medium">No PA</th>
						<th class="px-5 py-3 font-medium">ID Pelanggan</th>
						<th class="px-5 py-3 font-medium">ID PLN</th>
						<th class="px-5 py-3 font-medium">Kabupaten</th>
						<th class="px-5 py-3 font-medium">Kecamatan</th>
						<th class="px-5 py-3 font-medium">Kelurahan</th>
						<th class="px-5 py-3 font-medium">Petugas</th>
						<th class="px-5 py-3 font-medium">Tanggal PA</th>
						<th class="px-5 py-3 font-medium">Status</th>
						<th class="px-5 py-3 font-medium">Lokasi</th>
						<th class="px-5 py-3 font-medium text-right">Aksi</th>
					</tr>
				</thead>
				<tbody class="divide-y divide-slate-100">
					@forelse ($paOrders as $paOrder)
						<tr class="hover:bg-slate-50/70">
							<td class="px-5 py-4">
								<p class="font-semibold text-slate-800">{{ $paOrder->pa_number }}</p>
								<p class="mt-1 text-xs text-slate-400">{{ $paOrder->customer_name }}</p>
							</td>
							<td class="px-5 py-4 text-slate-500">{{ $paOrder->customer_id ?? '-' }}</td>
							<td class="px-5 py-4 font-mono text-sm text-slate-700">{{ $paOrder->id_pln ?? '-' }}</td>
							<td class="px-5 py-4 text-slate-500">{{ $paOrder->kabupaten_display ?? '-' }}</td>
							<td class="px-5 py-4 text-slate-500">{{ $paOrder->kecamatan_display ?? '-' }}</td>
							<td class="px-5 py-4 text-slate-500">{{ $paOrder->kelurahan_display ?? '-' }}</td>
							<td class="px-5 py-4 text-slate-500">{{ $paOrder->current_status !== \App\Models\PaOrder::STATUS_UNASSIGNED ? ($paOrder->currentOfficer?->name ?? '-') : '-' }}</td>
							<td class="px-5 py-4 text-slate-500">{{ $paOrder->pa_date?->format('d/m/Y') ?? '-' }}</td>
							<td class="px-5 py-4"><x-badge-status :status="$paOrder->current_status" /></td>
							<td class="px-5 py-4">
								@php
									$locationStatus = match ($paOrder->geocode_status) {
										\App\Models\PaOrder::GEOCODE_STATUS_OK => ['Siap', 'text-emerald-700'],
										\App\Models\PaOrder::GEOCODE_STATUS_FAILED => ['Gagal', 'text-rose-700'],
										default => ['Antrean', 'text-amber-700'],
									};
								@endphp
								<span class="text-xs font-semibold {{ $locationStatus[1] }}">{{ $locationStatus[0] }}</span>
								@if ($paOrder->latitude !== null && $paOrder->longitude !== null)
									<p class="mt-1 text-xs text-slate-400">{{ number_format($paOrder->latitude, 5) }}, {{ number_format($paOrder->longitude, 5) }}</p>
								@endif
							</td>
							<td class="px-5 py-4 text-right"><a href="{{ route('admin.pa.show', $paOrder) }}" class="inline-flex items-center rounded-lg bg-sky-50 px-2.5 py-1.5 text-sm font-semibold text-sky-700 hover:bg-sky-100">Detail</a></td>
						</tr>
					@empty
						<tr><td colspan="11" class="px-5 py-10 text-center text-sm text-slate-400">Belum ada data PA yang sesuai filter.</td></tr>
					@endforelse
				</tbody>
			</table>
		</div>
		@if ($paOrders->hasPages())
			<div class="border-t border-slate-100 px-5 py-3">{{ $paOrders->links() }}</div>
		@endif
	</div>
@endsection
