<?php

namespace App\Services;

use App\Exceptions\SupabaseException;

/**
 * Rumah (household) milik user, selalu lewat Data API dengan access token user
 * sehingga RLS di tabel households dan household_members ikut menjaga.
 */
class HouseholdService
{
    public const DEFAULT_CAPACITY = 50;

    /** @var array<int, string> */
    public const CAPACITY_PRESETS = [
        20 => 'Mini · 20',
        50 => '1 Pintu · 50',
        100 => '2 Pintu · 100',
        150 => 'Besar · 150',
    ];

    public function __construct(private SupabaseService $supabase) {}

    /**
     * Rumah yang diikuti user (yang paling awal, atau $householdId bila diisi), atau null.
     * Kode undangan hanya terisi untuk owner (kolom invite_code tidak bisa dibaca member).
     *
     * @return array{id: int, name: string, invite_code: string|null, role: string, fridge_capacity: int}|null
     */
    public function firstFor(string $accessToken, string $userId, ?int $householdId = null): ?array
    {
        $rows = $this->supabase->select($accessToken, 'household_members', array_filter([
            'select' => 'role,households(id,name,fridge_capacity)',
            'user_id' => "eq.{$userId}",
            'household_id' => $householdId !== null ? "eq.{$householdId}" : null,
            'order' => 'joined_at.asc',
            'limit' => '1',
        ]));

        if ($rows === []) {
            return null;
        }

        return $this->toHousehold($accessToken, $rows[0]['households'] ?? null, $rows[0]['role'] ?? null);
    }

    /**
     * Semua rumah yang diikuti user, untuk pemilih rumah. Satu user boleh ikut banyak rumah.
     *
     * @return list<array{id: int, name: string, role: string}>
     */
    public function allFor(string $accessToken, string $userId): array
    {
        $rows = $this->supabase->select($accessToken, 'household_members', [
            'select' => 'role,households(id,name)',
            'user_id' => "eq.{$userId}",
            'order' => 'joined_at.asc',
        ]);

        $households = [];

        foreach ($rows as $row) {
            if (is_numeric($row['households']['id'] ?? null) && is_string($row['households']['name'] ?? null)) {
                $households[] = ['id' => (int) $row['households']['id'], 'name' => $row['households']['name'], 'role' => (string) ($row['role'] ?? 'member')];
            }
        }

        return $households;
    }

