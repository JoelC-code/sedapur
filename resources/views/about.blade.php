<x-layouts.guest title="Tentang">
    <h2 class="text-2xl font-bold">Tentang {{ config('app.name') }}</h2>
    <p class="mt-1 text-sm text-muted">Satu kulkas untuk seisi rumah atau kos, supaya makanan habis sebelum kedaluwarsa.</p>

    <p class="mt-6 text-sm">
        Di kulkas bersama, makanan sering basi sebelum dimakan: tidak ada yang tahu isinya, barang yang sama dibeli lagi,
        dan tidak ada yang tahu berapa uang yang terbuang. {{ config('app.name') }} menyimpan satu daftar kulkas untuk semua penghuni, tersinkron langsung.
    </p>

    <ul class="mt-6 space-y-3 text-sm">
        <li><span class="font-semibold">Scan struk & foto kulkas.</span> Gemini membaca foto dan mengisi daftar, kamu tinggal cek sebelum disimpan.</li>
        <li><span class="font-semibold">Pengingat kedaluwarsa.</span> Lihat yang hampir habis masanya dan terima email pengingat harian.</li>
        <li><span class="font-semibold">Resep & menu 7 hari.</span> Resep rumahan yang memakai bahan paling dekat kedaluwarsa lebih dulu.</li>
        <li><span class="font-semibold">Daftar belanja bersama.</span> Bahan yang kurang dari resep masuk otomatis, semua penghuni bisa mencentang.</li>
        <li><span class="font-semibold">Laporan makanan terbuang.</span> Berapa rupiah yang terbuang setiap bulan, plus ringkasan dan tips dari AI.</li>
    </ul>

    <div class="mt-8 flex gap-3">
        <a href="{{ route('register') }}" class="btn-primary flex-1 text-center">Daftar</a>
        <a href="{{ route('login') }}" class="flex-1 rounded-full border border-olive-200 px-4 py-2.5 text-center text-sm font-semibold text-brand">Masuk</a>
    </div>
</x-layouts.guest>
