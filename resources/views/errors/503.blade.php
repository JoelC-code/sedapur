@php
    // Pesan dari abort(503, '...') lebih jelas daripada pesan umum; teks bawaan Laravel tidak ditampilkan.
    $detail = $exception->getMessage();
@endphp
<x-error-page title="Belum bisa dimuat" :message="in_array($detail, ['', 'Service Unavailable'], true) ? 'Sedapur sedang tidak bisa dibuka. Tunggu sebentar, lalu coba lagi.' : $detail" icon="refresh" back="Kembali" />
