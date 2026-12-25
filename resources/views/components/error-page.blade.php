@props(['title', 'message', 'icon' => 'alert', 'back' => null])
{{-- Halaman error satu layar penuh. Tidak memakai data user, jadi aman tampil saat login atau database bermasalah. --}}
<!DOCTYPE html>
<html lang="id">
<head>
    @include('partials.head', ['title' => $title])
</head>
<body class="grid min-h-dvh place-items-center bg-sand p-6">
    <main class="w-full max-w-[400px] rounded-3xl border border-line bg-white px-6 py-8 text-center">
        <span class="mx-auto grid size-16 place-items-center rounded-full bg-olive-100 text-olive-700" aria-hidden="true">
            <x-icon :name="$icon" class="size-7" />
        </span>
        <h1 class="mt-5 text-[22px] leading-tight font-extrabold">{{ $title }}</h1>
        <p class="mt-2.5 text-sm leading-relaxed text-muted">{{ $message }}</p>
        <div class="mt-6 flex flex-col gap-2.5">
            @if ($back)
                <a href="{{ url()->previous(route('dashboard')) }}" class="btn-primary">{{ $back }}</a>
                <a href="{{ route('dashboard') }}" class="btn-ghost">Ke Beranda</a>
            @else
                <a href="{{ route('dashboard') }}" class="btn-primary">Ke Beranda</a>
            @endif
        </div>
    </main>
</body>
</html>
