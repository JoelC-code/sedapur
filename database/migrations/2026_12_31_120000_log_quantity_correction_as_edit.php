<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Jumlah yang dikoreksi lebih kecil di form edit dicatat sebagai "diubah", bukan "dipakai".
 *
 * Sebelumnya salah ketik 10 -> 5 tampil di /riwayat sebagai "Dipakai 5". Sekarang "dipakai" hanya dicatat
 * bila transaksinya ditandai use_food_item lewat setting sedapur.using_item; selain itu masuk cabang
 * "diubah" ("Jumlah 10 butir → 5 butir"). Bagian lain fungsi tidak berubah. Riwayat lama tidak diubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            create or replace function private.log_food_item_activity()
            returns trigger
            language plpgsql
            security definer
            set search_path = ''
            as $$
            declare
                v_action text;
                v_note text;
                v_days_late int;
                v_value numeric;
            begin
                if tg_op = 'INSERT' then
                    v_action := 'ditambah';
                    v_note := case new.input_source
                                  when 'scan_struk' then 'Scan struk'
                                  when 'scan_kulkas' then 'Scan kulkas'
                                  else 'Input manual'
                              end || ' · ' || private.format_quantity(new.quantity, new.unit);

                -- Abaikan update yang tidak mengubah data bahan (misalnya hanya updated_at).
                elsif (new.name, new.category, new.quantity, new.unit, new.weight_grams, new.price,
                       new.purchased_at, new.expires_at, new.status)
                      is not distinct from
                      (old.name, old.category, old.quantity, old.unit, old.weight_grams, old.price,
                       old.purchased_at, old.expires_at, old.status) then
                    return null;

                elsif new.status is distinct from old.status and new.status in ('dimasak', 'dibuang') then
                    v_action := new.status;

                    if new.status = 'dimasak' then
                        v_note := 'Bahan sudah habis';
                    else
                        v_note := 'Sisa ' || private.format_quantity(new.quantity, new.unit);
                        v_days_late := (now() at time zone 'Asia/Jakarta')::date - new.expires_at;
                        if v_days_late > 0 then
                            v_note := v_note || ' · lewat ' || v_days_late || ' hari';
                        end if;
                        -- Nilai yang terbuang = harga x porsi yang tersisa.
                        v_value := round(new.price * new.quantity / nullif(new.initial_quantity, 0));
                        if v_value > 0 then
                            v_note := v_note || ' · Rp ' || replace(to_char(v_value, 'FM999,999,999'), ',', '.');
                        end if;
                    end if;

                elsif new.status is distinct from old.status then
                    v_action := 'diubah';
                    v_note := 'Dikembalikan ke kulkas';

                -- Hanya jumlah yang turun: pemakaian sebagian (RPC use_food_item).
                elsif new.quantity < old.quantity
                      and current_setting('sedapur.using_item', true) = 'on'
                      and (new.name, new.category, new.unit, new.weight_grams, new.price, new.purchased_at, new.expires_at)
                          is not distinct from
                          (old.name, old.category, old.unit, old.weight_grams, old.price, old.purchased_at, old.expires_at) then
                    v_action := 'dipakai';
                    v_note := 'Dipakai ' || private.format_quantity(old.quantity - new.quantity, new.unit)
                              || ' · sisa ' || private.format_quantity(new.quantity, new.unit);

                else
                    v_action := 'diubah';
                    v_note := concat_ws(' · ',
                        case when new.name is distinct from old.name
                             then 'Nama ' || old.name || ' → ' || new.name end,
                        case when (new.quantity, new.unit) is distinct from (old.quantity, old.unit)
                             then 'Jumlah ' || private.format_quantity(old.quantity, old.unit)
                                  || ' → ' || private.format_quantity(new.quantity, new.unit) end,
                        case when new.expires_at is distinct from old.expires_at
                             then 'Kedaluwarsa ' || coalesce(to_char(old.expires_at, 'DD/MM'), '-')
                                  || ' → ' || coalesce(to_char(new.expires_at, 'DD/MM'), '-') end
                    );
                    if v_note = '' then
                        v_note := 'Detail bahan diperbarui';
                    end if;
                end if;

                insert into public.activity_logs (household_id, food_item_id, actor_id, action, item_name, description)
                values (new.household_id, new.id, (select auth.uid()), v_action, new.name, left(v_note, 200));

                return null;
            end;
            $$;
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            create or replace function private.log_food_item_activity()
            returns trigger
            language plpgsql
            security definer
            set search_path = ''
            as $$
            declare
                v_action text;
                v_note text;
                v_days_late int;
                v_value numeric;
            begin
                if tg_op = 'INSERT' then
                    v_action := 'ditambah';
                    v_note := case new.input_source
                                  when 'scan_struk' then 'Scan struk'
                                  when 'scan_kulkas' then 'Scan kulkas'
                                  else 'Input manual'
                              end || ' · ' || private.format_quantity(new.quantity, new.unit);

                -- Abaikan update yang tidak mengubah data bahan (misalnya hanya updated_at).
                elsif (new.name, new.category, new.quantity, new.unit, new.weight_grams, new.price,
                       new.purchased_at, new.expires_at, new.status)
                      is not distinct from
                      (old.name, old.category, old.quantity, old.unit, old.weight_grams, old.price,
                       old.purchased_at, old.expires_at, old.status) then
                    return null;

                elsif new.status is distinct from old.status and new.status in ('dimasak', 'dibuang') then
                    v_action := new.status;

                    if new.status = 'dimasak' then
                        v_note := 'Bahan sudah habis';
                    else
                        v_note := 'Sisa ' || private.format_quantity(new.quantity, new.unit);
                        v_days_late := (now() at time zone 'Asia/Jakarta')::date - new.expires_at;
                        if v_days_late > 0 then
                            v_note := v_note || ' · lewat ' || v_days_late || ' hari';
                        end if;
                        -- Nilai yang terbuang = harga x porsi yang tersisa.
                        v_value := round(new.price * new.quantity / nullif(new.initial_quantity, 0));
                        if v_value > 0 then
                            v_note := v_note || ' · Rp ' || replace(to_char(v_value, 'FM999,999,999'), ',', '.');
                        end if;
                    end if;

                elsif new.status is distinct from old.status then
                    v_action := 'diubah';
                    v_note := 'Dikembalikan ke kulkas';

                -- Hanya jumlah yang turun: pemakaian sebagian (RPC use_food_item).
                elsif new.quantity < old.quantity
                      and (new.name, new.category, new.unit, new.weight_grams, new.price, new.purchased_at, new.expires_at)
                          is not distinct from
                          (old.name, old.category, old.unit, old.weight_grams, old.price, old.purchased_at, old.expires_at) then
                    v_action := 'dipakai';
                    v_note := 'Dipakai ' || private.format_quantity(old.quantity - new.quantity, new.unit)
                              || ' · sisa ' || private.format_quantity(new.quantity, new.unit);

                else
                    v_action := 'diubah';
                    v_note := concat_ws(' · ',
                        case when new.name is distinct from old.name
                             then 'Nama ' || old.name || ' → ' || new.name end,
                        case when (new.quantity, new.unit) is distinct from (old.quantity, old.unit)
                             then 'Jumlah ' || private.format_quantity(old.quantity, old.unit)
                                  || ' → ' || private.format_quantity(new.quantity, new.unit) end,
                        case when new.expires_at is distinct from old.expires_at
                             then 'Kedaluwarsa ' || coalesce(to_char(old.expires_at, 'DD/MM'), '-')
                                  || ' → ' || coalesce(to_char(new.expires_at, 'DD/MM'), '-') end
                    );
                    if v_note = '' then
                        v_note := 'Detail bahan diperbarui';
                    end if;
                end if;

                insert into public.activity_logs (household_id, food_item_id, actor_id, action, item_name, description)
                values (new.household_id, new.id, (select auth.uid()), v_action, new.name, left(v_note, 200));

                return null;
            end;
            $$;
        SQL);
    }
};
