<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CV MAJU TECNOLOGI sudah bubar dan digantikan PT MEDIA SELULAR INDONESIA
 * (MSI), dan semua divisinya sudah berada di area MSI. Dua divisi masih memuat
 * nama perusahaan lama, yang tampil sebagai judul kolom Rekap per Divisi dan
 * di label divisi pada pengajuan. Nama perusahaannya diganti "PT MSI", seperti
 * divisi MSI lain (mis. GUDANG MEDAN - PT MSI).
 *
 * Hanya namanya yang berubah: divisinya tetap record yang sama, jadi akun,
 * pengajuan, dan laporan lama ikut menampilkan nama baru.
 *
 * Divisi dilewati bila nama barunya sudah dipakai divisi lain, termasuk yang
 * ada di Sampah, karena index unik nama ikut menghitungnya.
 */
return new class extends Migration
{
    /** @var array<string, string> nama lama => nama baru */
    private const NAMES = [
        'GUDANG PRIMA CENTER - CV MAJU TECNOLOGI' => 'GUDANG PRIMA CENTER - PT MSI',
        'CV MAJU HO JAKARTA' => 'PT MSI HO JAKARTA',
    ];

    public function up(): void
    {
        $this->rename(self::NAMES);
    }

    public function down(): void
    {
        $this->rename(array_flip(self::NAMES));
    }

    /**
     * @param  array<string, string>  $names  nama sekarang => nama pengganti
     */
    private function rename(array $names): void
    {
        foreach ($names as $from => $to) {
            if (DB::table('divisions')->where('name', $to)->exists()) {
                continue;
            }

            DB::table('divisions')->where('name', $from)->update(['name' => $to, 'updated_at' => now()]);
        }
    }
};
