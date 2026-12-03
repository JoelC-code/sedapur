@php
    use App\Support\DemoData as D;

    $range = $weekStart->translatedFormat('j M').' – '.$weekEnd->translatedFormat('j M Y');
    $day = $plan ? ($plan['days'][$dayIndex] ?? $plan['days'][0]) : null;
    $weekParam = $weekStart->toDateString();
@endphp
<x-layouts.app title="Menu mingguan" active="menu.index">
    <x-page-header title="Menu & resep" subtitle="Menu dibuat Gemini dari isi kulkas, mendahulukan bahan yang paling cepat kedaluwarsa" class="hidden lg:flex">
        <div class="seg w-72">
            <a href="{{ route('menu.index') }}" class="is-active">Menu mingguan</a>
            <a href="{{ route('recipes.index') }}">Resep</a>
        </div>
    </x-page-header>

    <div class="seg mb-4 lg:hidden">
        <a href="{{ route('menu.index') }}" class="is-active">Menu mingguan</a>
        <a href="{{ route('recipes.index') }}">Resep</a>
    </div>

    @if (session('status'))
        <div class="mb-4">@include('partials.status')</div>
    @endif

    @if ($errors->any())
        <p role="alert" class="mb-4 rounded-2xl bg-danger-soft px-4 py-3 text-sm font-semibold text-danger">{{ $errors->first() }}</p>
    @endif

    @if ($loadFailed)
        <p role="alert" class="mb-4 rounded-2xl bg-warn-soft px-4 py-3 text-sm font-semibold text-warn">Menu mingguan belum bisa dimuat sekarang. Muat ulang halaman sebentar lagi.</p>
    @endif

    <div class="flex flex-wrap items-center gap-3">
        <div class="min-w-0 flex-1">
            <div class="flex items-center gap-2">
                <a href="{{ route('menu.index', ['minggu' => $prevWeek]) }}" class="grid size-8 place-items-center rounded-full bg-sand hover:bg-sand-dark" aria-label="Minggu sebelumnya">
                    <x-icon name="chevron-left" class="size-4" />
                </a>
                <h2 class="text-lg font-extrabold lg:text-2xl">{{ $range }}</h2>
                <a href="{{ route('menu.index', ['minggu' => $nextWeek]) }}" class="grid size-8 place-items-center rounded-full bg-sand hover:bg-sand-dark" aria-label="Minggu berikutnya">
                    <x-icon name="chevron-right" class="size-4" />
                </a>
            </div>
            @if ($plan)
                <p class="mt-1 flex flex-wrap items-center gap-2 text-xs text-muted">
                    <span class="badge bg-ai-soft text-ai">✦ AI</span>
                    <span>{{ $plan['dibuat_label'] }} · rata-rata {{ D::number($plan['rata_kalori']) }} kkal/hari</span>
                </p>
            @else
                <p class="mt-1 text-xs text-muted">Belum ada jadwal makan untuk minggu ini.</p>
            @endif
        </div>

        @if ($plan)
            @if ($plan['expiring_count'] > 0)
                <p class="hidden items-center gap-2 rounded-full bg-olive-100 px-3 py-2 text-xs lg:flex">
                    <x-icon name="clock" class="size-3.5 text-olive-700" />
                    Mendahulukan {{ $plan['expiring_count'] }} bahan hampir kedaluwarsa
                </p>
            @endif

            <div class="hidden items-center gap-2 lg:flex">
                <form method="POST" action="{{ route('menu.shopping') }}">
                    @csrf
                    <input type="hidden" name="week_start" value="{{ $weekParam }}">
                    <button class="btn-soft btn-sm" data-loading-label="Menyinkronkan…">
                        <x-icon name="cart" class="size-4" /> Sinkron belanja
                    </button>
                </form>

                <form method="POST" action="{{ route('menu.generate') }}">
                    @csrf
                    <input type="hidden" name="week_start" value="{{ $weekParam }}">
                    <button class="btn-primary btn-sm" data-loading-label="Menyusun menu…" @disabled($fridgeCount === 0)>
                        <x-icon name="sparkles" class="size-4" /> Buat ulang dengan AI
                    </button>
                </form>
            </div>
        @endif
    </div>

    @if (! $plan)
        <section class="card-sand mt-6 p-6 text-center lg:p-10">
            <span class="mx-auto grid size-12 place-items-center rounded-2xl bg-white text-ai shadow-sm">
                <x-icon name="sparkles" class="size-6" />
            </span>
            <h3 class="mt-4 text-lg font-extrabold">Susun menu 7 hari dari isi kulkasmu</h3>
            <p class="mx-auto mt-1.5 max-w-lg text-sm text-muted">
                Gemini akan membuat jadwal makan pagi, siang, dan malam selama seminggu dengan mendahulukan bahan yang hampir kedaluwarsa. Bahan resep yang belum ada di kulkas otomatis masuk ke Daftar Belanja.
            </p>

            @if ($fridgeCount > 0)
                <p class="mt-3 text-xs font-semibold text-olive-700">
                    {{ $fridgeCount }} bahan tersedia di kulkas{{ $expiringCount > 0 ? " · {$expiringCount} bahan segera kedaluwarsa" : '' }}
                </p>
                <form method="POST" action="{{ route('menu.generate') }}" class="mt-5 inline-block">
                    @csrf
                    <input type="hidden" name="week_start" value="{{ $weekParam }}">
                    <button class="btn-primary" data-loading-label="Menyusun menu 7 hari…">
                        <x-icon name="sparkles" class="size-4" /> Buat menu minggu ini dengan AI
                    </button>
                </form>
            @else
                <p class="mt-3 text-xs font-semibold text-warn">Isi kulkas masih kosong — tambahkan minimal 1 bahan terlebih dahulu.</p>
                <div class="mt-5">
                    <a href="{{ route('fridge.index') }}" class="btn-soft inline-flex">Buka kulkas</a>
                </div>
            @endif
        </section>
    @else
        {{-- HP: strip hari + kartu menu --}}
        <div class="lg:hidden">
            <div class="mt-4 flex gap-1.5">
                @foreach ($plan['days'] as $i => $d)
                    <a href="{{ route('menu.index', ['minggu' => $weekParam, 'hari' => $i]) }}"
                       @class(['flex flex-1 flex-col items-center gap-0.5 rounded-[14px] py-2 text-[11px] font-semibold', 'bg-ink text-white/70' => $i === $dayIndex, 'bg-sand text-muted' => $i !== $dayIndex])>
                        {{ $d['date']->translatedFormat('D') }}
                        <b @class(['text-base', 'text-white' => $i === $dayIndex, 'text-ink' => $i !== $dayIndex])>{{ $d['date']->format('j') }}</b>
                    </a>
                @endforeach
            </div>

            @if ($plan['expiring_count'] > 0)
                <p class="mt-4 flex items-center gap-2 rounded-2xl bg-olive-100 px-3 py-2.5 text-xs">
                    <x-icon name="clock" class="size-3.5 text-olive-700" />
                    Mendahulukan {{ $plan['expiring_count'] }} bahan yang hampir kedaluwarsa
                </p>
            @endif

            <div class="mt-3 space-y-2.5">
                @foreach ($day['meals'] as $waktu => $meal)
                    <a href="{{ $meal['recipe_id'] ? route('recipes.show', $meal['recipe_id']) : route('recipes.index') }}" class="flex items-center gap-3 rounded-[18px] bg-sand p-3.5 hover:bg-sand-dark">
                        <span class="min-w-0 flex-1">
                            <span class="stat-label">{{ $waktu }} · {{ $meal['kalori'] }} kkal</span>
                            <span class="block truncate text-[15px] font-bold">{{ $meal['nama'] }}</span>
                            @if (! empty($meal['prioritas']))
                                <span class="mt-1.5 flex flex-wrap gap-1.5 text-[11px] font-semibold">
                                    @foreach ($meal['prioritas'] as $bahanPrioritas)
                                        <span class="rounded-full bg-warn-soft px-2 py-0.5 text-warn">{{ $bahanPrioritas }}</span>
                                    @endforeach
                                </span>
                            @endif
                        </span>
                        <x-icon name="chevron-right" class="size-4 text-muted" />
                    </a>
                @endforeach
            </div>

            <div class="mt-4 space-y-2">
                <form method="POST" action="{{ route('menu.shopping') }}">
                    @csrf
                    <input type="hidden" name="week_start" value="{{ $weekParam }}">
                    <button class="btn-soft w-full" data-loading-label="Menyinkronkan…">
                        <x-icon name="cart" class="size-4" /> Sinkronkan bahan kurang ke belanja
                    </button>
                </form>

                <form method="POST" action="{{ route('menu.generate') }}">
                    @csrf
                    <input type="hidden" name="week_start" value="{{ $weekParam }}">
                    <button class="btn-primary w-full" data-loading-label="Menyusun menu…" @disabled($fridgeCount === 0)>
                        <x-icon name="sparkles" class="size-4" /> Buat ulang menu dengan AI
                    </button>
                </form>
            </div>
        </div>

        {{-- Desktop: kalender 7 hari × pagi/siang/malam --}}
        <div class="mt-6 hidden grid-cols-[72px_repeat(7,minmax(0,1fr))] gap-2 lg:grid">
            <span></span>
            @foreach ($plan['days'] as $d)
                <div @class(['rounded-xl py-2 text-center text-xs font-semibold', 'bg-ink text-white/70' => $d['is_today'], 'bg-sand text-muted' => ! $d['is_today']])>
                    {{ $d['date']->translatedFormat('D') }}
                    <b @class(['block text-lg', 'text-white' => $d['is_today'], 'text-ink' => ! $d['is_today']])>{{ $d['date']->format('j') }}</b>
                </div>
            @endforeach

            @foreach (['pagi', 'siang', 'malam'] as $waktu)
                <span class="stat-label flex items-center">{{ $waktu }}</span>
                @foreach ($plan['days'] as $d)
                    @php $meal = $d['meals'][$waktu]; @endphp
                    <a href="{{ $meal['recipe_id'] ? route('recipes.show', $meal['recipe_id']) : route('recipes.index') }}"
                       @class(['flex min-h-[132px] flex-col gap-1 rounded-[14px] p-3 transition hover:brightness-95', 'bg-olive-100 shadow-[inset_0_0_0_2px_var(--color-olive-200)]' => $d['is_today'], 'bg-sand' => ! $d['is_today']])>
                        <b class="text-[13px] leading-tight">{{ $meal['nama'] }}</b>
                        <span class="text-[11px] text-muted">{{ $meal['kalori'] }} kkal</span>
                        @if (! empty($meal['prioritas']))
                            <span class="mt-auto flex flex-wrap gap-1 text-[10px] font-semibold text-warn">
                                @foreach ($meal['prioritas'] as $bahanPrioritas)
                                    <span>{{ $bahanPrioritas }}</span>
                                @endforeach
                            </span>
                        @endif
                    </a>
                @endforeach
            @endforeach
        </div>
    @endif
</x-layouts.app>
