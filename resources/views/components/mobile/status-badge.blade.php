@props(['status', 'label' => null])

@php
    $statuses = [
        'UNASSIGNED' => ['Belum Ditugaskan', 'bg-slate-100 text-slate-700'],
        'ASSIGNED' => ['Ditugaskan', 'bg-sky-100 text-sky-800'],
        'ON_PROGRESS' => ['Diproses', 'bg-orange-100 text-orange-800'],
        'DONE' => ['Selesai', 'bg-emerald-100 text-emerald-800'],
        'KENDALA' => ['Kendala', 'bg-orange-100 text-orange-800'],
        'CLOSE_ICRM' => ['Close ICRM', 'bg-sky-100 text-sky-800'],
        'PENDING_QC' => ['Menunggu QC', 'bg-sky-100 text-sky-800'],
        'PENDING' => ['Menunggu', 'bg-amber-100 text-amber-800'],
        'PASSED' => ['Lulus QC', 'bg-emerald-100 text-emerald-800'],
        'REJECTED' => ['Ditolak QC', 'bg-red-100 text-red-800'],
        'BAST_ISSUED' => ['BAST Terbit', 'bg-emerald-100 text-emerald-800'],
        'BAST_VOID' => ['BAST Dibatalkan', 'bg-red-100 text-red-800'],
        'PAID' => ['Lunas', 'bg-emerald-100 text-emerald-800'],
    ];
    [$statusLabel, $statusClass] = $statuses[$status] ?? [str_replace('_', ' ', $status), 'bg-slate-100 text-slate-700'];
@endphp

<span {{ $attributes->merge(['class' => 'inline-flex max-w-full items-center rounded-full px-3 py-1 text-[10px] font-extrabold leading-4 ' . $statusClass]) }}>
    {{ $label ?? $statusLabel }}
</span>
