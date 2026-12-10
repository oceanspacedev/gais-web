<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saklar WhatsApp laporan gangguan baru (ke PIC lokasi/cakupan dan pelapor) di
 * Pengaturan > Notifikasi WA, di samping saklar pengingat sewa, asuransi, dan
 * cutoff pengajuan. Notifikasi lonceng di panel tidak mengikuti saklar ini.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_notification_settings', function (Blueprint $table): void {
            $table->boolean('notify_problem_report')->default(true)->after('request_cutoff_days_before');
        });
    }

    public function down(): void
    {
        Schema::table('wa_notification_settings', function (Blueprint $table): void {
            $table->dropColumn('notify_problem_report');
        });
    }
};
