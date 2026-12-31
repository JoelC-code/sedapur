<?php

namespace Tests\Feature;

use App\Exceptions\SupabaseException;
use App\Http\Middleware\EnsureHousehold;
use App\Services\HouseholdService;
use Illuminate\Support\Facades\Route;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EnsureHouseholdTest extends TestCase
{
    public function test_removed_member_is_redirected_and_stays_logged_in(): void
    {
        Route::middleware(['web', EnsureHousehold::class])
            ->get('/_test/household', fn () => 'ok');

        // Database: user sudah tidak punya rumah.
        $households = $this->mock(HouseholdService::class);
        $households->shouldReceive('firstFor')->once()->with('token', 'user-b', 1)->andReturn(null);
        $households->shouldReceive('firstFor')->once()->with('token', 'user-b')->andReturn(null);

        // Session: masih menyimpan rumah lama.
        $this->withSession([
            'supabase' => ['access_token' => 'token', 'user' => ['id' => 'user-b']],
            'household' => ['id' => 1, 'name' => 'Rumah lama'],
        ])
            ->get('/_test/household')
            ->assertRedirect(route('household.setup'))
            ->assertSessionMissing('household')
            ->assertSessionHas('status', 'Kamu sudah tidak terdaftar di Rumah lama.')
            ->assertSessionHas('supabase');
    }

    public function test_write_for_removed_member_with_no_other_household_is_explained(): void
    {
        $this->routeThatMustNotRun('post');
        $this->mockRemovedMember()
            ->shouldReceive('firstFor')->once()->with('token', 'user-b')->andReturn(null);

        $this->withSession($this->staleSession())
            ->post('/_test/stale')
            ->assertRedirect(route('household.setup'))
            ->assertSessionMissing('household')
            ->assertSessionHas('status', 'Kamu sudah tidak terdaftar di Rumah lama. Perubahan tadi tidak disimpan.')
            ->assertSessionHas('supabase');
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

    public function test_removed_member_moves_to_another_household_with_a_notice(): void
    {
        $this->routeThatMustNotRun('get');
        $this->mockRemovedMember()
            ->shouldReceive('firstFor')->once()->with('token', 'user-b')->andReturn($this->otherHousehold());

        $this->withSession($this->staleSession())
            ->get('/_test/stale')
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('household.id', 2)
            ->assertSessionHas('status', 'Kamu sudah tidak terdaftar di Rumah lama. Sekarang di Rumah lain.');
    }

    #[DataProvider('writeMethods')]
    public function test_write_for_the_old_household_is_not_run_against_the_other_one(string $method): void
    {
        $this->routeThatMustNotRun($method);
        $this->mockRemovedMember()
            ->shouldReceive('firstFor')->once()->with('token', 'user-b')->andReturn($this->otherHousehold());

        $this->withSession($this->staleSession())
            ->{$method}('/_test/stale')
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('household.id', 2)
            ->assertSessionHas('status', 'Kamu sudah tidak terdaftar di Rumah lama. Sekarang di Rumah lain. Perubahan tadi tidak disimpan.');
    }

    /** @return array<string, array{string}> */
    public static function writeMethods(): array
    {
        return ['POST' => ['post'], 'PUT' => ['put'], 'PATCH' => ['patch'], 'DELETE' => ['delete']];
    }

    public function test_background_request_does_not_switch_the_household_silently(): void
    {
        $this->routeThatMustNotRun('get');
        $this->mockRemovedMember();

        $this->withSession($this->staleSession())
            ->getJson('/_test/stale')
            ->assertRedirect(route('household.setup'))
            ->assertSessionHas('household.id', 1)
            ->assertSessionMissing('status');
    }

    public function test_removed_member_goes_to_setup_when_the_lookup_of_another_household_fails(): void
    {
        $this->routeThatMustNotRun('get');
        $this->mockRemovedMember()
            ->shouldReceive('firstFor')->once()->with('token', 'user-b')->andThrow(new SupabaseException('down', 500, 'down'));

        $this->withSession($this->staleSession())
            ->get('/_test/stale')
            ->assertRedirect(route('household.setup'))
            ->assertSessionHas('household.id', 1)
            ->assertSessionHas('status', 'Koneksi bermasalah saat memeriksa rumah lain. Muat ulang halaman sebentar lagi.');
    }

    public function test_user_without_a_household_in_session_is_looked_up_only_once(): void
    {
        $this->routeThatMustNotRun('get');
        $this->mock(HouseholdService::class)
            ->shouldReceive('firstFor')->once()->with('token', 'user-b', null)->andReturn(null);

        $this->withSession(['supabase' => $this->staleSession()['supabase']])
            ->get('/_test/stale')
            ->assertRedirect(route('household.setup'));
    }

    private function routeThatMustNotRun(string $method): void
    {
        Route::middleware(['web', EnsureHousehold::class])
            ->{$method}('/_test/stale', fn () => $this->fail('Request rumah lama tidak boleh diteruskan.'));
    }

    /** Database: user sudah dikeluarkan dari rumah 1 yang masih ada di session. */
    private function mockRemovedMember(): MockInterface
    {
        $households = $this->mock(HouseholdService::class);
        $households->shouldReceive('firstFor')->once()->with('token', 'user-b', 1)->andReturn(null);

        return $households;
    }

    /** @return array<string, mixed> */
    private function staleSession(): array
    {
        return [
            'supabase' => ['access_token' => 'token', 'user' => ['id' => 'user-b']],
            'household' => ['id' => 1, 'name' => 'Rumah lama'],
        ];
    }

    /** @return array{id: int, name: string, invite_code: null, role: string, fridge_capacity: int} */
    private function otherHousehold(): array
    {
        return ['id' => 2, 'name' => 'Rumah lain', 'invite_code' => null, 'role' => 'member', 'fridge_capacity' => 50];
    }
}
