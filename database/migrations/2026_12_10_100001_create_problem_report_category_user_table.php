<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PIC per lokasi/cakupan laporan gangguan (problem_report_categories, dulu
 * "Jenis Gangguan"): staf GA yang diberi tahu setiap ada laporan baru di
 * lokasi/cakupan itu. Diatur di menu Lapor Gangguan > Lokasi / Cakupan, bukan
 * ditulis di kode, karena tiap badan usaha bisa punya GA sendiri.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('problem_report_category_user', function (Blueprint $table): void {
            $table->id();
            // Nama bawaan constraint ini 63 karakter, satu di bawah batas MySQL; dipendekkan.
            $table->foreignId('problem_report_category_id')
                ->constrained(indexName: 'problem_report_category_user_category_foreign')
                ->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['problem_report_category_id', 'user_id'], 'problem_report_category_user_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('problem_report_category_user');
    }
};
