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