    /**
     * Kulkas di rumah ini (Kulkas dapur, Freezer, ...), urut dari yang paling awal dibuat.
     *
     * @return list<array{id: int, name: string}>
     */
    public function fridges(string $accessToken, int $householdId): array
    {
        $rows = $this->supabase->select($accessToken, 'fridges', [
            'select' => 'id,name,capacity',
            'household_id' => "eq.{$householdId}",
            'order' => 'id.asc',
        ]);

        return array_values(array_map(
            fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'capacity' => (int) ($row['capacity'] ?? self::DEFAULT_CAPACITY)],
            array_filter($rows, fn (mixed $row): bool => is_array($row) && is_numeric($row['id'] ?? null) && is_string($row['name'] ?? null)),
        ));
    }

    /** RLS fridges hanya mengizinkan owner menambah. */
    public function addFridge(string $accessToken, int $householdId, string $name, int $capacity): void
    {
        $this->supabase->insert($accessToken, 'fridges', ['household_id' => $householdId, 'name' => $name, 'capacity' => $capacity], 'id');
    }

    /** RLS fridges hanya mengizinkan owner mengubah; false bila kulkas tidak ditemukan. */
    public function updateFridgeCapacity(string $accessToken, int $householdId, int $fridgeId, int $capacity): bool
    {
        return $this->supabase->update($accessToken, 'fridges', [
            'id' => "eq.{$fridgeId}",
            'household_id' => "eq.{$householdId}",
        ], ['capacity' => $capacity]) > 0;
    }

    /** Bahan di kulkas itu tetap ada; fridge_id-nya dikosongkan oleh FK. */
    public function deleteFridge(string $accessToken, int $householdId, int $fridgeId): bool
    {
        return $this->supabase->delete($accessToken, 'fridges', [
            'id' => "eq.{$fridgeId}",
            'household_id' => "eq.{$householdId}",
        ]) > 0;
    }

    /**
     * Buat rumah baru. Trigger households_add_owner menjadikan pembuatnya owner.
     *
     * @return array{id: int, name: string, invite_code: string|null, role: string, fridge_capacity: int}
     */
    public function create(string $accessToken, string $name, ?int $fridgeCapacity = null): array
    {
        $values = ['name' => $name];
        if ($fridgeCapacity !== null) {
            $values['fridge_capacity'] = $fridgeCapacity;
        }

        $row = $this->supabase->insert($accessToken, 'households', $values, 'id,name,fridge_capacity');

        return $this->toHousehold($accessToken, $row, 'owner');
    }

    /**
     * Ubah batas kapasitas kulkas rumah. RLS public.households memastikan hanya owner yang bisa mengubah.
     */
    public function updateCapacity(string $accessToken, int $householdId, int $fridgeCapacity): bool
    {
        return $this->supabase->update($accessToken, 'households', [
            'id' => "eq.{$householdId}",
        ], ['fridge_capacity' => $fridgeCapacity]) > 0;
    }

    /**
     * Gabung ke rumah lewat kode undangan (fungsi public.join_household mengembalikan id rumahnya).
     *
     * @return array{id: int, name: string, invite_code: string|null, role: string}
     */
    public function join(string $accessToken, string $userId, string $inviteCode): array
    {
        $householdId = $this->supabase->rpc($accessToken, 'join_household', ['p_invite_code' => $inviteCode]);

        if (! is_numeric($householdId)) {
            throw new SupabaseException('household_not_found', 0, 'join_household tidak mengembalikan id rumah.');
        }

        return $this->firstFor($accessToken, $userId, (int) $householdId)
            ?? throw new SupabaseException('household_not_found', 0, 'Rumah tidak terbaca setelah bergabung.');
    }

    /**
     * Anggota rumah beserta nama dari public.profiles, urut dari yang paling awal bergabung.
     *
     * @return list<array{user_id: string, name: string, role: string, joined_at: string}>
     */
    public function members(string $accessToken, int $householdId): array
    {
        $rows = $this->supabase->select($accessToken, 'household_members', [
            'select' => 'user_id,role,joined_at,profiles(full_name)',
            'household_id' => "eq.{$householdId}",
            'order' => 'joined_at.asc',
        ]);

        $members = [];

        foreach ($rows as $row) {
            if (! is_string($row['user_id'] ?? null) || ! in_array($row['role'] ?? null, ['owner', 'member'], true) || ! is_string($row['joined_at'] ?? null)) {
                throw new SupabaseException('invalid_member', 0, 'Data anggota dari Supabase tidak valid.');
            }

            $members[] = [
                'user_id' => $row['user_id'],
                'name' => is_string($row['profiles']['full_name'] ?? null) ? $row['profiles']['full_name'] : 'Anggota',
                'role' => $row['role'],
                'joined_at' => $row['joined_at'],
            ];
        }

        return $members;
    }

    /**
     * Owner mengeluarkan anggota. RLS household_members hanya mengizinkan owner (atau anggota itu sendiri).
     */
    public function removeMember(string $accessToken, int $householdId, string $userId): void
    {
        $deleted = $this->supabase->delete($accessToken, 'household_members', [
            'household_id' => "eq.{$householdId}",
            'user_id' => "eq.{$userId}",
        ]);

        if ($deleted === 0) {
            throw new SupabaseException('member_not_removed', 0, 'Anggota tidak terhapus (bukan owner atau sudah keluar).');
        }
    }

    /**
     * Validasi bentuk data dari Data API sebelum dipakai.
     *
     * @return array{id: int, name: string, invite_code: string, role: string}
     */
    private function toHousehold(string $accessToken, mixed $row, mixed $role): array
    {
        if (! is_array($row) || ! is_numeric($row['id'] ?? null) || ! is_string($row['name'] ?? null)
            || ! in_array($role, ['owner', 'member'], true)) {
            throw new SupabaseException('invalid_household', 0, 'Data rumah dari Supabase tidak valid.');
        }

        $code = $role === 'owner'
            ? $this->supabase->rpc($accessToken, 'household_invite_code', ['p_household_id' => (int) $row['id']])
            : null;

        return [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'invite_code' => is_string($code) ? $code : null,
            'role' => $role,
            'fridge_capacity' => isset($row['fridge_capacity']) && is_numeric($row['fridge_capacity'])
                ? max(1, (int) $row['fridge_capacity'])
                : self::DEFAULT_CAPACITY,
        ];
    }

    /**
     * Member keluar dari rumah. RLS household_members mengizinkan user menghapus keanggotaannya sendiri.
     */
    public function leave(string $accessToken, int $householdId, string $userId): void
    {
        $this->removeMember($accessToken, $householdId, $userId);
    }
}
