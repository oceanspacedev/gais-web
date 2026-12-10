<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Dulu mengisi pengaturan "pwa" milik paket tomatophp/filament-pwa lewat spatie/laravel-settings.
 * Paket itu sudah dilepas dan tidak ada kode yang membaca nilainya, jadi migrasi ini
 * sengaja kosong. Berkasnya dipertahankan untuk database yang sudah menjalankannya.
 */
return new class extends Migration
{
    public function up(): void {}
};
