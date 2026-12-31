<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\ConsumptionController;
use App\Http\Controllers\FridgeController;
use App\Http\Controllers\FridgeScanController;
use App\Http\Controllers\HouseholdController;
use App\Http\Controllers\MealPlanController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\ReceiptScanController;
use App\Http\Controllers\RecipeController;
use App\Http\Controllers\ShoppingListController;
use Illuminate\Support\Facades\Route;

// Halaman publik tentang Sedapur (bisa dibuka tanpa masuk)
Route::view('/tentang', 'about')->name('about');

// Auth: Supabase Auth (email + kata sandi)
// Batas percobaan (throttle:nama) didefinisikan di AppServiceProvider.
Route::middleware('supabase.guest')->controller(AuthController::class)->group(function () {
    Route::get('/masuk', 'showLogin')->name('login');
    Route::post('/masuk', 'login')->middleware('throttle:login')->name('login.store');
    Route::get('/daftar', 'showRegister')->name('register');
    Route::post('/daftar', 'register')->middleware('throttle:register')->name('register.store');
});

// Lupa kata sandi: terbuka juga untuk user yang sedang masuk (dari "Lupa kata sandi lama?").
Route::controller(AuthController::class)->group(function () {
    Route::get('/lupa-sandi', 'showForgotPassword')->name('password.request');
    Route::post('/lupa-sandi', 'sendResetLink')->middleware('throttle:forgot-password')->name('password.email');
    Route::get('/atur-ulang-sandi', 'showResetPassword')->name('password.reset');
    Route::post('/atur-ulang-sandi', 'resetPassword')->middleware('throttle:reset-password')->name('password.update');
});

