@props(['percent', 'tone' => 'blue', 'label' => null])

@php
    $percent = max(0, min(100, (float) $percent));
    $tones = [
        'blue' => 'bg-sky-600',
        'green' => 'bg-emerald-500',
        'orange' => 'bg-orange-500',
    ];
@endphp

<div {{ $attributes }}>
    @if ($label)
        <div class="mb-2 flex items-center justify-between gap-3 text-xs font-bold text-slate-600">
            <span>{{ $label }}</span>
            <span>{{ number_format($percent, 0) }}%</span>
        </div>
    @endif
    <div class="h-2.5 overflow-hidden rounded-full bg-slate-100" role="progressbar" aria-valuenow="{{ (int) $percent }}" aria-valuemin="0" aria-valuemax="100">
        <div class="h-full rounded-full transition-[width] duration-500 {{ $tones[$tone] ?? $tones['blue'] }}" style="width: {{ $percent }}%"></div>
    </div>
</div>
