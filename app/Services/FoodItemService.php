<?php

namespace App\Services;

use Illuminate\Support\Carbon;

/**
 * Isi kulkas (public.food_items), selalu lewat Data API dengan access token user.
 *
 * RLS food_items memastikan user hanya bisa membaca dan mengubah bahan di rumah yang ia ikuti;
 * filter household_id di sini hanya memilih rumah aktif, bukan pengaman.
 */
class FoodItemService
{
    private const COLUMNS = 'id,name,category,quantity,initial_quantity,unit,weight_grams,price,purchased_at,expires_at,input_source,status,added_by,fridge_id';

    /** Sama dengan constraint food_items_unit_check di database. */
    public const UNITS = ['g', 'kg', 'ml', 'l', 'butir', 'buah', 'ikat', 'bungkus', 'botol', 'kaleng', 'kotak'];

    /** Satuan takaran: pemakaian sebagian lewat pecahan (¼, ½, ¾). Satuan lain dipakai per 1 buah/butir. */
    public const MEASURED_UNITS = ['g', 'kg', 'ml', 'l'];

    /**
     * Perkiraan umur simpan di kulkas (hari) per kategori, untuk mengisi tanggal kedaluwarsa awal
     * di form. Sengaja konservatif; user tetap bisa mengubahnya sesuai kemasan.
     */
    public const SHELF_DAYS = [
        'sayur' => 5, 'buah' => 7, 'daging' => 2, 'ikan' => 2, 'susu_telur' => 7,
        'bumbu' => 30, 'kemasan' => 90, 'lainnya' => 3,
    ];

    /**
     * Arti tiap kategori untuk prompt Gemini (scan struk dan scan kulkas). Kategori menentukan umur simpan
     * awal di atas, jadi barang awet (sosis, sarden kaleng) tidak boleh masuk daging/ikan, dan roti atau
     * sisa masakan tidak boleh masuk kemasan.
     */
    public const CATEGORY_GUIDE = [
        'sayur' => 'fresh vegetables, leafy greens, tomatoes, fresh chilli, fresh herbs',
        'buah' => 'fresh fruit',
        'daging' => 'raw meat and poultry, fresh or frozen (sausage and nugget are kemasan)',
        'ikan' => 'raw fish and seafood, fresh or frozen (canned fish is kemasan)',
        'susu_telur' => 'eggs, milk (fresh or UHT), yogurt, cheese, butter',
        'bumbu' => 'sauces, kecap, bottled sambal, mayonnaise, cooking oil, salt, sugar, dry spices, shallots, garlic, ginger',
        'kemasan' => 'shelf-stable or processed packaged food: instant noodles, snacks, rice, flour, canned food, sausage, nugget, ice cream, packaged drinks other than milk',
        'lainnya' => 'bread and cake, tofu, tempeh, cooked food and leftovers, anything else',
    ];

    /** CATEGORY_GUIDE sebagai daftar baris untuk disisipkan ke prompt. */
    public static function categoryGuide(): string
    {
        return collect(self::CATEGORY_GUIDE)
            ->map(fn (string $meaning, string $key): string => "   - {$key}: {$meaning}")
            ->implode("\n");
    }

    private const SOURCES = ['manual' => 'Input manual', 'scan_struk' => 'Scan struk', 'scan_kulkas' => 'Scan kulkas'];

    public function __construct(private SupabaseService $supabase) {}

