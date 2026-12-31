<?php

use App\Services\TkpiService;
use Database\Seeders\TkpiItemsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function addTkpiItem(string $name, float $calories): void
{
    DB::table('tkpi_items')->insert([
        'nama_bahan' => $name,
        'kalori_100g' => $calories,
        'protein_100g' => 1,
        'karbohidrat_100g' => 1,
        'lemak_100g' => 1,
    ]);
}

it('finds an ingredient regardless of letter case', function () {
    addTkpiItem('Bayam, segar (Spinach, fresh)', 16);

    $result = app(TkpiService::class)->searchNutrition('BAYAM');

    expect($result)->toMatchArray([
        'name' => 'Bayam, segar (Spinach, fresh)',
        'calories' => 16.0,
        'data_source' => 'tkpi',
    ]);
});

it('prefers the fresh ingredient over a cooked one', function () {
    addTkpiItem('Bayam, rebus', 23);
    addTkpiItem('Bayam, segar (Spinach, fresh)', 16);

    expect(app(TkpiService::class)->searchNutrition('bayam')['name'])->toBe('Bayam, segar (Spinach, fresh)');
});

it('maps a generic word to the common ingredient', function () {
    addTkpiItem('Telur penyu, segar (Turtle, egg)', 136);
    addTkpiItem('Telur ayam ras, segar (Domestic chicken, egg, fresh)', 154);

    expect(app(TkpiService::class)->searchNutrition('telur')['calories'])->toBe(154.0);
});

it('finds chicken meat for "dada ayam", not a fried egg', function () {
    addTkpiItem('Telur ayam, dadar, masakan', 251);
    addTkpiItem('Ayam, daging, segar (Chicken, meat, fresh)', 298);

    expect(app(TkpiService::class)->searchNutrition('Dada Ayam')['calories'])->toBe(298.0);
});

it('finds plain rice for "nasi putih"', function () {
    addTkpiItem('Nasi gurih', 245);
    addTkpiItem('Nasi', 180);

    expect(app(TkpiService::class)->searchNutrition('Nasi Putih')['calories'])->toBe(180.0);
});

it('requires every word of the search to match', function () {
    addTkpiItem('Ikan lemuru, segar (Bali sardinella, fresh)', 112);

    expect(app(TkpiService::class)->searchNutrition('ikan lele'))->toBeNull();
});

it('treats LIKE wildcards in the search as plain text', function (string $search) {
    addTkpiItem('Bayam, segar (Spinach, fresh)', 16);

    expect(app(TkpiService::class)->searchNutrition($search))->toBeNull();
})->with(['%', '_', '   ']);

it('seeds the full TKPI table and can be run again without duplicates', function () {
    $this->seed(TkpiItemsSeeder::class);
    $this->seed(TkpiItemsSeeder::class);

    expect(DB::table('tkpi_items')->count())->toBe(1146)
        ->and(app(TkpiService::class)->searchNutrition('kangkung')['calories'])->toBe(28.0);
});

it('returns null instead of a different food', function (string $search) {
    $this->seed(TkpiItemsSeeder::class);

    expect(app(TkpiService::class)->searchNutrition($search))->toBeNull();
})->with([
    'fish name inside a rice variety' => 'Lele',
    'fruit name inside a vegetable name' => 'Pir',
    'spice name inside a banana variety' => 'Sereh',
    'grilled chicken, not a banana' => 'Ayam Bakar',
    'fried potato, not fried chicken' => 'Kentang Goreng',
    'milk drink, not a chocolate bar' => 'Susu coklat',
    'instant noodle brand' => 'Indomie Goreng',
    'word too general to pick one food' => 'Ikan',
    'only a wild relative in TKPI' => 'Anggur',
    'ice would match ice cream' => 'Es',
    'sour spice too generic' => 'Asam',
    'skin too generic' => 'Kulit',
    'flower too generic' => 'Bunga',
    'blossom too generic' => 'Kembang',
    'head too generic' => 'Kepala',
    'seed too generic' => 'Biji',
    'root too generic' => 'Akar',
]);

it('finds household names in the real TKPI data', function (string $search, string $expected) {
    $this->seed(TkpiItemsSeeder::class);

    expect(app(TkpiService::class)->searchNutrition($search)['name'] ?? null)->toStartWith($expected);
})->with([
    ['Mentimun', 'Ketimun, segar'],
    ['Timun', 'Ketimun, segar'],
    ['Bayem', 'Bayam, segar'],
    ['Bayam hijau', 'Bayam, segar'],
    ['Yogurt', 'Yoghurt, segar'],
    ['Cabe', 'Cabai merah, segar'],
    ['Cabe rawit', 'Cabai rawit, segar'],
    ['Kol', 'Kool merah,kool putih'],
    ['Kubis', 'Kool merah,kool putih'],
    ['Kembang kol', 'Kool kembang'],
    ['Toge', 'Taoge, segar'],
    ['Singkong', 'Ketela pohon/ singkong, segar'],
    ['Lada', 'Merica, kering'],
    ['Gula pasir', 'Gula putih'],
    ['Saus tomat', 'Saos tomat'],
    ['Minyak goreng', 'Minyak kelapa sawit'],
    ['Roti tawar', 'Roti putih'],
    ['Tahu putih', 'Tahu, mentah'],
    ['Susu UHT', 'Susu sapi, segar'],
    ['Telur ayam', 'Telur ayam ras, segar'],
    ['Putih telur', 'Telur aAyam ras, bagian putih, segar'],
    ['Hati sapi', 'Sapi, liver, segar'],
    ['Dendeng Sapi', 'Sapi, daging, dendeng, mentah'],
    ['Dendeng', 'Sapi, daging, dendeng, mentah'],
    ['Domba', 'Domba, daging, kurus, segar'],
    ['Jagung Kuning', 'Jagung muda, kuning, mentah'],
    ['Daun Kol', 'Kool merah,kool putih'],
    ['Ayam Paha', 'Ayam, daging, segar'],
    ['Dada Ayam', 'Ayam, daging, segar'],
]);

it('matches whole words at the start of the TKPI name', function (string $search, string $expected) {
    $this->seed(TkpiItemsSeeder::class);

    expect(app(TkpiService::class)->searchNutrition($search)['name'] ?? null)->toStartWith($expected);
})->with([
    'plain name before its varieties' => ['Terong', 'Terong, segar'],
    'fish without the "ikan" prefix' => ['Bandeng', 'Ikan bandeng, segar'],
    'reversed name with a comma' => ['Hati ayam', 'Ayam, hati, segar'],
    'origin label' => ['Wortel lokal', 'Wortel, segar'],
    'freshness label' => ['Ayam segar', 'Ayam, daging, segar'],
    'unbracketed egg count' => ['Telur Ayam 10 butir', 'Telur ayam ras, segar'],
    'unbracketed kilogram amount' => ['Beras 5 kg', 'Beras giling, mentah'],
    'unbracketed gram amount' => ['Bawang Merah 250 g', 'Bawang merah, segar'],
]);

it('handles invalid UTF-8 bytes and very long inputs safely', function () {
    $this->seed(TkpiItemsSeeder::class);

    $service = app(TkpiService::class);

    expect($service->searchNutrition("bayam\xFF\xFE"))->toBeNull()
        ->and($service->searchNutrition("\x80\x81\xFF"))->toBeNull()
        ->and($service->searchNutrition(str_repeat('a', 1000)))->toBeNull()
        ->and(fn () => $service->searchNutrition(str_repeat('ayam ', 500)))->not->toThrow(Throwable::class);
});
