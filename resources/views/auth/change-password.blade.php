<x-layouts.app title="Ganti kata sandi" active="household.settings">
    <x-page-header title="Ganti kata sandi" :back="route('household.settings')" />

    <form method="POST" action="{{ route('password.change') }}" class="card-sand max-w-md space-y-4">
        @csrf
        @method('PUT')
        <div>
            <div class="flex items-baseline justify-between">
                <label class="label" for="current_password">Kata sandi lama</label>
                <a href="{{ route('password.request') }}" class="text-xs font-semibold text-brand">Lupa?</a>
            </div>
            <input id="current_password" type="password" name="current_password" class="input" autocomplete="current-password" maxlength="72" required autofocus>
            @error('current_password') <p class="mt-1.5 text-xs font-medium text-danger">{{ $message }}</p> @enderror
        </div>
        <div>
            <label class="label" for="password">Kata sandi baru</label>
            <input id="password" type="password" name="password" class="input" placeholder="Minimal 8 karakter" autocomplete="new-password" minlength="8" maxlength="72" required>
            @error('password') <p class="mt-1.5 text-xs font-medium text-danger">{{ $message }}</p> @enderror
        </div>
        <div>
            <label class="label" for="password_confirmation">Ulangi kata sandi baru</label>
            <input id="password_confirmation" type="password" name="password_confirmation" class="input" autocomplete="new-password" minlength="8" maxlength="72" required>
        </div>

        <button class="btn-primary w-full">Simpan</button>
    </form>
</x-layouts.app>
