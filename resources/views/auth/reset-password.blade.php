<x-layouts.guest title="Atur ulang kata sandi">
    <h2 class="text-2xl font-bold">Buat kata sandi baru</h2>
    <p class="mt-1 text-sm text-muted">Setelah diganti, semua perangkat yang masih masuk akan dikeluarkan.</p>

    <form method="POST" action="{{ route('password.update') }}" class="mt-6 space-y-4">
        @csrf
        <input type="hidden" name="token_hash" value="{{ $tokenHash }}">
        <div>
            <label class="label" for="password">Kata sandi baru</label>
            <input id="password" type="password" name="password" class="input" placeholder="Minimal 8 karakter" autocomplete="new-password" minlength="8" maxlength="72" required autofocus>
            @error('password') <p class="mt-1.5 text-xs font-medium text-danger">{{ $message }}</p> @enderror
        </div>
        <div>
            <label class="label" for="password_confirmation">Ulangi kata sandi baru</label>
            <input id="password_confirmation" type="password" name="password_confirmation" class="input" autocomplete="new-password" minlength="8" maxlength="72" required>
        </div>

        <button class="btn-primary w-full">Simpan kata sandi</button>
    </form>
</x-layouts.guest>
