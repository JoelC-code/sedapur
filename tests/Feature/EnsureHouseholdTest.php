<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureHousehold;
use App\Services\HouseholdService;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class EnsureHouseholdTest extends TestCase
{
    public function test_removed_member_is_redirected_and_stays_logged_in(): void
    {
        Route::middleware(['web', EnsureHousehold::class])
            ->get('/_test/household', fn () => 'ok');

        // Database: user sudah tidak punya rumah.
        $this->mock(HouseholdService::class)
            ->shouldReceive('firstFor')
            ->once()
            ->with('token', 'user-b', 1)
            ->andReturn(null)
            ->shouldReceive('firstFor')
            ->once()
            ->with('token', 'user-b', null)
            ->andReturn(null);

        // Session: masih menyimpan rumah lama.
        $this->withSession([
            'supabase' => ['access_token' => 'token', 'user' => ['id' => 'user-b']],
            'household' => ['id' => 1, 'name' => 'Rumah lama'],
        ])
            ->get('/_test/household')
            ->assertRedirect(route('household.setup'))
            ->assertSessionMissing('household')
            ->assertSessionHas('supabase')
            ->assertSessionHas('status', 'Anda telah dikeluarkan dari Rumah lama');
    }

    public function test_removed_member_is_redirected_to_their_other_household_with_a_message(): void
    {
        Route::middleware(['web', EnsureHousehold::class])
            ->get('/_test/removed-household', fn () => 'old household page');

        $this->mock(HouseholdService::class)
            ->shouldReceive('firstFor')
            ->once()
            ->with('token', 'user-b', 1)
            ->andReturn(null)
            ->shouldReceive('firstFor')
            ->once()
            ->with('token', 'user-b', null)
            ->andReturn([
                'id' => 2,
                'name' => 'Rumah lain',
                'invite_code' => null,
                'role' => 'member',
                'fridge_capacity' => 50,
            ]);

        $this->withSession([
            'supabase' => ['access_token' => 'token', 'user' => ['id' => 'user-b']],
            'household' => ['id' => 1, 'name' => 'Rumah lama'],
        ])
            ->get('/_test/removed-household')
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('household.id', 2)
            ->assertSessionHas('status', 'Anda telah dikeluarkan dari Rumah lama');
    }

    public function test_active_household_is_preserved_when_it_is_not_the_users_first_household(): void
    {
        Route::middleware(['web', EnsureHousehold::class])
            ->get('/_test/active-household', fn () => 'ok');

        $this->mock(HouseholdService::class)
            ->shouldReceive('firstFor')
            ->once()
            ->with('token', 'user-b', 2)
            ->andReturn([
                'id' => 2,
                'name' => 'Rumah pilihan',
                'invite_code' => null,
                'role' => 'member',
                'fridge_capacity' => 50,
            ]);

        $this->withSession([
            'supabase' => ['access_token' => 'token', 'user' => ['id' => 'user-b']],
            'household' => ['id' => 2, 'name' => 'Rumah pilihan'],
        ])
            ->get('/_test/active-household')
            ->assertOk()
            ->assertSessionHas('household.id', 2);
    }
}