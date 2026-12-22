<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Bahan yang sama dari batch yang sama tidak lagi menjadi baris kulkas baru.
 *
 * 1. Trigger: bila quantity naik (stok ditambah atau diedit), initial_quantity ikut naik sebesar selisihnya.
 *    Jumlah yang sudah terpakai (initial - quantity) tetap sama, jadi nilai waste price x quantity / initial
 *    tidak pernah lebih dari 100% harga. Sebelumnya edit 10 -> 12 membuat waste 120% harga.
 *    Kolom yang diubah trigger tidak butuh grant update, jadi initial_quantity tetap tidak bisa diisi client.
 *
 * 2. RPC public.add_food_items: tiap bahan digabung ke baris "tersedia" yang identik (nama tanpa beda huruf,
 *    satuan, kulkas, dan tanggal kedaluwarsa sama); selain itu baris baru. Tanggal kedaluwarsa berbeda
 *    tetap baris terpisah karena itu batch berbeda yang harus dipakai lebih dulu.
 *    Satu panggilan = satu transaksi: semua bahan tersimpan atau tidak sama sekali.
 *    security invoker: RLS, grant kolom, trigger kapasitas dan log aktivitas food_items tetap berlaku.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            create or replace function private.raise_food_item_initial_quantity()
            returns trigger
            language plpgsql
            set search_path = ''
            as $$
            begin
                if new.quantity > old.quantity then
                    new.initial_quantity := old.initial_quantity + (new.quantity - old.quantity);
                end if;

                return new;
            end;
            $$;

            revoke execute on function private.raise_food_item_initial_quantity() from public, anon, authenticated;

            create trigger food_items_raise_initial_quantity
                before update of quantity on public.food_items
                for each row execute function private.raise_food_item_initial_quantity();

            create or replace function public.add_food_items(p_household_id bigint, p_items jsonb)
            returns bigint[]
            language plpgsql
            volatile
            security invoker
            set search_path = ''
            as $$
            declare
                r public.food_items;
                v_id bigint;
                v_ids bigint[] := '{}';
            begin
                -- Dua anggota menyimpan bahan yang sama bersamaan: antre per rumah supaya tidak jadi dua baris.
                perform pg_advisory_xact_lock(hashtext('add_food_items'), p_household_id::integer);

                for r in select * from jsonb_populate_recordset(null::public.food_items, p_items) loop
                    v_id := null;

                    select f.id into v_id
                    from public.food_items f
                    where f.household_id = p_household_id
                      and f.status = 'tersedia'
                      and f.unit = r.unit
                      and lower(btrim(f.name)) = lower(btrim(r.name))
                      and f.fridge_id is not distinct from r.fridge_id
                      and f.expires_at is not distinct from r.expires_at
                    order by f.id
                    limit 1
                    for update;

                    if v_id is not null then
                        update public.food_items f
                        set quantity = f.quantity + r.quantity,
                            price = case when f.price is null and r.price is null then null
                                         else coalesce(f.price, 0) + coalesce(r.price, 0) end,
                            weight_grams = case when f.weight_grams is null and r.weight_grams is null then null
                                                else coalesce(f.weight_grams, 0) + coalesce(r.weight_grams, 0) end
                        where f.id = v_id;
                    else
                        insert into public.food_items
                            (household_id, name, category, quantity, unit, weight_grams, price,
                             purchased_at, expires_at, input_source, fridge_id)
                        values
                            (p_household_id, btrim(r.name), r.category, r.quantity, r.unit, r.weight_grams, r.price,
                             r.purchased_at, r.expires_at, r.input_source, r.fridge_id)
                        returning id into v_id;
                    end if;

                    v_ids := v_ids || v_id;
                end loop;

                return v_ids;
            end;
            $$;

            revoke execute on function public.add_food_items(bigint, jsonb) from public, anon;
            grant execute on function public.add_food_items(bigint, jsonb) to authenticated;

            notify pgrst, 'reload schema';
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                drop function if exists public.add_food_items(bigint, jsonb);
                drop trigger if exists food_items_raise_initial_quantity on public.food_items;
                drop function if exists private.raise_food_item_initial_quantity();
            SQL);
        }
    }
};
