<?php

use Illuminate\Support\Facades\Route;

it('shows an Indonesian page with a way back for each error', function (int $status, string $title) {
    config(['app.debug' => false]);
    Route::get('/uji-error', fn () => abort($status));

    $this->from('/belanja')->get('/uji-error')
        ->assertStatus($status)
        ->assertSee($title)
        ->assertSee('href="'.route('dashboard').'"', false);
})->with([
    [401, 'Silakan masuk lagi'],
    [403, 'Tidak bisa dibuka'],
    [404, 'Halaman tidak ditemukan'],
    [419, 'Halaman sudah terlalu lama dibuka'],
    [429, 'Terlalu banyak percobaan'],
    [500, 'Ada yang bermasalah'],
    [503, 'Belum bisa dimuat'],
]);

it('shows the not found page for an address that does not exist', function () {
    $this->get('/alamat-yang-tidak-ada')->assertNotFound()->assertSee('Halaman tidak ditemukan');
});

it('links back to the page the form was sent from', function () {
    Route::post('/uji-error', fn () => abort(419));

    $this->from('/masuk')->post('/uji-error')->assertStatus(419)->assertSee('href="'.url('/masuk').'"', false);
});

it('shows our own message when a page cannot load its data', function () {
    Route::get('/uji-error', fn () => abort(503, 'Resep belum bisa dimuat. Coba lagi sebentar.'));

    $this->get('/uji-error')->assertServiceUnavailable()->assertSee('Resep belum bisa dimuat. Coba lagi sebentar.');
});
