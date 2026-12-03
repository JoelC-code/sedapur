<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kapasitas per kulkas (jumlah bahan), menggantikan satu kapasitas untuk seluruh rumah
     * begitu rumah punya kulkas. Rumah tanpa kulkas tetap memakai households.fridge_capacity.
     */
    public function up(): void
    {
        Schema::table('fridges', function (Blueprint $table) {
            $table->smallInteger('capacity')->default(50);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                alter table public.fridges
                    add constraint fridges_capacity_check check (capacity between 1 and 1000);

                -- Kulkas yang sudah ada mewarisi kapasitas rumahnya, supaya angkanya tidak berubah diam-diam.
                update public.fridges f
                set capacity = least(greatest(h.fridge_capacity, 1), 1000)
                from public.households h
                where h.id = f.household_id;

                -- Policy insert/update owner yang sudah ada tetap berlaku; cukup buka kolomnya.
                grant insert (capacity), update (capacity) on public.fridges to authenticated;

                -- Batas di database ikut per kulkas, sama dengan FoodItemService::capacitySummary().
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

                    -- Bahan yang sudah tersedia hanya dicek lagi bila pindah ke kulkas lain.
                    if tg_op = 'UPDATE' and old.status = 'tersedia'
                       and (new.fridge_id is null or new.fridge_id is not distinct from old.fridge_id) then
                        return new;
                    end if;

                    if new.fridge_id is not null then
                        select f.capacity into v_capacity
                        from public.fridges f
                        where f.id = new.fridge_id and f.household_id = new.household_id;

                        select count(*)::int into v_used
                        from public.food_items i
                        where i.household_id = new.household_id
                          and i.fridge_id = new.fridge_id
                          and i.status = 'tersedia';
                    else
                        select sum(f.capacity)::int into v_capacity
                        from public.fridges f
                        where f.household_id = new.household_id;

                        if v_capacity is null then
                            select h.fridge_capacity into v_capacity
                            from public.households h
                            where h.id = new.household_id;
                        end if;

                        select count(*)::int into v_used
                        from public.food_items i
                        where i.household_id = new.household_id
                          and i.status = 'tersedia';
                    end if;

                    if v_capacity is null then
                        return new;
                    end if;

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
                    before insert or update of status, fridge_id on public.food_items
                    for each row
                    execute function private.check_fridge_capacity();

                notify pgrst, 'reload schema';
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                -- Kembali ke batas satu kapasitas per rumah (versi 2026_12_03_160100).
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

                drop trigger if exists food_items_check_capacity on public.food_items;

                create trigger food_items_check_capacity
                    before insert or update of status on public.food_items
                    for each row
                    execute function private.check_fridge_capacity();

                revoke insert (capacity), update (capacity) on public.fridges from authenticated;
                alter table public.fridges drop constraint if exists fridges_capacity_check;
            SQL);
        }

        Schema::table('fridges', function (Blueprint $table) {
            $table->dropColumn('capacity');
        });
    }
};
