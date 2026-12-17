<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * CV MAJU TECNOLOGI sudah bubar dan digantikan PT MEDIA SELULAR INDONESIA
 * (MSI), tetapi gudangnya masih terbelah di dua area sejak sumo: gudang lama di
 * area "CV MAJU TECNOLOGI", gudang yang dibuat sesudahnya (mis. GUDANG MEDAN -
 * PT MSI) di area "PT MEDIA SELULAR INDONESIA". Rekap per Divisi ditarik per
 * area, jadi tidak ada satu rekap yang memuat semua gudang.
 *
 * Area CV MAJU TECNOLOGI dilebur ke area PT MEDIA SELULAR INDONESIA:
 *  - semua divisinya pindah ke area MSI;
 *  - cakupan pengajuan (item_request_scopes) yang menunjuk area lama ikut
 *    menunjuk area MSI, supaya divisi yang melihat dan memproses pengajuan
 *    gudang tetap sama. Divisi yang sudah punya cakupan yang sama untuk area
 *    MSI tidak diberi baris kedua: baris area lama dihapus;
 *  - area lama dihapus (soft delete) sehingga tidak bisa dipilih lagi di rekap
 *    maupun di form Division, dan masih bisa dipulihkan dari menu Area.
 *
 * Area hanya pengelompokan rekap dan cakupan pengajuan, bukan badan usaha:
 * akun, badan usaha, dan pengajuan tidak diubah.
 *
 * Divisinya diambil dari isi area saat migrasi berjalan, bukan dari daftar
 * nama. Bila salah satu area tidak ada (atau area tujuan sudah dihapus), tidak
 * ada yang diubah.
 */
return new class extends Migration
{
    private const SOURCE_AREA = 'CV MAJU TECNOLOGI';

    private const TARGET_AREA = 'PT MEDIA SELULAR INDONESIA';

    public function up(): void
    {
        $target = DB::table('areas')->where('name', self::TARGET_AREA)->whereNull('deleted_at')->value('id');
        $source = DB::table('areas')->where('name', self::SOURCE_AREA)->value('id');

        if ($target === null || $source === null) {
            return;
        }

        DB::transaction(function () use ($source, $target): void {
            DB::table('divisions')
                ->where('area_id', $source)
                ->update(['area_id' => $target, 'updated_at' => now()]);

            $this->moveScopes((int) $source, (int) $target);

            DB::table('areas')
                ->where('id', $source)
                ->whereNull('deleted_at')
                ->update(['deleted_at' => now(), 'updated_at' => now()]);
        });
    }

    /**
     * Tidak dipulihkan: sesudah dilebur, divisi dan cakupan asal area CV MAJU
     * TECNOLOGI tidak bisa dibedakan lagi dari milik area tujuan. Bila perlu,
     * pulihkan areanya dari menu Area lalu pindahkan divisi lewat menu Division.
     */
    public function down(): void {}

    private function moveScopes(int $source, int $target): void
    {
        foreach (DB::table('item_request_scopes')->where('area_id', $source)->orderBy('id')->get() as $scope) {
            $alreadyCoversTarget = DB::table('item_request_scopes')
                ->where('division_id', $scope->division_id)
                ->where('area_id', $target)
                ->where(fn (Builder $query): Builder => $scope->item_request_type_id === null
                    ? $query->whereNull('item_request_type_id')
                    : $query->where('item_request_type_id', $scope->item_request_type_id))
                ->exists();

            if ($alreadyCoversTarget) {
                DB::table('item_request_scopes')->where('id', $scope->id)->delete();

                continue;
            }

            DB::table('item_request_scopes')
                ->where('id', $scope->id)
                ->update(['area_id' => $target, 'updated_at' => now()]);
        }
    }
};
