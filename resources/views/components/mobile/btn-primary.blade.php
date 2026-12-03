@props(['href' => null, 'type' => 'button'])

@if ($href)
    <a href="{{ $href }}" {{ $attributes->merge(['class' => 'inline-flex min-h-11 items-center justify-center gap-2 rounded-2xl bg-sky-600 px-4 py-3 text-center text-sm font-extrabold text-white shadow-sm hover:bg-sky-700']) }}>{{ $slot }}</a>
@else
    <button type="{{ $type }}" {{ $attributes->merge(['class' => 'inline-flex min-h-11 items-center justify-center gap-2 rounded-2xl bg-sky-600 px-4 py-3 text-center text-sm font-extrabold text-white shadow-sm hover:bg-sky-700 disabled:cursor-wait disabled:opacity-70']) }}>{{ $slot }}</button>
@endif
