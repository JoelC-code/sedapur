<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pindahkan jadwal pengingat dari 19.00 ke 17.00 WIB (10.00 UTC), sebelum waktu masak malam.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->reschedule('0 10 * * 1-6', '0 10 * * 0');
    }

    public function down(): void
    {
        $this->reschedule('0 12 * * 1-6', '0 12 * * 0');
    }

    private function reschedule(string $daily, string $weekly): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("select cron.alter_job(jobid, schedule := ?) from cron.job where jobname = 'sedapur-daily-reminder'", [$daily]);
        DB::statement("select cron.alter_job(jobid, schedule := ?) from cron.job where jobname = 'sedapur-weekly-summary'", [$weekly]);
    }
};
