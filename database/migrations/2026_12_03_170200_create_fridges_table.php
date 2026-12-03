<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Satu rumah bisa punya beberapa kulkas (Kulkas dapur, Freezer, Kulkas mini).
 * Bahan menyimpan lokasinya di food_items.fridge_id; kosong berarti belum dipilih.
 * Owner yang menambah dan menghapus kulkas, semua anggota bisa melihat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fridges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->string('name', 40);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['household_id', 'id']);
        });

        Schema::table('food_items', function (Blueprint $table) {
            $table->unsignedBigInteger('fridge_id')->nullable();
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            alter table public.fridges
                add constraint fridges_name_check check (char_length(trim(name)) between 1 and 40);

            -- FK gabungan: kulkas yang dipilih harus milik rumah yang sama dengan bahannya.
            -- Kulkas dihapus: hanya fridge_id yang dikosongkan, bahannya tetap ada.
            alter table public.food_items
                add constraint food_items_fridge_fkey
                foreign key (household_id, fridge_id) references public.fridges (household_id, id)
                on delete set null (fridge_id);

            create index food_items_household_fridge_idx on public.food_items (household_id, fridge_id);

            alter table public.fridges enable row level security;

            create policy "Anggota rumah dapat melihat kulkas"
                on public.fridges for select
                to authenticated
                using ((select private.is_household_member(household_id)));

            create policy "Owner dapat menambah kulkas"
                on public.fridges for insert
                to authenticated
                with check ((select private.is_household_owner(household_id)));

            create policy "Owner dapat mengganti nama kulkas"
                on public.fridges for update
                to authenticated
                using ((select private.is_household_owner(household_id)))
                with check ((select private.is_household_owner(household_id)));

            create policy "Owner dapat menghapus kulkas"
                on public.fridges for delete
                to authenticated
                using ((select private.is_household_owner(household_id)));

            revoke all on public.fridges from anon, authenticated;
            grant select, delete on public.fridges to authenticated;
            grant insert (household_id, name), update (name) on public.fridges to authenticated;

            do $$
            begin
                execute format('grant usage on sequence %s to authenticated', pg_get_serial_sequence('public.fridges', 'id'));
            end;
            $$;

            grant insert (fridge_id), update (fridge_id) on public.food_items to authenticated;

            notify pgrst, 'reload schema';
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                revoke insert (fridge_id), update (fridge_id) on public.food_items from authenticated;
                alter table public.food_items drop constraint if exists food_items_fridge_fkey;
                drop index if exists public.food_items_household_fridge_idx;
            SQL);
        }

        Schema::table('food_items', function (Blueprint $table) {
            $table->dropColumn('fridge_id');
        });

        Schema::dropIfExists('fridges');

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared("notify pgrst, 'reload schema';");
        }
    }
};
