<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * profiles punya dua policy UPDATE yang isinya sama (Supabase advisor 0006 multiple_permissive_policies):
 * "User dapat memperbarui profil sendiri" (2026_11_19) dan "User dapat mengubah profil sendiri" (2026_12_03).
 * Postgres mengevaluasi keduanya di tiap update, jadi yang baru dibuang; aturannya tetap sama.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            drop policy if exists "User dapat mengubah profil sendiri" on public.profiles;
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            create policy "User dapat mengubah profil sendiri"
                on public.profiles for update
                to authenticated
                using (id = (select auth.uid()))
                with check (id = (select auth.uid()));
        SQL);
    }
};
