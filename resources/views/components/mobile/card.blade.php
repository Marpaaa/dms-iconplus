@props(['class' => ''])

<section {{ $attributes->merge(['class' => 'rounded-3xl border border-slate-100 bg-white shadow-[0_12px_34px_-24px_rgba(15,23,42,0.28)] ' . $class]) }}>
    {{ $slot }}
</section>
