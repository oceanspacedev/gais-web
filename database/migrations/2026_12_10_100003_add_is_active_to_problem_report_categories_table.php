<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saklar Aktif untuk lokasi/cakupan laporan gangguan, seperti pada tipe
 * pengajuan: yang nonaktif tidak bisa dipilih untuk laporan baru, tetapi tetap
 * menjadi label laporan lamanya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('problem_report_categories', function (Blueprint $table): void {
            $table->boolean('is_active')->default(true)->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('problem_report_categories', function (Blueprint $table): void {
            $table->dropColumn('is_active');
        });
    }
};
