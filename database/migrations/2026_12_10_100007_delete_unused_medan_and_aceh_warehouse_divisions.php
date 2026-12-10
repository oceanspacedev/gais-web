<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * GUDANG MEDAN dan GUDANG ACEH adalah divisi lama dari area CV MAJU TECNOLOGI
 * yang tanpa akun dan tanpa pengajuan (gudang Medan memakai GUDANG MEDAN - PT
 * MSI), jadi di Rekap per Divisi keduanya hanya kolom kosong. Keduanya dihapus
 * dengan soft delete, sehingga masih bisa dipulihkan dari menu Division.
 *
 * Migrasi sebelumnya sudah memindahkan keduanya ke area PT MEDIA SELULAR
 * INDONESIA bersama divisi lain, jadi di sanalah keduanya dicari.
 *
 * Divisi yang ternyata masih dipakai dibiarkan: punya user, pengajuan, laporan
 * gangguan, approver, cakupan pengajuan, atau menjadi divisi PIC sebuah tipe
 * pengajuan.
 */
return new class extends Migration
{
    private const AREA = 'PT MEDIA SELULAR INDONESIA';

    private const DIVISIONS = ['GUDANG MEDAN', 'GUDANG ACEH'];

    /** @var array<string, string> tabel => kolom yang menunjuk divisi */
    private const REFERENCES = [
        'users' => 'division_id',
        'item_requests' => 'division_id',
        'problem_reports' => 'division_id',
        'division_approvers' => 'division_id',
        'item_request_scopes' => 'division_id',
        'item_request_types' => 'pic_division_id',
    ];

    public function up(): void
    {
        foreach ($this->divisions()->whereNull('deleted_at')->pluck('id') as $divisionId) {
            if ($this->isUnused((int) $divisionId)) {
                DB::table('divisions')->where('id', $divisionId)->update(['deleted_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        $this->divisions()->whereNotNull('deleted_at')->update(['deleted_at' => null, 'updated_at' => now()]);
    }

    private function divisions(): Builder
    {
        return DB::table('divisions')
            ->whereIn('name', self::DIVISIONS)
            ->whereIn('area_id', DB::table('areas')->where('name', self::AREA)->select('id'));
    }

    private function isUnused(int $divisionId): bool
    {
        foreach (self::REFERENCES as $table => $column) {
            if (DB::table($table)->where($column, $divisionId)->exists()) {
                return false;
            }
        }

        return true;
    }
};
