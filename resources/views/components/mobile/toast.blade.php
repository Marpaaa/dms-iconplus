@props(['type' => 'info'])

@php
    $tones = [
        'success' => 'border-emerald-200 bg-emerald-50 text-emerald-800',
        'warning' => 'border-amber-200 bg-amber-50 text-amber-900',
        'error' => 'border-red-200 bg-red-50 text-red-800',
        'info' => 'border-sky-200 bg-sky-50 text-sky-800',
    ];
@endphp

<div role="status" {{ $attributes->merge(['class' => 'rounded-2xl border px-4 py-3 text-sm font-semibold leading-6 ' . ($tones[$type] ?? $tones['info'])]) }}>
    {{ $slot }}
</div>
