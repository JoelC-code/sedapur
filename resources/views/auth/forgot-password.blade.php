<x-layouts.guest title="Lupa kata sandi">
    <h2 class="text-2xl font-bold">Lupa kata sandi</h2>
    <p class="mt-1 text-sm text-muted">Masukkan email akunmu. Kami kirim link untuk membuat kata sandi baru.</p>

    <form method="POST" action="{{ route('password.email') }}" class="mt-6 space-y-4">
        @csrf
        @include('partials.status')
        <div>
            <label class="label" for="email">Email</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" class="input" placeholder="hans@contoh.com" autocomplete="email" required autofocus>
            @error('email') <p class="mt-1.5 text-xs font-medium text-danger">{{ $message }}</p> @enderror
        </div>

        <button class="btn-primary w-full">Kirim link</button>
    </form>

    <p class="mt-6 text-center text-sm text-muted">Sudah ingat? <a href="{{ route('login') }}" class="font-semibold text-brand">Masuk</a></p>
</x-layouts.guest>
