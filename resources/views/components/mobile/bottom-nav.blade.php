@props(['active' => null])

@php
    $navItems = [
        ['key' => 'tasks', 'label' => 'Tugas', 'route' => 'petugas.tasks.index', 'icon' => 'list'],
        ['key' => 'report', 'label' => 'Laporan', 'route' => 'petugas.tasks.report', 'icon' => 'check'],
        ['key' => 'history', 'label' => 'Riwayat', 'route' => 'petugas.tasks.history', 'icon' => 'clock'],
        ['key' => 'profile', 'label' => 'Profil', 'route' => 'petugas.profile', 'icon' => 'users'],
    ];
@endphp

<nav aria-label="Navigasi utama" class="mobile-bottom-nav fixed bottom-0 left-1/2 z-40 w-full max-w-md -translate-x-1/2 px-4">
    <div class="mx-auto mb-2 flex min-h-[68px] w-full items-center justify-around rounded-full border border-white/70 bg-white/75 px-2 shadow-[0_18px_40px_-18px_rgba(15,23,42,0.25)] backdrop-blur-xl">
        @foreach ($navItems as $item)
            <a
                href="{{ route($item['route']) }}"
                @if ($active === $item['key']) aria-current="page" @endif
                class="flex min-w-[62px] flex-1 flex-col items-center justify-center gap-1 text-[10px] {{ $active === $item['key'] ? 'font-extrabold text-slate-900' : 'font-semibold text-slate-500 hover:text-slate-900' }}"
            >
                <span class="flex h-9 w-9 items-center justify-center rounded-full {{ $active === $item['key'] ? 'bg-sky-600 text-white' : 'text-slate-500' }}">
                    <x-dashboard-icon :name="$item['icon']" class="h-4 w-4" />
                </span>
                <span>{{ $item['label'] }}</span>
            </a>
        @endforeach
    </div>
</nav>
