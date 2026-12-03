@props(['title'])

<details {{ $attributes->merge(['class' => 'overflow-hidden rounded-3xl border border-orange-200 bg-orange-50']) }}>
    <summary class="flex min-h-12 cursor-pointer list-none items-center justify-between gap-3 px-4 py-3 text-sm font-extrabold text-orange-800">
        <span>{{ $title }}</span>
        <span class="text-lg" aria-hidden="true">+</span>
    </summary>
    <div class="border-t border-orange-100 bg-white p-4">
        {{ $slot }}
    </div>
</details>