    /**
     * Ringkasan kapasitas kulkas rumah saat ini (1 bahan berstatus tersedia = 1 slot).
     * Rumah yang punya kulkas: kapasitas satu kulkas bila $fridgeId diisi, selain itu jumlah kapasitas
     * semua kulkasnya. Rumah tanpa kulkas memakai households.fridge_capacity.
     *
     * @return array{used: int, capacity: int, remaining: int}
     */
    public function capacitySummary(string $accessToken, int $householdId, ?int $fallbackCapacity = null, ?int $fridgeId = null): array
    {
        $rows = $this->supabase->select($accessToken, 'households', [
            'select' => 'fridge_capacity,food_items(status,fridge_id),fridges(id,capacity)',
            'id' => "eq.{$householdId}",
        ]);

        $defaultCap = max(1, $fallbackCapacity ?? HouseholdService::DEFAULT_CAPACITY);

        if (! isset($rows[0]) || ! is_array($rows[0])) {
            return ['used' => 0, 'capacity' => $defaultCap, 'remaining' => $defaultCap];
        }

        $capacity = isset($rows[0]['fridge_capacity']) && is_numeric($rows[0]['fridge_capacity'])
            ? max(1, (int) $rows[0]['fridge_capacity'])
            : $defaultCap;

        $fridgeCapacities = [];
        foreach (is_array($rows[0]['fridges'] ?? null) ? $rows[0]['fridges'] : [] as $fridge) {
            if (is_array($fridge) && is_numeric($fridge['id'] ?? null) && is_numeric($fridge['capacity'] ?? null)) {
                $fridgeCapacities[(int) $fridge['id']] = max(1, (int) $fridge['capacity']);
            }
        }

        $isOneFridge = $fridgeId !== null && isset($fridgeCapacities[$fridgeId]);
        if ($isOneFridge) {
            $capacity = $fridgeCapacities[$fridgeId];
        } elseif ($fridgeCapacities !== []) {
            $capacity = array_sum($fridgeCapacities);
        }

        $foodItems = is_array($rows[0]['food_items'] ?? null) ? $rows[0]['food_items'] : [];
        $used = count(array_filter(
            $foodItems,
            fn (mixed $item): bool => is_array($item) && ($item['status'] ?? '') === 'tersedia'
                && (! $isOneFridge || (int) ($item['fridge_id'] ?? 0) === $fridgeId),
        ));

        return [
            'used' => $used,
            'capacity' => $capacity,
            'remaining' => max(0, $capacity - $used),
        ];
    }

    /**
     * Kapasitas tiap kulkas rumah dalam satu request, untuk bar kapasitas yang mengikuti pilihan "Simpan di".
     *
     * @return array<int, array{used: int, max: int, remaining: int}>
     */
    public function fridgeCapacities(string $accessToken, int $householdId): array
    {
        $rows = $this->supabase->select($accessToken, 'households', [
            'select' => 'food_items(status,fridge_id),fridges(id,capacity)',
            'id' => "eq.{$householdId}",
        ]);

        $used = [];
        foreach ($rows[0]['food_items'] ?? [] as $item) {
            if (($item['status'] ?? '') === 'tersedia' && isset($item['fridge_id'])) {
                $used[(int) $item['fridge_id']] = ($used[(int) $item['fridge_id']] ?? 0) + 1;
            }
        }

        $capacities = [];
        foreach ($rows[0]['fridges'] ?? [] as $fridge) {
            $max = max(1, (int) ($fridge['capacity'] ?? 1));
            $count = $used[(int) $fridge['id']] ?? 0;
            $capacities[(int) $fridge['id']] = ['used' => $count, 'max' => $max, 'remaining' => max(0, $max - $count)];
        }

        return $capacities;
    }

    /**
     * Bahan di kulkas rumah, paling cepat kedaluwarsa dulu.
     *
     * @param  array<string, string>  $memberNames  user_id => nama, untuk kolom "ditambah oleh"
     * @return list<array<string, mixed>>
     */
    public function list(string $accessToken, int $householdId, string $status, ?string $category, ?string $search, array $memberNames, ?int $fridgeId = null): array
    {
        // Karakter yang punya arti di sintaks filter PostgREST dibuang dari kata pencarian.
        $search = trim(str_replace(['*', '%', ',', '(', ')', '"'], '', (string) $search));

        $rows = $this->supabase->select($accessToken, 'food_items', array_filter([
            'select' => self::COLUMNS,
            'household_id' => "eq.{$householdId}",
            'status' => "eq.{$status}",
            'category' => $category !== null ? "eq.{$category}" : null,
            'fridge_id' => $fridgeId !== null ? "eq.{$fridgeId}" : null,
            'name' => $search !== '' ? "ilike.*{$search}*" : null,
            'order' => 'expires_at.asc.nullslast,name.asc',
        ]));

        return array_map(fn (array $row): array => $this->toViewItem($row, $memberNames), $rows);
    }

    /**
     * @param  array<string, string>  $memberNames
     * @return array<string, mixed>|null null bila tidak ada atau bukan milik rumah user (RLS)
     */
    public function find(string $accessToken, int $householdId, int $id, array $memberNames): ?array
    {
        $rows = $this->supabase->select($accessToken, 'food_items', [
            'select' => self::COLUMNS,
            'id' => "eq.{$id}",
            'household_id' => "eq.{$householdId}",
        ]);

        return isset($rows[0]) ? $this->toViewItem($rows[0], $memberNames) : null;
    }

