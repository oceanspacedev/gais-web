<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laporan gangguan ditangani GA, jadi pembagian laporan per divisi berdasar
 * jenis gangguan (warisan sumo) tidak dipakai lagi: siapa pun yang memegang
 * "Lihat Data Semua User" melihat semua laporan di badan usaha yang boleh ia
 * akses, dan siapa yang dikabari diatur lewat PIC tiap lokasi/cakupan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('problem_report_scopes');
    }

    /**
     * Hanya struktur tabel yang kembali; baris cakupan lama tidak dipulihkan.
     */
    public function down(): void
    {
        Schema::create('problem_report_scopes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('division_id')->constrained()->cascadeOnDelete();
            $table->foreignId('problem_report_category_id')->constrained()->cascadeOnDelete();
            $table->boolean('excluded')->default(false);
            $table->timestamps();

            $table->unique(['division_id', 'problem_report_category_id'], 'problem_report_scopes_unique');
        });
    }
};
