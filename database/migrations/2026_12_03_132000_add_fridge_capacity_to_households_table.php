<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Batas kapasitas maksimal isi kulkas per rumah (jumlah entri bahan berstatus tersedia).
 *
 * - Default 50 bahan agar rumah yang sudah ada langsung punya kapasitas wajar.
 * - Hanya owner yang boleh mengubah fridge_capacity (mengikuti policy update public.households).
 * - Trigger before insert di public.food_items ikut menjaga batas kapasitas di level database.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('households', function (Blueprint $table) {
            $table->unsignedSmallInteger('fridge_capacity')->default(50);
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            alter table public.households
                add constraint households_fridge_capacity_check
                    check (fridge_capacity between 1 and 1000);

            grant insert (fridge_capacity), update (fridge_capacity)
                on public.households to authenticated;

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
                if new.status <> 'tersedia' then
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

            create trigger food_items_check_capacity
                before insert on public.food_items
                for each row
                execute function private.check_fridge_capacity();

            notify pgrst, 'reload schema';
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                drop trigger if exists food_items_check_capacity on public.food_items;
                drop function if exists private.check_fridge_capacity();
            SQL);
        }

        Schema::table('households', function (Blueprint $table) {
            $table->dropColumn('fridge_capacity');
        });
    }
};