    /**
     * Tambah bahan. added_by diisi database dari auth.uid(), initial_quantity oleh trigger.
     *
     * @param  array{name: string, category: string, quantity: float|int|string, unit: string, weight_grams?: mixed, price?: mixed, purchased_at?: mixed, expires_at: string}  $values
     * @return int id baris baru, atau baris batch identik yang jumlahnya ditambah
     */
    public function create(string $accessToken, int $householdId, array $values): int
    {
        return $this->addMany($accessToken, $householdId, [[...$values, 'input_source' => 'manual']])[0] ?? 0;
    }

    /**
     * Simpan beberapa bahan lewat RPC add_food_items dalam satu transaksi (semua atau tidak sama sekali).
     * Bahan yang nama, satuan, kulkas dan tanggal kedaluwarsanya sama dengan baris "tersedia" ditambahkan
     * ke baris itu, bukan menjadi baris baru.
     *
     * @param  list<array<string, mixed>>  $items  kolom food_items; household_id diambil dari parameter
     * @return list<int> id per bahan, urut sesuai $items
     */
    public function addMany(string $accessToken, int $householdId, array $items): array
    {
        $ids = $this->supabase->rpc($accessToken, 'add_food_items', [
            'p_household_id' => $householdId,
            'p_items' => $items,
        ]);

        return array_map('intval', is_array($ids) ? $ids : []);
    }

    /**
     * Ubah data bahan yang masih tersedia. Jumlah awal (initial_quantity) disesuaikan trigger bila jumlahnya dikoreksi.
     *
     * @param  array<string, mixed>  $values  kolom dari UpdateFoodItemRequest::changes()
     * @return bool false bila bahan sudah diproses, tidak ditemukan, atau RLS menolak
     */
    public function update(string $accessToken, int $householdId, int $id, array $values): bool
    {
        return $this->supabase->update($accessToken, 'food_items', [
            'id' => "eq.{$id}",
            'household_id' => "eq.{$householdId}",
            'status' => 'eq.tersedia',
        ], $values) > 0;
    }

    /**
     * Pakai sebagian bahan lewat RPC use_food_item (atomik di database).
     *
     * @return array{id: int, quantity: float|int, status: string}|null null bila tidak ada baris yang berubah
     */
    public function use(string $accessToken, int $id, float $amount): ?array
    {
        $rows = $this->supabase->rpc($accessToken, 'use_food_item', ['p_item_id' => $id, 'p_amount' => $amount]);

        return is_array($rows[0] ?? null) ? $rows[0] : null;
    }

    /**
     * Tandai bahan dimasak/dibuang. Trigger mengisi status_changed_at dan status_changed_by.
     * Hanya bahan yang masih tersedia, supaya tombol anggota kedua tidak menimpa status dari anggota pertama.
     *
     * @return bool false bila bahan sudah diproses, tidak ditemukan, atau RLS menolak
     */
    public function setStatus(string $accessToken, int $householdId, int $id, string $status): bool
    {
        return $this->supabase->update($accessToken, 'food_items', [
            'id' => "eq.{$id}",
            'household_id' => "eq.{$householdId}",
            'status' => 'eq.tersedia',
        ], ['status' => $status]) > 0;
    }

    /**
     * Bentuk data yang sudah dipakai view kulkas (sama dengan DemoData::foodItems()).
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $memberNames
     * @return array<string, mixed>
     */
    private function toViewItem(array $row, array $memberNames): array
    {
        $expiresAt = $row['expires_at'] ? Carbon::parse($row['expires_at'], 'Asia/Jakarta') : null;
        $quantity = (float) $row['quantity'];
        $initial = max((float) ($row['initial_quantity'] ?? $quantity), $quantity);
        // weight_grams adalah berat saat bahan ditambahkan dan tidak ikut berkurang saat dipakai.
        $initialWeight = $row['weight_grams'] !== null ? (float) $row['weight_grams'] : null;

        return [
            'id' => (int) $row['id'],
            'nama' => $row['name'],
            'kategori' => $row['category'],
            'jumlah' => str_replace('.', ',', (string) $quantity),
            'jumlah_angka' => $quantity,
            'jumlah_awal_angka' => $initial,
            'sisa_persen' => (int) round($quantity / $initial * 100),
            'pakai' => $this->useOptions($row['unit'], $quantity, $initial),
            'slider' => $this->useSlider($row['unit'], $quantity, $initial, $initialWeight),
            'satuan' => $row['unit'],
            'berat_gram' => $initialWeight !== null ? $initialWeight * $quantity / $initial : null,
            'berat_awal_gram' => $initialWeight,
            'harga' => $row['price'] !== null ? (int) $row['price'] : null,
            'ditambah_oleh' => $memberNames[$row['added_by'] ?? ''] ?? 'Mantan anggota',
            'tgl_beli' => $row['purchased_at'] ? Carbon::parse($row['purchased_at']) : null,
            'tgl_kedaluwarsa' => $expiresAt,
            'sisa_hari' => $expiresAt ? (int) Carbon::today('Asia/Jakarta')->diffInDays($expiresAt, false) : null,
            'sumber' => self::SOURCES[$row['input_source']] ?? 'Input manual',
            'status' => $row['status'],
            'fridge_id' => isset($row['fridge_id']) ? (int) $row['fridge_id'] : null,
        ];
    }

