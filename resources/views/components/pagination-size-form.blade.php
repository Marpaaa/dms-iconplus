@props(['perPage' => 25])

<form method="GET" action="{{ url()->current() }}" class="flex flex-wrap items-center justify-end gap-2 py-2">
    @foreach(request()->except(['page', 'per_page']) as $name => $value)
        @if(is_scalar($value))
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endif
    @endforeach
    <label class="flex items-center gap-2 text-xs font-semibold text-slate-600">
        Tampilkan
        <select name="per_page" class="rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-sm text-slate-700">
            @foreach(\App\Support\PaginationOptions::PAGE_SIZES as $option)
                <option value="{{ $option }}" @selected((int) $perPage === $option)>{{ $option }}</option>
            @endforeach
        </select>
        per halaman
    </label>
    <button type="submit" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Terapkan</button>
</form>
