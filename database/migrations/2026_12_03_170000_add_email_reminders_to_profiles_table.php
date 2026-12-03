<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pilihan user untuk menerima email pengingat (harian dan mingguan) dari Edge Function daily-reminder.
 * User hanya bisa mengubah miliknya sendiri lewat policy update profiles yang sudah ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->boolean('email_reminders')->default(true);
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            grant update (email_reminders) on public.profiles to authenticated;
            notify pgrst, 'reload schema';
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('revoke update (email_reminders) on public.profiles from authenticated;');
        }

        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn('email_reminders');
        });
    }
};
