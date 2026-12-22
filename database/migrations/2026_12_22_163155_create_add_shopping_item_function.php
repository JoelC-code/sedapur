<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * RPC public.add_shopping_item: menambah bahan yang sudah ada di daftar belanja menambah jumlahnya,
 * bukan membuat baris baru ("Telur 10 butir" + "telur 5 butir" = "Telur 15 butir").
 *
 * Cocok bila nama sama (tanpa beda huruf besar/kecil dan spasi di ujung), satuan sama, dan belum dicentang.
 * Satuan berbeda tetap baris terpisah karena jumlahnya tidak bisa dijumlahkan.
 *
 * Tidak memakai unique index + on conflict: daftar belanja live mungkin sudah punya baris kembar,
 * sehingga index itu gagal dibuat. Advisory lock per rumah menggantikan jaminannya: dua anggota yang
 * menambah bahan yang sama bersamaan tidak membuat dua baris.
 *
 * security invoker: berjalan sebagai user pemanggil, jadi RLS dan grant kolom shopping_list_items tetap
 * berlaku. Rumah orang lain menghasilkan error RLS saat insert, bukan baris baru.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            create or replace function public.add_shopping_item(p_household_id bigint, p_name text, p_quantity numeric, p_unit text)
            returns bigint
            language plpgsql
            volatile
            security invoker
            set search_path = ''
            as $$
            declare
                v_id bigint;
            begin
                perform pg_advisory_xact_lock(hashtext('add_shopping_item'), p_household_id::integer);

                select s.id into v_id
                from public.shopping_list_items s
                where s.household_id = p_household_id
                  and not s.is_checked
                  and s.unit = p_unit
                  and lower(btrim(s.name)) = lower(btrim(p_name))
                order by s.id
                limit 1
                for update;

                if v_id is not null then
                    update public.shopping_list_items
                    set quantity = quantity + p_quantity
                    where id = v_id;

                    return v_id;
                end if;

                insert into public.shopping_list_items (household_id, name, quantity, unit)
                values (p_household_id, btrim(p_name), p_quantity, p_unit)
                returning id into v_id;

                return v_id;
            end;
            $$;

            revoke execute on function public.add_shopping_item(bigint, text, numeric, text) from public, anon;
            grant execute on function public.add_shopping_item(bigint, text, numeric, text) to authenticated;

            notify pgrst, 'reload schema';
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('drop function if exists public.add_shopping_item(bigint, text, numeric, text);');
        }
    }
};