Route::middleware('supabase.auth')->group(function () {
    Route::post('/keluar', [AuthController::class, 'logout'])->name('logout');
    Route::get('/sesi/token', [AuthController::class, 'token'])->name('session.token');

    // Rumah: buat baru atau gabung dengan kode undangan
    Route::controller(HouseholdController::class)->group(function () {
        Route::get('/rumah/mulai', 'setup')->name('household.setup');
        Route::post('/rumah', 'store')->name('household.store');
        Route::post('/rumah/gabung', 'join')->middleware('throttle:household-join')->name('household.join');
    });

    // Aplikasi: halaman masih memakai data contoh (App\Support\DemoData) sampai fiturnya tersambung.
    Route::middleware('household')->controller(PageController::class)->group(function () {
        Route::get('/', 'dashboard')->name('dashboard');
        Route::controller(FridgeController::class)->group(function () {
            Route::get('/kulkas', 'index')->name('fridge.index');
            Route::post('/kulkas', 'store')->name('fridge.store');
            Route::get('/kulkas/{item}', 'index')->whereNumber('item')->name('fridge.show');
            Route::get('/kulkas/{item}/ubah', 'edit')->whereNumber('item')->name('fridge.edit');
            Route::put('/kulkas/{item}', 'update')->whereNumber('item')->name('fridge.update');
            Route::post('/kulkas/{item}/pakai', 'use')->whereNumber('item')->name('fridge.use');
            Route::patch('/kulkas/{item}/status', 'updateStatus')->whereNumber('item')->name('fridge.status');
        });

        Route::controller(MealPlanController::class)->group(function () {
            Route::get('/menu', 'index')->name('menu.index');
            Route::post('/menu/buat', 'generate')->middleware('throttle:menu-generate')->name('menu.generate');
            Route::post('/menu/belanja', 'syncShopping')->name('menu.shopping');
        });
        Route::controller(RecipeController::class)->group(function () {
            Route::get('/resep', 'index')->name('recipes.index');
            Route::post('/resep/buat', 'generate')->middleware('throttle:recipe-generate')->name('recipes.generate');
            Route::get('/resep/{recipe}', 'show')->whereNumber('recipe')->name('recipes.show');
            Route::patch('/resep/{recipe}/simpan', 'updateSaved')->whereNumber('recipe')->name('recipes.save');
            Route::delete('/resep/{recipe}', 'destroy')->whereNumber('recipe')->name('recipes.destroy');
            Route::post('/resep/{recipe}/belanja', 'addMissingToShoppingList')->whereNumber('recipe')->name('recipes.shopping');
            Route::post('/resep/{recipe}/konsumsi', 'logPortion')->whereNumber('recipe')->name('recipes.consume');
        });

        Route::controller(ShoppingListController::class)->group(function () {
            Route::get('/belanja', 'index')->name('shopping.index');
            Route::get('/belanja/daftar', 'list')->name('shopping.list');
            Route::post('/belanja', 'store')->name('shopping.store');
            Route::delete('/belanja', 'clear')->name('shopping.clear');
            Route::patch('/belanja/{item}', 'update')->whereNumber('item')->name('shopping.update');
            Route::delete('/belanja/{item}', 'destroy')->whereNumber('item')->name('shopping.destroy');
        });
        Route::get('/gizi', 'nutrition')->name('nutrition.index');
        Route::post('/gizi/konsumsi', [ConsumptionController::class, 'store'])->name('consumption.store');
        Route::delete('/gizi/konsumsi/{log}', [ConsumptionController::class, 'destroy'])->whereNumber('log')->name('consumption.destroy');
        Route::get('/food-waste', 'waste')->name('waste.index');
        Route::get('/riwayat', 'activity')->name('activity.index');
        Route::get('/rumah', 'householdSettings')->name('household.settings');
        Route::patch('/rumah/profil', [HouseholdController::class, 'updateProfile'])->name('profile.update');
        Route::patch('/rumah/pengingat', [HouseholdController::class, 'updateEmailReminders'])->name('profile.reminders');
        Route::get('/akun/kata-sandi', [AuthController::class, 'editPassword'])->name('password.edit');
        Route::put('/akun/kata-sandi', [AuthController::class, 'changePassword'])->middleware('throttle:change-password')->name('password.change');
        Route::patch('/rumah/kapasitas', [HouseholdController::class, 'updateCapacity'])->name('household.capacity');
        Route::post('/rumah/pilih/{household}', [HouseholdController::class, 'switch'])->whereNumber('household')->name('household.switch');
        Route::post('/rumah/kulkas', [HouseholdController::class, 'storeFridge'])->name('household.fridges.store');
        Route::patch('/rumah/kulkas/{fridge}', [HouseholdController::class, 'updateFridge'])->whereNumber('fridge')->name('household.fridges.update');
        Route::delete('/rumah/kulkas/{fridge}', [HouseholdController::class, 'destroyFridge'])->whereNumber('fridge')->name('household.fridges.destroy');
        Route::delete('/rumah/anggota/{userId}', [HouseholdController::class, 'removeMember'])->whereUuid('userId')->name('household.members.destroy');
        Route::delete('/rumah/keluar', [HouseholdController::class, 'leave'])->name('household.leave');
        Route::get('/items/manual', [PageController::class, 'manualInput'])->name('scan.manual');

        Route::controller(ReceiptScanController::class)->group(function () {
            Route::post('/scan', 'upload')->middleware('throttle:scan')->name('scan.upload');

            Route::get('/scan/{scan}/processing', 'processing')
                ->name('scan.processing');

            Route::get('/scan/{scan}/status', 'status')
                ->name('scan.status');

            Route::get('/scan/{scan}/hasil', 'review')
                ->name('scan.review');

            Route::post('/scan/{scan}/simpan', 'save')
                ->name('scan.save');

            Route::get('/scan/{scan}/gagal', 'failed')
                ->name('scan.failed');
        });

        Route::controller(FridgeScanController::class)->group(function () {
            Route::post('/fridge-scan', 'upload')
                ->middleware('throttle:scan')
                ->name('fridge-scan.upload');

            Route::get('/fridge-scan/{scan}/processing', 'processing')
                ->name('fridge-scan.processing');

            Route::get('/fridge-scan/{scan}/status', 'status')
                ->name('fridge-scan.status');

            Route::get('/fridge-scan/{scan}/review', 'review')
                ->name('fridge-scan.review');

            Route::get('/fridge-scan/{scan}/failed', 'failed')
                ->name('fridge-scan.failed');

            Route::post('/fridge-scan/{scan}/save', 'save')
                ->name('fridge-scan.save');
        });

        // Pratinjau email pengingat harian
        Route::get('/pratinjau/email-pengingat', 'emailPreview')->name('preview.email');
    });
});
