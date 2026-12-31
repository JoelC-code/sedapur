<?php

use App\Services\FatSecretService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

it('authenticates with the FatSecret credentials from config', function () {
    config([
        'services.fatsecret.client_id' => 'test-client-id',
        'services.fatsecret.client_secret' => 'test-client-secret',
    ]);
    Cache::forget('fatsecret_access_token');

    Http::fake([
        'oauth.fatsecret.com/*' => Http::response(['access_token' => 'fake-token']),
    ]);

    $token = (new FatSecretService)->getAccessToken();

    expect($token)->toBe('fake-token');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://oauth.fatsecret.com/connect/token'
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('test-client-id:test-client-secret')));
});

it('caches search results and misses but retries after a FatSecret error', function () {
    Cache::put('fatsecret_access_token', 'fake-token');

    Http::fake([
        'platform.fatsecret.com/*' => Http::sequence()
            ->push(['foods' => ['food' => ['food_id' => '1', 'food_name' => 'Spinach', 'food_type' => 'Generic', 'food_description' => 'Per 100g - Calories: 23kcal | Fat: 0.39g | Carbs: 3.63g | Protein: 2.86g']]])
            ->push(['error' => 'down'], 500)
            ->push(['error' => ['code' => 21, 'message' => 'Invalid IP address detected']])
            ->push(['foods' => []]),
    ]);

    $service = new FatSecretService;

    expect($service->searchNutrition('Spinach')['calories'])->toBe(23.0)
        ->and($service->searchNutrition('spinach ')['calories'])->toBe(23.0)
        ->and($service->searchNutrition('Bayem'))->toBeNull()
        ->and($service->searchNutrition('Bayem'))->toBeNull()
        ->and($service->searchNutrition('Bayem'))->toBeNull()
        ->and($service->searchNutrition('Bayem'))->toBeNull();

    Http::assertSentCount(4);
});

it('does not mistake salt for garam masala, even when that was cached before', function () {
    Cache::put('fatsecret:all-words:'.md5('garam'), ['name' => 'Garam Masala', 'calories' => 335.0]);
    Http::preventStrayRequests();

    expect((new FatSecretService)->searchNutrition(' Garam '))->toBeNull();
});

it('only accepts a food whose name has every searched word', function (string $search, ?string $expected) {
    Cache::put('fatsecret_access_token', 'fake-token');

    $food = fn (string $name): array => ['food_name' => $name, 'food_type' => 'Generic', 'food_description' => 'Per 100g - Calories: 100kcal | Fat: 1g | Carbs: 1g | Protein: 1g'];

    Http::fake([
        'platform.fatsecret.com/*' => Http::response(['foods' => ['food' => [$food('Bubur Ayam'), $food('Mie Ayam'), $food('Sate Ayam Madura')]]]),
    ]);

    expect((new FatSecretService)->searchNutrition($search)['name'] ?? null)->toBe($expected);
})->with([
    'one word in common' => ['Telur Ayam', null],
    'every word, other order' => ['Ayam Sate', 'Sate Ayam Madura'],
    'exact name' => ['Mie Ayam', 'Mie Ayam'],
]);
