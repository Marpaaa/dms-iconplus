@php
    \Carbon\Carbon::setLocale('id');
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Tugas Saya') — PLN ICON PLUS</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-[#F3F7FB] font-sans text-slate-800 antialiased">
    <div class="mobile-shell mx-auto flex min-h-screen w-full max-w-md flex-col">
        <header class="sticky top-0 z-30 border-b border-slate-100 bg-white px-4 py-2.5">
            <div class="flex min-h-12 items-center justify-between">
                <a href="{{ route('petugas.tasks.index') }}" class="inline-flex h-11 w-[135px] items-center rounded-xl bg-white px-2" aria-label="Kembali ke Tugas">
                    <img src="{{ asset('image/pln_iconplus.png') }}" alt="PLN ICON PLUS" class="max-h-10 max-w-full object-contain">
                </a>
                <div class="flex items-center gap-2">
                    <button type="button" aria-label="Notifikasi" title="Notifikasi" class="relative inline-flex h-11 w-11 items-center justify-center rounded-2xl border border-slate-100 bg-white text-slate-600 shadow-sm">
                        <x-dashboard-icon name="bell" class="h-5 w-5" />
                    </button>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" aria-label="Keluar" title="Keluar" class="inline-flex h-11 w-11 items-center justify-center rounded-2xl border border-slate-200 bg-slate-100/80 text-slate-600 shadow-sm backdrop-blur hover:bg-slate-200">
                            <x-dashboard-icon name="logout" class="h-5 w-5" />
                        </button>
                    </form>
                </div>
            </div>
        </header>

        <main class="mobile-main flex-1 px-4 pb-32 pt-5">
            <div class="mx-auto w-full max-w-[440px] space-y-4">
                @if (session('status'))
                    <x-mobile.toast type="success">{{ session('status') }}</x-mobile.toast>
                @endif
                @if (session('warning'))
                    <x-mobile.toast type="warning">{{ session('warning') }}</x-mobile.toast>
                @endif
                @if (session('error'))
                    <x-mobile.toast type="error">{{ session('error') }}</x-mobile.toast>
                @endif

                @if ($errors->any())
                    <x-mobile.toast type="error" role="alert">
                        <ul class="list-inside list-disc space-y-0.5">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </x-mobile.toast>
                @endif

                @yield('content')
            </div>
        </main>

        <x-mobile.bottom-nav :active="$active ?? null" />
    </div>
</body>
</html>
