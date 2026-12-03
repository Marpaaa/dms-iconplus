@props(['eyebrow' => null, 'title', 'subtitle' => null])

<header {{ $attributes->merge(['class' => 'space-y-1']) }}>
    @if ($eyebrow)
        <p class="text-[11px] font-extrabold uppercase tracking-[0.16em] text-sky-700">{{ $eyebrow }}</p>
    @endif
    <h1 class="text-2xl font-extrabold tracking-tight text-slate-950">{{ $title }}</h1>
    @if ($subtitle)
        <p class="text-sm leading-6 text-slate-500">{{ $subtitle }}</p>
    @endif
    {{ $slot }}
</header>
