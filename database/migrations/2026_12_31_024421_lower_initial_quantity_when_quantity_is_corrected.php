<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Jumlah yang dikoreksi lebih kecil di form edit ikut menurunkan initial_quantity.
 *
 * Sebelumnya salah ketik 10 -> 5 dibaca sebagai "5 sudah terpakai": sisa tampil 50% dan uang terbuang
 * hanya setengah harga. Trigger tidak bisa membedakan koreksi dari pemakaian, jadi use_food_item menandai
 * transaksinya lewat setting sedapur.using_item; tanpa tanda itu, perubahan jumlah adalah koreksi.
 *
 * Koreksi: jumlah yang sudah terpakai (initial - quantity) tetap. Satuan ikut diganti (0,5 kg -> 500 g):
 * selisihnya tidak bermakna, jadi yang dipertahankan persentase sisanya.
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
                if current_setting('sedapur.using_item', true) = 'on' then
                    return new;
                end if;

                new.initial_quantity := greatest(new.quantity, case
                    when new.unit is distinct from old.unit
                        then round(old.initial_quantity * new.quantity / old.quantity, 2)
                    else old.initial_quantity + (new.quantity - old.quantity)
                end);

                return new;
            end;
            $$;

            create or replace function public.use_food_item(p_item_id bigint, p_amount numeric)
            returns table (id bigint, quantity numeric, status text)
            language sql
            volatile
            security invoker
            set search_path = ''
            as $$
                select set_config('sedapur.using_item', 'on', true);

                update public.food_items f
                set quantity = case when f.quantity - p_amount > 0 then f.quantity - p_amount else f.quantity end,
                    status = case when f.quantity - p_amount > 0 then f.status else 'dimasak' end
                where f.id = p_item_id
                  and f.status = 'tersedia'
                  and p_amount > 0
                returning f.id, f.quantity, f.status::text;
            $$;
        SQL);
    }

    public function down(): void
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

            create or replace function public.use_food_item(p_item_id bigint, p_amount numeric)
            returns table (id bigint, quantity numeric, status text)
            language sql
            volatile
            security invoker
            set search_path = ''
            as $$
                update public.food_items f
                set quantity = case when f.quantity - p_amount > 0 then f.quantity - p_amount else f.quantity end,
                    status = case when f.quantity - p_amount > 0 then f.status else 'dimasak' end
                where f.id = p_item_id
                  and f.status = 'tersedia'
                  and p_amount > 0
                returning f.id, f.quantity, f.status::text;
            $$;
        SQL);
    }
};
