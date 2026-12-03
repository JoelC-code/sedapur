{{-- Isi daftar belanja. Dipakai halaman /belanja dan dimuat ulang oleh Realtime lewat /belanja/daftar. --}}
@php [$checked, $unchecked] = $items->partition(fn ($i) => $i['dicentang']); @endphp
@if ($items->isEmpty())
    <div class="card-sand mt-5 py-10 text-center">
        <span class="mx-auto grid size-12 place-items-center rounded-full bg-white text-olive-700"><x-icon name="cart" class="size-5" /></span>
        @if ($loadFailed)
            <p class="mt-2 font-bold">Daftar belanja belum bisa dimuat</p>
            <p class="text-sm text-muted">Koneksi ke server sedang bermasalah. Muat ulang halaman sebentar lagi.</p>
        @else
            <p class="mt-2 font-bold">Daftar belanja masih kosong</p>
            <p class="text-sm text-muted">Tambahkan barang yang perlu dibeli. Semua anggota rumah melihat daftar yang sama.</p>
        @endif
    </div>
@endif

@foreach ([
    ['heading' => 'Perlu dibeli', 'group' => $unchecked, 'key' => 'unchecked', 'clearLabel' => 'Hapus semua yang perlu dibeli', 'confirm' => 'Hapus semua item di daftar perlu dibeli?'],
    ['heading' => 'Sudah dibeli', 'group' => $checked, 'key' => 'checked', 'clearLabel' => 'Bersihkan yang sudah dibeli', 'confirm' => 'Hapus semua item yang sudah dibeli?'],
] as $section)
    @continue($section['group']->isEmpty())
    <p class="stat-label mt-5 mb-2">{{ $section['heading'] }} · {{ $section['group']->count() }}</p>
    <ul class="space-y-2">
        @foreach ($section['group'] as $item)
            <li data-item-id="{{ $item['id'] }}" @class(['flex items-center gap-2 rounded-2xl bg-sand py-1.5 pr-2 pl-2', 'opacity-60' => $item['dicentang']])>
                <form method="POST" action="{{ route('shopping.update', $item['id']) }}" class="flex min-w-0 flex-1">
                    @csrf @method('PATCH')
                    <input type="hidden" name="is_checked" value="{{ $item['dicentang'] ? 0 : 1 }}">
                    {{-- Seluruh baris item (kotak centang + nama + jumlah) menjadi satu tombol checkbox aksesibel. --}}
                    <button role="checkbox" aria-checked="{{ $item['dicentang'] ? 'true' : 'false' }}"
                            class="flex min-h-10 min-w-0 flex-1 items-center gap-3 rounded-xl px-1.5 text-left"
                            aria-label="{{ $item['dicentang'] ? 'Batalkan centang' : 'Tandai sudah dibeli' }}: {{ $item['nama'] }} ({{ $item['jumlah'] }} {{ $item['satuan'] }})">
                        <span aria-hidden="true" @class(['grid size-6 shrink-0 place-items-center rounded-lg border-2 border-olive-700', 'bg-olive-700 text-white' => $item['dicentang'], 'bg-white' => ! $item['dicentang']])>
                            @if ($item['dicentang']) <x-icon name="check" class="size-4" /> @endif
                        </span>
                        <span @class(['min-w-0 flex-1 truncate text-[15px] font-semibold', 'line-through' => $item['dicentang']])>{{ $item['nama'] }}</span>
                        <span class="shrink-0 text-xs text-muted">{{ $item['jumlah'] }} {{ $item['satuan'] }}</span>
                    </button>
                </form>
                <form method="POST" action="{{ route('shopping.destroy', $item['id']) }}" class="flex">
                    @csrf @method('DELETE')
                    <button class="grid size-9 place-items-center rounded-full text-muted hover:bg-sand-dark hover:text-danger" aria-label="Hapus {{ $item['nama'] }}"><x-icon name="trash" class="size-4" /></button>
                </form>
            </li>
        @endforeach
    </ul>
    <form method="POST" action="{{ route('shopping.clear') }}" class="mt-2.5 flex justify-end" data-confirm="{{ $section['confirm'] }}">
        @csrf @method('DELETE')
        <input type="hidden" name="group" value="{{ $section['key'] }}">
        <button class="btn-danger btn-sm w-full sm:w-auto">
            <x-icon name="trash" class="size-3.5" /> {{ $section['clearLabel'] }}
        </button>
    </form>
@endforeach
