@props(['label', 'value', 'tone' => 'navy'])

@php
    $tones = [
        'navy' => 'bg-slate-50 text-slate-950',
        'blue' => 'bg-sky-50 text-sky-800',
        'green' => 'bg-emerald-50 text-emerald-700',
        'orange' => 'bg-orange-50 text-orange-700',
        'red' => 'bg-red-50 text-red-700',
    ];
@endphp

<div {{ $attributes->merge(['class' => 'min-w-0 rounded-2xl p-3.5 ' . ($tones[$tone] ?? $tones['navy'])]) }}>
    <p class="truncate text-[10px] font-extrabold uppercase tracking-[0.13em] opacity-70">{{ $label }}</p>
    <p class="mt-1.5 text-2xl font-extrabold leading-none">{{ $value }}</p>
    {{ $slot }}
</div>
