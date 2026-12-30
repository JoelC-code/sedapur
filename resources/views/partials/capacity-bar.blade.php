{{-- Kapasitas kulkas di "Simpan di" (sama dengan yang dicek saat simpan); tanpa pilihan = semua kulkas.
     Diperbarui oleh [data-capacity-select] di dynamic-ui.js. Butuh $fridges, $selectedFridge, $fridgeCapacities, $capacity. --}}
@php
    $shownCapacity = $fridgeCapacities[(int) $selectedFridge] ?? $capacity;
    $shownName = isset($fridgeCapacities[(int) $selectedFridge])
        ? collect($fridges)->firstWhere('id', (int) $selectedFridge)['name'] ?? 'kulkas'
        : 'semua kulkas';
@endphp
@if (! empty($shownCapacity))
    <p data-capacity-bar data-total='@json($capacity)' @class([
        'mb-2.5 flex flex-wrap items-center justify-between gap-2 rounded-2xl px-3.5 py-2.5 text-xs',
        'bg-danger-soft text-danger font-semibold' => $shownCapacity['remaining'] === 0,
        'bg-sand text-ink' => $shownCapacity['remaining'] > 0,
    ])>
        <span>Kapasitas <span data-capacity-name>{{ $shownName }}</span> terpakai <b data-capacity-used>{{ $shownCapacity['used'] }}/{{ $shownCapacity['max'] }}</b></span>
        <span data-capacity-note>{{ $shownCapacity['remaining'] === 0 ? 'Penuh — kurangi isi kulkas dulu' : 'Dapat dimasukkan maks. '.$shownCapacity['remaining'].' bahan' }}</span>
    </p>
@endif
