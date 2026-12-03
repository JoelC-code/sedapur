<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * fridge_scans diamankan dengan pola yang sama seperti receipt_scans.
 *
 * - Foreign key ke households dan auth.users, constraint status, default user_id = auth.uid().
 *   Index household_id dan user_id sudah dibuat migration fridge_scans.
 * - RLS: user hanya melihat dan mengubah scan miliknya sendiri, di rumah yang masih ia ikuti.
 * - Grant per kolom ke authenticated: result (hasil Gemini) tidak bisa ditulis client;
 *   yang mengisinya job ProcessFridgeScan di server (jalur sistem, koneksi langsung).
 *
 * Hanya Postgres; di SQLite (tes) tabelnya tidak berubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            -- 1. Scan milik user atau rumah yang sudah dihapus tidak bisa dibuka siapa pun lagi.
            delete from public.fridge_scans f
            where not exists (select 1 from public.households h where h.id = f.household_id)
               or not exists (select 1 from auth.users u where u.id = f.user_id);

            -- 2. Constraint, foreign key, default --------------------------------------------
            alter table public.fridge_scans
                add constraint fridge_scans_household_id_fkey
                    foreign key (household_id) references public.households (id) on delete cascade,
                add constraint fridge_scans_user_id_fkey
                    foreign key (user_id) references auth.users (id) on delete cascade,
                add constraint fridge_scans_status_check check (status in ('processing', 'completed', 'failed')),
                alter column user_id set default auth.uid();

            -- 3. Row Level Security -----------------------------------------------------------
            alter table public.fridge_scans enable row level security;

            create policy "User dapat melihat scan kulkas miliknya"
                on public.fridge_scans for select
                to authenticated
                using (user_id = (select auth.uid()) and (select private.is_household_member(household_id)));

            create policy "User dapat menambah scan kulkas di rumahnya"
                on public.fridge_scans for insert
                to authenticated
                with check (user_id = (select auth.uid()) and (select private.is_household_member(household_id)));

            create policy "User dapat mengubah scan kulkas miliknya"
                on public.fridge_scans for update
                to authenticated
                using (user_id = (select auth.uid()) and (select private.is_household_member(household_id)))
                with check (user_id = (select auth.uid()) and (select private.is_household_member(household_id)));

            -- 4. Grant (per kolom: result, user_id dan household_id tidak bisa diubah client) ----
            revoke all on public.fridge_scans from anon, authenticated;

            grant select on public.fridge_scans to authenticated;
            grant insert (household_id, image_path) on public.fridge_scans to authenticated;
            grant update (image_path, status, error_message) on public.fridge_scans to authenticated;

            do $$
            begin
                execute format('grant usage on sequence %s to authenticated', pg_get_serial_sequence('public.fridge_scans', 'id'));
            end;
            $$;

            notify pgrst, 'reload schema';
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            drop policy if exists "User dapat melihat scan kulkas miliknya" on public.fridge_scans;
            drop policy if exists "User dapat menambah scan kulkas di rumahnya" on public.fridge_scans;
            drop policy if exists "User dapat mengubah scan kulkas miliknya" on public.fridge_scans;
            revoke all on public.fridge_scans from anon, authenticated;
            alter table public.fridge_scans
                drop constraint if exists fridge_scans_household_id_fkey,
                drop constraint if exists fridge_scans_user_id_fkey,
                drop constraint if exists fridge_scans_status_check,
                alter column user_id drop default;
            notify pgrst, 'reload schema';
        SQL);
    }
};
