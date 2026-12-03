<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Mengizinkan user yang login mengubah nama tampilan profilnya sendiri di public.profiles.
 */
return new class extends Migration
{
    public function up(): void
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

            grant update (full_name) on public.profiles to authenticated;

            notify pgrst, 'reload schema';
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            revoke update on public.profiles from authenticated;
            drop policy if exists "User dapat mengubah profil sendiri" on public.profiles;
            notify pgrst, 'reload schema';
        SQL);
    }
};