    /**
     * Tombol "pakai": pecahan dari jumlah awal untuk satuan takaran (¼ kotak susu = 250 ml dari 1000 ml),
     * atau 1 untuk satuan hitungan (1 butir telur). Pilihan yang menghabiskan sisa digantikan tombol "Habis".
     * Pecahan yang hasilnya tidak bulat (¼ dari 330 ml = 82,5 ml) tidak dijadikan tombol; pakai slider.
     *
     * @return list<array{label: string, amount: float}>
     */
    private function useOptions(string $unit, float $quantity, float $initial): array
    {
        // Bulat dalam satuan terkecil: 0,25 kg = 250 g bulat, 82,5 ml tidak.
        $baseFactor = in_array($unit, ['kg', 'l'], true) ? 1000 : 1;
        $isRound = fn (float $amount): bool => abs($amount * $baseFactor - round($amount * $baseFactor)) < 0.001;

        $fraction = fn (string $label, float $amount): array => [
            'label' => $label.' ('.str_replace('.', ',', (string) round($amount, 2)).' '.$unit.')',
            'amount' => round($amount, 2),
        ];

        $options = in_array($unit, self::MEASURED_UNITS, true)
            ? [$fraction('¼', $initial / 4), $fraction('½', $initial / 2), $fraction('¾', $initial * 3 / 4)]
            : [['label' => '1 '.$unit, 'amount' => 1.0]];

        return array_values(array_filter($options, fn (array $option): bool => $option['amount'] > 0
            && $option['amount'] < $quantity
            && $isRound($option['amount'])));
    }

    /**
     * Slider "pakai": dari satu langkah sampai seluruh sisa (sisa penuh = habis).
     * Langkah 1 g/ml, 0,01 kg/l, 1 butir (telur tidak dipakai setengah), 1 bungkus/buah/ikat selama
     * sisanya lebih dari satu dan bulat, atau 0,05 untuk yang lain, supaya "1 kotak susu" bisa dipakai
     * sebagian. Bila berat bahan diisi, gram per satuan ikut dikirim agar label slider menampilkan
     * perkiraan gram.
     *
     * @return array{min: float, max: float, step: float, value: float, grams_per_unit: float|null}|null
     */
    private function useSlider(string $unit, float $quantity, float $initial, ?float $weightGrams): ?array
    {
        $step = match (true) {
            in_array($unit, ['g', 'ml'], true), $unit === 'butir' => 1.0,
            in_array($unit, ['kg', 'l'], true) => 0.01,
            in_array($unit, ['bungkus', 'buah', 'ikat'], true) && $quantity > 1 && floor($quantity) === $quantity => 1.0,
            default => 0.05,
        };

        if ($quantity <= $step) {
            return null;
        }

        return [
            'min' => $step,
            'max' => $quantity,
            'step' => $step,
            'value' => max($step, round($quantity / 2 / $step) * $step),
            'grams_per_unit' => $weightGrams && ! in_array($unit, self::MEASURED_UNITS, true) ? $weightGrams / $initial : null,
        ];
    }

    /**
     * Tampilan AI summary untuk makanan
     *
     * @return array{select: string, household_id: float, status: bool, and: string}
     */
    public function finished(string $accessToken, int $householdId, Carbon $from, Carbon $to): array
    {
        return $this->supabase->select($accessToken, 'food_items', [
            'select' => 'name,category,quantity,initial_quantity,price,status,status_changed_at',
            'household_id' => "eq.{$householdId}",
            'status' => 'in.(dimasak,dibuang)',
            'and' => '(status_changed_at.gte.'.$from->copy()->utc()->format('Y-m-d\TH:i:s\Z')
                .',status_changed_at.lt.'.$to->copy()->utc()->format('Y-m-d\TH:i:s\Z').')',
        ]);
    }
}
