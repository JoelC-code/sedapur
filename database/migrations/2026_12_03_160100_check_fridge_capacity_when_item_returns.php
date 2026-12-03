<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Batas kapasitas kulkas juga dicek saat bahan kembali berstatus tersedia.
 *
 * Trigger food_items_check_capacity tadinya hanya jalan before insert, sehingga anggota bisa
 * mengubah status bahan dimasak/dibuang kembali ke tersedia lewat Data API dan melewati batas
 * (mis. 51/50). Sekarang trigger juga jalan before update of status; bahan yang memang sudah
 * tersedia tidak dihitung ulang, jadi update biasa (nama, jumlah) tidak pernah ditolak.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            create or replace function private.check_fridge_capacity()
            returns trigger
            language plpgsql
            security definer
            set search_path = ''
            as $$
            declare
                v_capacity integer;
                v_used integer;
            begin
                -- Hanya bahan yang baru masuk ke kulkas yang menambah isi.
                if new.status <> 'tersedia' or (tg_op = 'UPDATE' and old.status = 'tersedia') then
                    return new;
                end if;

                select h.fridge_capacity into v_capacity
                from public.households h
                where h.id = new.household_id;

                if v_capacity is null then
                    return new;
                end if;

                select count(*)::int into v_used
                from public.food_items f
                where f.household_id = new.household_id
                  and f.status = 'tersedia';

                if v_used >= v_capacity then
                    raise exception 'Kapasitas kulkas sudah penuh (%/% bahan).', v_used, v_capacity
                        using errcode = 'P0003';
                end if;

                return new;
            end;
            $$;

            revoke execute on function private.check_fridge_capacity() from public, anon, authenticated;

            drop trigger if exists food_items_check_capacity on public.food_items;

            create trigger food_items_check_capacity
                before insert or update of status on public.food_items
                for each row
                execute function private.check_fridge_capacity();
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            drop trigger if exists food_items_check_capacity on public.food_items;

            create trigger food_items_check_capacity
                before insert on public.food_items
                for each row
                execute function private.check_fridge_capacity();
        SQL);
    }
};
