<?php

use App\Models\Division;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Ari Saputra (TEAM LEADER LOGISTIK, gudang CV TOP) menjadi cadangan Bu Dian
 * (DIAN FATMAWATI): ikut menyetujui ATK dari area TOP dan MKLI-DEPO bila Bu
 * Dian berhalangan. Keduanya bisa menyetujui; siapa yang lebih dulu, itu yang
 * tercatat.
 *
 * Persetujuan jumlah mengikuti cakupan divisi (item_request_scopes WHM), jadi
 * Ari dibuat sama persis seperti Bu Dian: masuk divisi WHM dan memegang role
 * executor yang sudah ada. Akses hanya lewat role, tanpa izin yang ditempel
 * langsung ke akun, dan tanpa mengubah cakupan divisi.
 *
 * Divisinya dipindah dari DEPO-CRB-HO (hasil pemetaan user gudang WMS), jadi
 * pengajuan Ari berikutnya tercatat atas divisi WHM. Pengajuan lamanya tetap
 * atas divisi saat dibuat.
 *
 * Ari dicari lewat nomor karyawan Talenta, bukan id, karena id user di
 * production bisa berbeda. Data yang tidak ditemukan dilewati.
 */
return new class extends Migration
{
    private const GUARD = 'web';

    private const ROLE = 'executor';

    private const EMPLOYEE_ID = '2018.10.06.02';

    private const DIVISION = 'WHM';

    /** Divisi Ari sebelum migrasi ini (pemetaan user gudang WMS). */
    private const PREVIOUS_DIVISION = 'DEPO-CRB-HO';

    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        DB::transaction(function (): void {
            $ari = $this->ari();

            if ($ari === null) {
                return;
            }

            $division = Division::query()->where('name', self::DIVISION)->first();

            if ($division !== null) {
                $ari->forceFill(['division_id' => $division->id])->save();
            }

            $role = Role::query()->where('name', self::ROLE)->where('guard_name', self::GUARD)->first();

            if ($role !== null) {
                $ari->assignRole($role);
            }
        });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        DB::transaction(function (): void {
            $ari = $this->ari();

            if ($ari === null) {
                return;
            }

            $division = Division::query()->where('name', self::DIVISION)->first();

            if ($division !== null && (int) $ari->division_id === (int) $division->id) {
                $previous = Division::query()->where('name', self::PREVIOUS_DIVISION)->first();
                $ari->forceFill(['division_id' => $previous?->id])->save();
            }

            // Sebelum migrasi ini Ari hanya pemohon (role requester dari pemetaan gudang).
            if ($ari->hasRole(self::ROLE)) {
                $ari->removeRole(self::ROLE);
            }
        });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    private function ari(): ?User
    {
        return User::query()->where('employee_id', self::EMPLOYEE_ID)->first();
    }
};
