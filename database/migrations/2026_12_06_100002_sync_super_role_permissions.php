<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Role super admin harus memegang semua izin (lihat perintah
     * permissions:sync-super-role). Pada instalasi baru role itu baru dibuat
     * oleh seeder, jadi di sana tidak ada yang perlu disinkronkan.
     */
    public function up(): void
    {
        if (! Schema::hasTable('roles') || ! DB::table('roles')->where('name', User::superAdminRoleName())->exists()) {
            return;
        }

        if (Artisan::call('permissions:sync-super-role') !== 0) {
            throw new RuntimeException('permissions:sync-super-role gagal: '.trim(Artisan::output()));
        }
    }

    public function down(): void
    {
        // Izin yang sudah diberikan tidak dicabut.
    }
};
