<x-layouts.app title="Rumah & akun" active="household.settings">
    <x-page-header title="Rumah & akun" subtitle="Kelola profil, rumah, anggota, dan pengaturan email" :back="route('dashboard')" />

    @if (session('status'))
        <div class="mb-4">@include('partials.status')</div>
    @endif

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2 lg:items-start">
        <div class="space-y-4">
            <section class="card-sand flex items-center gap-3">
                <span class="grid size-[52px] place-items-center rounded-full {{ collect($household['members'])->firstWhere('is_self', true)['warna'] ?? 'bg-olive-700' }} text-lg font-extrabold text-white">{{ mb_substr($user['nama'], 0, 1) }}</span>
                <div class="min-w-0 flex-1">
                    <p class="font-bold">{{ $user['nama'] }}</p>
                    <p class="text-xs text-muted">{{ $user['email'] }}</p>
                </div>
                <button type="button" data-open="edit-profile" class="grid size-10 place-items-center rounded-full bg-white hover:bg-sand-dark" aria-label="Ubah profil"><x-icon name="edit" class="size-4" /></button>
            </section>

            <dialog id="edit-profile" @if ($errors->profile->any()) data-auto-open @endif class="m-auto w-[min(420px,calc(100%-2rem))] rounded-[24px] bg-white p-6 shadow-xl">
                <div class="flex items-center justify-between gap-2">
                    <h2 class="text-lg font-extrabold">Ubah profil</h2>
                    <button type="button" data-close class="grid size-9 place-items-center rounded-full bg-sand hover:bg-sand-dark" aria-label="Tutup"><x-icon name="x" class="size-4" /></button>
                </div>
                <form method="POST" action="{{ route('profile.update') }}" class="mt-4 space-y-4">
                    @csrf
                    @method('PATCH')
                    <div>
                        <label for="profile-name" class="label">Nama tampilan</label>
                        <input id="profile-name" name="name" value="{{ $errors->profile->any() ? old('name') : $user['nama'] }}" maxlength="80" required class="input">
                        @error('name', 'profile') <p class="mt-1.5 text-xs font-medium text-danger">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex justify-end gap-2">
                        <button type="button" data-close class="btn-soft btn-sm">Batal</button>
                        <button class="btn-primary btn-sm">Simpan</button>
                    </div>
                </form>
            </dialog>

            <section class="card-sand">
                <div class="flex items-start justify-between">
                    <div>
                        <p class="stat-label">Rumah</p>
                        <p class="font-bold">{{ $household['nama'] }}</p>
                    </div>
                    <span @class(['badge', 'bg-ok-soft text-brand-dark' => $user['role'] === 'owner', 'bg-white text-muted' => $user['role'] !== 'owner'])>{{ $user['role'] === 'owner' ? 'Pemilik' : 'Anggota' }}</span>
                </div>
                @if ($user['role'] === 'owner' && $household['kode_undangan'])
                    <p class="stat-label mt-3">Kode undangan</p>
                    <div class="mt-1 flex items-center gap-2">
                        <p class="flex-1 text-2xl font-extrabold tracking-[.15em]">{{ $household['kode_undangan'] }}</p>
                        <button type="button" data-copy="{{ $household['kode_undangan'] }}" class="grid size-11 place-items-center rounded-full bg-white" aria-label="Salin kode"><x-icon name="copy" class="size-4" /></button>
                        <button type="button" class="grid size-11 place-items-center rounded-full bg-brand text-white" aria-label="Bagikan kode"
                                data-share-text="Gabung ke rumah {{ $household['nama'] }} di {{ config('app.name') }}. Kode undangan: {{ $household['kode_undangan'] }}"
                                data-share-url="{{ route('household.setup', ['kode' => $household['kode_undangan']]) }}"><x-icon name="share" class="size-4" /></button>
                    </div>
                    <p class="mt-2 h-4 text-xs font-medium text-olive-700" data-copy-status aria-live="polite"></p>
                @else
                    <p class="mt-3 text-xs text-muted">Kode undangan hanya bisa dilihat dan dibagikan oleh pemilik rumah.</p>
                @endif

                <div class="mt-3 border-t border-line pt-3">
                    <p class="stat-label">Kapasitas maksimal kulkas</p>
                    @if ($fridges)
                        <p class="mt-1 text-sm font-bold">{{ array_sum(array_column($fridges, 'capacity')) }} bahan <span class="text-xs font-normal text-muted">· total semua kulkas, atur per kulkas di bawah</span></p>
                    @elseif ($user['role'] === 'owner')
                        <form method="POST" action="{{ route('household.capacity') }}" class="mt-2 space-y-2">
                            @csrf
                            @method('PATCH')
                            <div class="pick flex flex-wrap gap-1.5" data-choice>
                                @foreach ($presets ?? [20 => 'Mini · 20', 50 => '1 Pintu · 50', 100 => '2 Pintu · 100', 150 => 'Besar · 150'] as $val => $label)
                                    <button type="button" data-capacity-preset="{{ $val }}" @class(['chip bg-white text-xs', 'is-active' => (int) old('fridge_capacity', $household['kapasitas']) === $val])>{{ $label }}</button>
                                @endforeach
                            </div>
                            <div class="flex items-center gap-2">
                                <input name="fridge_capacity" type="number" min="1" max="1000" step="1" inputmode="numeric"
                                       value="{{ old('fridge_capacity', $household['kapasitas']) }}" aria-label="Kapasitas kulkas"
                                       class="input h-10 flex-1 bg-white">
                                <button class="btn-primary btn-sm shrink-0">Simpan</button>
                            </div>
                            @error('fridge_capacity') <p class="text-xs font-medium text-danger">{{ $message }}</p> @enderror
                        </form>
                    @else
                        <p class="mt-1 text-sm font-bold">{{ $household['kapasitas'] }} bahan <span class="text-xs font-normal text-muted">· diatur oleh pemilik</span></p>
                    @endif
                </div>

                @if ($user['role'] !== 'owner')
                    <form method="POST" action="{{ route('household.leave') }}" class="mt-3" data-confirm="Keluar dari {{ $household['nama'] }}? Kamu tidak bisa melihat isi kulkasnya lagi sampai diundang ulang.">
                        @csrf
                        @method('DELETE')
                        <button class="text-sm font-semibold text-danger hover:underline">Keluar dari rumah ini</button>
                    </form>
                @endif
            </section>

            <section class="card">
                <h2 class="font-bold">Kulkas · {{ count($fridges) }}</h2>
                <p class="text-xs text-muted">Pisahkan bahan per kulkas, mis. Kulkas dapur dan Freezer.</p>
                @if ($fridges)
                    <ul class="mt-2 divide-y divide-line">
                        @foreach ($fridges as $fridge)
                            {{-- Di bawah xl kartunya sempit: nama sebaris penuh, form pemilik turun ke baris bawah. --}}
                            <li @class(['flex items-center gap-x-3 gap-y-2 py-2.5', 'flex-wrap xl:flex-nowrap' => $user['role'] === 'owner'])>
                                <x-icon name="fridge" class="size-4 shrink-0 text-olive-700" />
                                <span @class(['min-w-0 flex-1 text-sm font-bold wrap-break-word', 'basis-3/4 xl:basis-0' => $user['role'] === 'owner'])>{{ $fridge['name'] }}</span>
                                @if ($user['role'] === 'owner')
                                    <form method="POST" action="{{ route('household.fridges.update', $fridge['id']) }}" class="flex items-center gap-1.5">
                                        @csrf
                                        @method('PATCH')
                                        <input name="capacity" type="number" min="1" max="1000" step="1" inputmode="numeric" required value="{{ $fridge['capacity'] }}"
                                               aria-label="Kapasitas {{ $fridge['name'] }}" class="input h-9 w-20 px-2 text-center">
                                        <button class="btn-soft btn-sm">Simpan</button>
                                    </form>
                                @else
                                    <span class="shrink-0 text-xs text-muted">{{ $fridge['capacity'] }} bahan</span>
                                @endif
                                @if ($user['role'] === 'owner')
                                    <form method="POST" action="{{ route('household.fridges.destroy', $fridge['id']) }}" class="ml-auto xl:ml-0" data-confirm="Hapus {{ $fridge['name'] }}? Bahan di dalamnya tetap ada, hanya lokasinya dikosongkan.">
                                        @csrf
                                        @method('DELETE')
                                        <button class="rounded-full px-2 py-1 text-xs font-semibold text-danger hover:bg-danger-soft">Hapus</button>
                                    </form>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @error('capacity', 'fridge') <p class="mt-1.5 text-xs font-medium text-danger">{{ $message }}</p> @enderror
                @endif
                @if ($user['role'] === 'owner')
                    <form method="POST" action="{{ route('household.fridges.store') }}" class="mt-3 flex items-center gap-2">
                        @csrf
                        <input name="name" value="{{ $errors->profile->any() ? '' : old('name') }}" maxlength="40" required placeholder="Nama kulkas, mis. Freezer" aria-label="Nama kulkas baru" class="input h-10 min-w-0 flex-1">
                        <input name="capacity" type="number" min="1" max="1000" step="1" inputmode="numeric" required value="{{ $errors->fridge->any() ? 50 : old('capacity', 50) }}"
                               aria-label="Kapasitas kulkas baru" class="input h-10 w-20 px-2 text-center">
                        <button class="btn-primary btn-sm shrink-0">Tambah</button>
                    </form>
                    <p class="mt-1 text-xs text-muted">Angka = kapasitas maksimal (jumlah bahan).</p>
                    @error('name') <p class="mt-1.5 text-xs font-medium text-danger">{{ $message }}</p> @enderror
                    @error('capacity') <p class="mt-1.5 text-xs font-medium text-danger">{{ $message }}</p> @enderror
                @elseif (! $fridges)
                    <p class="mt-2 text-xs text-muted">Belum ada. Pemilik rumah bisa menambahkannya.</p>
                @endif
            </section>

            <section class="card">
                <h2 class="font-bold">Rumahmu · {{ count($myHouseholds) }}</h2>
                <ul class="mt-1 divide-y divide-line">
                    @foreach ($myHouseholds as $home)
                        <li class="flex items-center gap-3 py-2.5">
                            <x-icon name="home" class="size-4 text-olive-700" />
                            <span class="flex-1">
                                <span class="block text-sm font-bold">{{ $home['name'] }}</span>
                                <span class="text-[11px] text-muted">{{ $home['role'] === 'owner' ? 'Pemilik' : 'Anggota' }}</span>
                            </span>
                            @if ($home['id'] === $authHousehold['id'])
                                <span class="badge bg-ok-soft text-brand-dark">Aktif</span>
                            @else
                                <form method="POST" action="{{ route('household.switch', $home['id']) }}">
                                    @csrf
                                    <button class="btn-soft btn-sm">Pindah</button>
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
                <a href="{{ route('household.setup') }}" class="mt-2 inline-flex items-center gap-1 text-sm font-semibold text-brand"><x-icon name="plus" class="size-4" /> Buat atau gabung rumah lain</a>
            </section>
        </div>

        <div class="space-y-4">
            <section class="card">
                <h2 class="mb-1 font-bold">Anggota · {{ count($household['members']) }}</h2>
                <ul class="divide-y divide-line">
                    @foreach ($household['members'] as $m)
                        <li class="flex items-center gap-3 py-2.5">
                            <span class="grid size-8 place-items-center rounded-full {{ $m['warna'] }} text-[13px] font-extrabold text-white">{{ mb_substr($m['nama'], 0, 1) }}</span>
                            <span class="flex-1">
                                <span class="block text-sm font-bold">{{ $m['lengkap'] }}</span>
                                <span class="text-[11px] text-muted">Gabung {{ $m['joined_at'] }}</span>
                            </span>
                            <span @class(['badge', 'bg-ok-soft text-brand-dark' => $m['role'] === 'owner', 'bg-sand text-muted' => $m['role'] !== 'owner'])>{{ $m['role'] === 'owner' ? 'Pemilik' : 'Anggota' }}</span>
                            @if ($user['role'] === 'owner' && ! $m['is_self'])
                                <form method="POST" action="{{ route('household.members.destroy', $m['user_id']) }}" data-confirm="Keluarkan {{ $m['nama'] }} dari rumah ini?">
                                    @csrf
                                    @method('DELETE')
                                    <button class="rounded-full px-2 py-1 text-xs font-semibold text-danger hover:bg-danger-soft">Keluarkan</button>
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>

            <form method="POST" action="{{ route('profile.reminders') }}">
                @csrf
                @method('PATCH')
                <input type="hidden" name="email_reminders" value="0">
                <label class="card-sand flex cursor-pointer items-center gap-3">
                    <x-icon name="mail" class="size-5 text-olive-700" />
                    <span class="flex-1">
                        <span class="block text-sm font-bold">Pengingat email</span>
                        <span class="text-[11px] text-muted">Bahan hampir kedaluwarsa, tiap hari jam 17.00 WIB</span>
                    </span>
                    <input type="checkbox" name="email_reminders" value="1" @checked($emailReminders) data-autosubmit class="peer sr-only">
                    <span class="relative h-7 w-[46px] rounded-full bg-sand-dark transition peer-checked:bg-olive-700 peer-focus-visible:ring-2 peer-focus-visible:ring-olive-700 after:absolute after:top-[3px] after:left-[3px] after:size-[22px] after:rounded-full after:bg-white after:transition peer-checked:after:translate-x-[18px]"></span>
                </label>
            </form>

            <a href="{{ route('password.edit') }}" class="card-sand flex items-center gap-3 hover:bg-sand-dark">
                <x-icon name="lock" class="size-5 text-olive-700" />
                <span class="flex-1 text-sm font-bold">Ganti kata sandi</span>
                <x-icon name="chevron-right" class="size-4 text-muted" />
            </a>

            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button class="btn-danger w-full"><x-icon name="logout" class="size-4" /> Keluar akun</button>
            </form>
        </div>
    </div>
</x-layouts.app>
