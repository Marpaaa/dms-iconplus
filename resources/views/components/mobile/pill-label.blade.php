@props(['tone' => 'blue'])

@php
    $tones = [
        'blue' => 'bg-sky-100 text-sky-800',
        'green' => 'bg-emerald-100 text-emerald-800',
        'orange' => 'bg-orange-100 text-orange-800',
        'red' => 'bg-red-100 text-red-800',
        'slate' => 'bg-slate-100 text-slate-700',
        'white' => 'bg-white/15 text-white',
    ];
@endphp

<span {{ $attributes->merge(['class' => 'inline-flex max-w-full items-center rounded-full px-3 py-1 text-[10px] font-extrabold uppercase tracking-[0.12em] ' . ($tones[$tone] ?? $tones['blue'])]) }}>
    {{ $slot }}
</span>
