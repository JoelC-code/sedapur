<?php

use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['services.supabase.url' => 'https://test.supabase.co']);
    Http::preventStrayRequests();
    Http::fake([
        'test.supabase.co/rest/v1/household_members*' => Http::response([
            ['user_id' => '00000000-0000-4000-8000-00000000000a', 'role' => 'owner', 'joined_at' => '2026-11-12T08:00:00+00:00', 'profiles' => ['full_name' => 'Hans Vere Liem']],
        ]),
        'test.supabase.co/rest/v1/households*' => Http::response([
            ['fridge_capacity' => 50, 'food_items' => []],
        ]),
        'test.supabase.co/rest/v1/food_items*' => Http::response([]),
        'test.supabase.co/rest/v1/activity_logs*' => Http::response([]),
        'test.supabase.co/rest/v1/food_waste*' => Http::response([]),
        'test.supabase.co/rest/v1/consumption*' => Http::response([]),
        'test.supabase.co/rest/v1/meal_plans*' => Http::response([]),
        'test.supabase.co/rest/v1/shopping_list_items*' => Http::response([]),
        'test.supabase.co/rest/v1/profiles*' => Http::response([['email_reminders' => true]]),
        'test.supabase.co/rest/v1/fridges*' => Http::response([]),
        'test.supabase.co/rest/v1/recipes*' => fn ($request) => ($request->data()['id'] ?? null) === 'eq.1'
            ? Http::response([[
                'id' => 1,
                'name' => 'Telur dadar bayam',
                'description' => 'Sarapan cepat.',
                'steps' => ['Kocok telur.', 'Goreng hingga matang.'],
                'servings' => 2,
                'cook_minutes' => 15,
                'calories_per_serving' => 320,
                'protein_per_serving' => 18,
                'carbs_per_serving' => 9,
                'fat_per_serving' => 22,
                'is_ai_generated' => true,
                'is_saved' => false,
                'created_at' => '2026-11-27T08:00:00+00:00',
                'recipe_ingredients' => [],
            ]])
            : Http::response([]),
    ]);
});

it('menampilkan halaman masuk dan daftar untuk tamu', function (string $uri) {
    $this->get($uri)->assertOk();
})->with(['/masuk', '/daftar']);

it('menampilkan semua halaman aplikasi untuk anggota rumah', function (string $uri) {
    $this->withSession(supabaseSession())->get($uri)->assertOk();
})->with([
    '/', '/kulkas', '/kulkas?status=dimasak', '/kulkas?kategori=sayur',
    '/items/manual',
    '/menu', '/menu?hari=2', '/resep', '/resep/1',
    '/belanja', '/gizi', '/gizi?tab=kulkas', '/food-waste', '/riwayat', '/riwayat?aksi=dibuang', '/rumah', '/akun/kata-sandi',
    '/pratinjau/email-pengingat',
]);

it('menampilkan halaman buat atau gabung rumah untuk user tanpa rumah', function () {
    $this->withSession(supabaseSession(household: null))->get('/rumah/mulai')
        ->assertOk()
        ->assertSee('Halo, Hans');
});

it('mengembalikan 404 untuk bahan dan resep yang tidak ada', function () {
    $this->withSession(supabaseSession())->get('/kulkas/999')->assertNotFound();
    $this->withSession(supabaseSession())->get('/resep/999')->assertNotFound();
});
