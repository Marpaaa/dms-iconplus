@props(['name', 'label', 'id', 'accept' => 'image/*', 'required' => false, 'hint' => null])

<div class="mobile-file-upload" data-file-preview>
    <div class="mobile-dropzone rounded-2xl border border-dashed border-sky-200 bg-sky-50/70 p-4">
        <span class="flex items-center gap-3">
            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-white text-sky-700 shadow-sm" aria-hidden="true">
                <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 8.5A1.5 1.5 0 014.5 7h2l1.5-2h8L17.5 7h2A1.5 1.5 0 0121 8.5v9a1.5 1.5 0 01-1.5 1.5h-15A1.5 1.5 0 013 17.5v-9zM15.5 12a3.5 3.5 0 11-7 0 3.5 3.5 0 017 0z" />
                </svg>
            </span>
            <span class="min-w-0 flex-1">
                <span class="block text-sm font-extrabold text-slate-800">{{ $label }}</span>
                <span class="mt-0.5 block text-xs text-slate-500">{{ $hint ?? 'Ambil foto langsung atau pilih dari perangkat' }}</span>
            </span>
        </span>
        <span class="mt-3 grid grid-cols-2 gap-2">
            <label for="{{ $id }}-camera" class="inline-flex min-h-10 cursor-pointer items-center justify-center rounded-xl bg-sky-600 px-3 text-xs font-bold text-white shadow-sm">Ambil Foto</label>
            <label for="{{ $id }}" class="inline-flex min-h-10 cursor-pointer items-center justify-center rounded-xl bg-white px-3 text-xs font-bold text-sky-800 shadow-sm">Pilih File</label>
        </span>
        <input id="{{ $id }}-camera" type="file" accept="image/*" capture="environment" class="sr-only" data-camera-input>
        <input id="{{ $id }}" type="file" name="{{ $name }}" accept="{{ $accept }}" @required($required) class="sr-only" data-file-input>
    </div>
    <div class="mt-2 hidden items-center gap-3 rounded-2xl border border-slate-100 bg-white p-2" data-file-selected>
        <img class="hidden h-14 w-14 rounded-xl object-cover" alt="Pratinjau berkas" data-file-image>
        <span class="min-w-0 flex-1 truncate text-xs font-semibold text-slate-600" data-file-name></span>
        <button type="button" class="inline-flex min-h-9 min-w-9 items-center justify-center rounded-full bg-red-50 text-red-700" aria-label="Hapus berkas terpilih" data-file-clear>&times;</button>
    </div>
</div>
