@props(['title', 'description' => null])

<div {{ $attributes->merge(['class' => 'rounded-3xl border border-dashed border-slate-200 bg-white px-5 py-10 text-center']) }}>
    <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-sky-50 text-sky-700" aria-hidden="true">
        <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
            <path stroke-linecap="round" stroke-linejoin="round" d="M8 12.5l2.5 2.5L16 9.5M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
        </svg>
    </span>
    <h3 class="mt-4 text-sm font-extrabold text-slate-800">{{ $title }}</h3>
    @if ($description)
        <p class="mx-auto mt-1 max-w-xs text-sm leading-6 text-slate-500">{{ $description }}</p>
    @endif
    {{ $slot }}
</div>
