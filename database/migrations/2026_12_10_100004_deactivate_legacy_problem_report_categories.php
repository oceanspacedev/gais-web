<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lapor Gangguan berganti skema: dari jenis gangguan sumo (KOMPUTER, LAPTOP,
 * ..., UMUM) ke lokasi/cakupan ber-PIC GA. Jenis lama cukup dinonaktifkan:
 * tidak muncul saat membuat laporan baru, sedangkan laporan lama tetap
 * menampilkan jenisnya.
 *
 * Baris lama dikenali dari belum adanya PIC, bukan dari daftar nama, karena PIC
 * baru ada di skema lokasi/cakupan. Jadi isi master apa pun di tiap environment
 * ikut tertangani, dan lokasi/cakupan yang sudah diberi PIC tidak disentuh.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->withoutPic()
            ->where('is_active', true)
            ->update(['is_active' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        $this->withoutPic()
            ->where('is_active', false)
            ->update(['is_active' => true, 'updated_at' => now()]);
    }

    private function withoutPic(): Builder
    {
        return DB::table('problem_report_categories')
            ->whereNotIn('id', DB::table('problem_report_category_user')->select('problem_report_category_id'));
    }
};
