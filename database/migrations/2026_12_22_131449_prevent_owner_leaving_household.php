<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Baris owner di household_members tidak bisa dihapus lewat Data API.
 *
 * Policy lama mengizinkan siapa pun menghapus baris keanggotaannya sendiri, termasuk owner,
 * sehingga owner bisa keluar lewat curl dan rumahnya tertinggal tanpa owner.
 * Sekarang hanya baris role 'member' yang bisa dihapus: oleh member itu sendiri (keluar)
 * atau oleh owner rumahnya (mengeluarkan). Baris owner hanya hilang lewat cascade
 * saat rumah atau akunnya dihapus (referential action tidak terkena RLS).
 *
 * Hanya jalan di Postgres. Di SQLite (tes) migration ini dilewati.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            alter policy "Anggota dapat keluar, owner dapat mengeluarkan"
                on public.household_members
                using (
                    role = 'member'
                    and (user_id = (select auth.uid()) or private.is_household_owner(household_id))
                );
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            alter policy "Anggota dapat keluar, owner dapat mengeluarkan"
                on public.household_members
                using (user_id = (select auth.uid()) or private.is_household_owner(household_id));
        SQL);
    }
};
