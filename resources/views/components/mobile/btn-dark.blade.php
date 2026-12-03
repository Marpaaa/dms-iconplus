@props(['href' => null, 'type' => 'button'])

@if ($href)
    <a href="{{ $href }}" {{ $attributes->merge(['class' => 'inline-flex min-h-11 items-center justify-center gap-2 rounded-2xl bg-slate-900 px-4 py-3 text-center text-sm font-extrabold text-white shadow-sm hover:bg-slate-800']) }}>{{ $slot }}</a>
@else
    <button type="{{ $type }}" {{ $attributes->merge(['class' => 'inline-flex min-h-11 items-center justify-center gap-2 rounded-2xl bg-slate-900 px-4 py-3 text-center text-sm font-extrabold text-white shadow-sm hover:bg-slate-800 disabled:opacity-60']) }}>{{ $slot }}</button>
@endif
