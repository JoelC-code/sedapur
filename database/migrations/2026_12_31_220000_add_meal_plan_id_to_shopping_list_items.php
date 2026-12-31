<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menandai bahan belanja yang berasal dari menu mingguan, supaya "Buat ulang dengan AI" bisa menghapus
 * belanja menu lama tanpa menyentuh belanja yang ditulis anggota sendiri.
 *
 * - null = ditulis anggota (termasuk semua baris yang sudah ada sebelum migration ini).
 * - Menu dihapus: tanda dikosongkan, barisnya tetap ada. Penghapusan baris dilakukan MealPlanService,
 *   hanya untuk yang belum dicentang.
 * - Nama, jumlah, atau satuan diubah anggota (juga lewat add_shopping_item): tanda dikosongkan, karena
 *   baris itu sudah berisi permintaan anggota.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shopping_list_items', function (Blueprint $table) {
            $table->foreignId('meal_plan_id')->nullable()->index()->constrained('meal_plans')->nullOnDelete();
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            grant insert (meal_plan_id) on public.shopping_list_items to authenticated;

            alter policy "Anggota dapat menambah daftar belanja rumahnya"
                on public.shopping_list_items
                with check (
                    (select private.is_household_member(household_id))
                    and added_by = (select auth.uid())
                    and (
                        meal_plan_id is null
                        or exists (
                            select 1 from public.meal_plans mp
                            where mp.id = meal_plan_id and mp.household_id = shopping_list_items.household_id
                        )
                    )
                );

            create function private.detach_shopping_item_from_menu()
            returns trigger
            language plpgsql
            set search_path = ''
            as $$
            begin
                new.meal_plan_id := null;

                return new;
            end;
            $$;

            revoke execute on function private.detach_shopping_item_from_menu() from public, anon, authenticated;

            create trigger shopping_list_items_detach_from_menu
                before update of name, quantity, unit on public.shopping_list_items
                for each row
                when ((new.name, new.quantity, new.unit) is distinct from (old.name, old.quantity, old.unit))
                execute function private.detach_shopping_item_from_menu();

            notify pgrst, 'reload schema';
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                drop trigger if exists shopping_list_items_detach_from_menu on public.shopping_list_items;
                drop function if exists private.detach_shopping_item_from_menu();

                alter policy "Anggota dapat menambah daftar belanja rumahnya"
                    on public.shopping_list_items
                    with check ((select private.is_household_member(household_id)) and added_by = (select auth.uid()));
            SQL);
        }

        Schema::table('shopping_list_items', function (Blueprint $table) {
            $table->dropForeign(['meal_plan_id']);
            $table->dropIndex(['meal_plan_id']);
            $table->dropColumn('meal_plan_id');
        });
    }
};
