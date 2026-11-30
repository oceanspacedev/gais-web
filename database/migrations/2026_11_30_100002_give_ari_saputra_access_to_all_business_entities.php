<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;

/**
 * Lanjutan "Ari Saputra cadangan Bu Dian": Bu Dian memegang akses semua badan
 * usaha, Ari baru badan usahanya sendiri (CV TOP SELULAR). Akibatnya Ari hanya
 * melihat sebagian gudang dalam cakupan WHM. Ari kini juga memegang akses semua
 * badan usaha, jadi pengajuan yang ia lihat dan setujui sama dengan Bu Dian.
 *
 * Ari dicari lewat nomor karyawan Talenta, bukan id, karena id user di
 * production bisa berbeda. Data yang tidak ditemukan dilewati.
 */
return new class extends Migration
{
    private const EMPLOYEE_ID = '2018.10.06.02';

    public function up(): void
    {
        $this->ari()?->forceFill(['access_all_business_entities' => true])->save();
    }

    public function down(): void
    {
        // Sebelum migrasi ini Ari hanya melihat badan usahanya sendiri.
        $this->ari()?->forceFill(['access_all_business_entities' => false])->save();
    }

    private function ari(): ?User
    {
        return User::query()->where('employee_id', self::EMPLOYEE_ID)->first();
    }
};
