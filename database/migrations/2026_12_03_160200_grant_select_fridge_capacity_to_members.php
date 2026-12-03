<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Anggota rumah boleh membaca fridge_capacity.
 *
 * public.households memakai grant per kolom. Migration kapasitas hanya memberi insert dan update
 * pada fridge_capacity, sehingga select households(id,name,fridge_capacity) ditolak Postgres
 * (permission denied) dan setiap login baru berakhir 500. Baris tetap dibatasi policy select
 * households (hanya anggota rumah itu).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            grant select (fridge_capacity) on public.households to authenticated;

            notify pgrst, 'reload schema';
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            revoke select (fridge_capacity) on public.households from authenticated;

            notify pgrst, 'reload schema';
        SQL);
    }
};
