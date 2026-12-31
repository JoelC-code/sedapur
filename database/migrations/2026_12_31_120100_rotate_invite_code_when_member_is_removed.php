<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kode undangan rumah diganti saat owner mengeluarkan anggota.
 *
 * Sebelumnya kodenya tetap, jadi orang yang dikeluarkan bisa langsung masuk lagi dengan kode lama.
 * Kode hanya diganti bila yang menghapus adalah user lain yang sedang login. Anggota yang keluar
 * sendiri dan penghapusan akun oleh sistem (auth.uid() kosong) tidak mengubah kode.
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
            -- security definer: role authenticated tidak punya hak update kolom invite_code.
            -- Aman: hanya bisa jalan sebagai trigger, rumahnya diambil dari baris yang baru terhapus,
            -- dan policy delete household_members hanya mengizinkan owner menghapus anggota lain.
            create or replace function private.rotate_invite_code()
            returns trigger
            language plpgsql
            security definer
            set search_path = ''
            as $$
            begin
                if auth.uid() is not null and auth.uid() <> old.user_id then
                    -- Rumah yang sedang dihapus (cascade) sudah tidak ada, jadi update ini kena 0 baris.
                    -- Kode bentrok (31^6, sekitar 887 juta kemungkinan) hanya menggagalkan percobaan itu;
                    -- percobaan berikutnya memakai kode acak baru.
                    update public.households
                    set invite_code = private.generate_invite_code()
                    where id = old.household_id;
                end if;

                return null;
            end;
            $$;

            revoke execute on function private.rotate_invite_code() from public, anon, authenticated;

            create trigger household_members_rotate_invite_code
                after delete on public.household_members
                for each row execute function private.rotate_invite_code();
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            drop trigger if exists household_members_rotate_invite_code on public.household_members;
            drop function if exists private.rotate_invite_code();
        SQL);
    }
};
