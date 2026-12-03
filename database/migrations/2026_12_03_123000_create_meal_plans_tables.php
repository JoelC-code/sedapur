<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menu mingguan per rumah (public.meal_plans + public.meal_plan_items).
 *
 * - Satu rumah maksimal punya satu rencana per minggu (Senin sebagai week_start).
 * - Tiap slot makan (pagi, siang, malam) menaut ke public.recipes agar detail bahan, langkah,
 *   pencatatan gizi, dan sinkronisasi ke daftar belanja langsung terhubung.
 * - Semua operasi user berjalan lewat Supabase Data API dengan access token user (RLS aktif).
 *
 * Bagian SQL hanya jalan di Postgres. Di SQLite (tes) cukup tabelnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meal_plans', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->uuid('created_by')->nullable()->index();
            $table->date('week_start');
            $table->unsignedSmallInteger('expiring_count')->default(0);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['household_id', 'week_start']);
        });

        Schema::table('recipes', function (Blueprint $table) {
            $table->foreignId('meal_plan_id')->nullable()->constrained('meal_plans')->nullOnDelete();
            $table->index(['household_id', 'meal_plan_id']);
        });

        Schema::create('meal_plan_items', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->foreignId('meal_plan_id')->constrained('meal_plans')->cascadeOnDelete();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recipe_id')->nullable()->constrained('recipes')->nullOnDelete();
            $table->date('meal_date');
            $table->string('meal_time', 10);
            $table->string('title', 120);
            $table->unsignedSmallInteger('calories')->default(0);
            $table->json('priority_ingredients')->nullable();

            $table->unique(['meal_plan_id', 'meal_date', 'meal_time']);
            $table->index(['household_id', 'meal_date']);
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            -- 1. Constraint, foreign key ke Supabase Auth, default ---------------------------

            alter table public.meal_plans
                add constraint meal_plans_expiring_count_check check (expiring_count >= 0),
                add constraint meal_plans_created_by_fkey
                    foreign key (created_by) references auth.users (id) on delete set null,
                alter column created_by set default auth.uid();

            alter table public.meal_plan_items
                add constraint meal_plan_items_meal_time_check
                    check (meal_time in ('pagi', 'siang', 'malam')),
                add constraint meal_plan_items_calories_check check (calories >= 0);

            -- 2. Trigger updated_at ----------------------------------------------------------

            create trigger meal_plans_set_updated_at
                before update on public.meal_plans
                for each row execute function private.set_updated_at();

            -- 3. Row Level Security ----------------------------------------------------------

            alter table public.meal_plans enable row level security;

            create policy "Anggota dapat melihat menu mingguan rumahnya"
                on public.meal_plans for select
                to authenticated
                using ((select private.is_household_member(household_id)));

            create policy "Anggota dapat menambah menu mingguan rumahnya"
                on public.meal_plans for insert
                to authenticated
                with check ((select private.is_household_member(household_id)) and created_by = (select auth.uid()));

            create policy "Anggota dapat mengubah menu mingguan rumahnya"
                on public.meal_plans for update
                to authenticated
                using ((select private.is_household_member(household_id)))
                with check ((select private.is_household_member(household_id)));

            create policy "Anggota dapat menghapus menu mingguan rumahnya"
                on public.meal_plans for delete
                to authenticated
                using ((select private.is_household_member(household_id)));

            alter table public.meal_plan_items enable row level security;

            create policy "Anggota dapat melihat jadwal makan rumahnya"
                on public.meal_plan_items for select
                to authenticated
                using ((select private.is_household_member(household_id)));

            create policy "Anggota dapat menambah jadwal makan rumahnya"
                on public.meal_plan_items for insert
                to authenticated
                with check (
                    (select private.is_household_member(household_id))
                    and exists (
                        select 1 from public.meal_plans mp
                        where mp.id = meal_plan_id and mp.household_id = meal_plan_items.household_id
                    )
                );

            create policy "Anggota dapat mengubah jadwal makan rumahnya"
                on public.meal_plan_items for update
                to authenticated
                using ((select private.is_household_member(household_id)))
                with check ((select private.is_household_member(household_id)));

            create policy "Anggota dapat menghapus jadwal makan rumahnya"
                on public.meal_plan_items for delete
                to authenticated
                using ((select private.is_household_member(household_id)));

            -- 4. Grant per kolom ke authenticated --------------------------------------------

            revoke all on public.meal_plans from anon, authenticated;

            grant select, delete on public.meal_plans to authenticated;
            grant insert (household_id, week_start, expiring_count) on public.meal_plans to authenticated;
            grant update (expiring_count) on public.meal_plans to authenticated;

            revoke all on public.meal_plan_items from anon, authenticated;

            grant select, delete on public.meal_plan_items to authenticated;
            grant insert (meal_plan_id, household_id, recipe_id, meal_date, meal_time, title, calories, priority_ingredients)
                on public.meal_plan_items to authenticated;

            grant insert (meal_plan_id) on public.recipes to authenticated;

            do $$
            begin
                execute format('grant usage on sequence %s to authenticated', pg_get_serial_sequence('public.meal_plans', 'id'));
                execute format('grant usage on sequence %s to authenticated', pg_get_serial_sequence('public.meal_plan_items', 'id'));
            end;
            $$;

            notify pgrst, 'reload schema';
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('meal_plan_items');

        Schema::table('recipes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('meal_plan_id');
        });

        Schema::dropIfExists('meal_plans');
    }
};
