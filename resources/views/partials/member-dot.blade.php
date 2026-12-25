@php
    // Warna sama dengan avatar anggota di header. once(): cache ada di database, jadi cukup dibaca sekali per halaman.
    $colors = once(fn () => array_column(\App\Support\HouseholdMembers::forCurrentHousehold(), 'warna', 'nama'));
@endphp
<span class="grid size-6 shrink-0 place-items-center rounded-full {{ $colors[$name] ?? 'bg-muted' }} text-[10px] font-bold text-white">{{ mb_substr($name, 0, 1) }}</span>
