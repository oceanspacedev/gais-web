<?php

use App\Models\Area;
use App\Models\Division;
use App\Models\ItemRequestScope;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Semua pengajuan dari toko Retail (area RETAIL dan RETAIL (2), semua tipe) wajib
 * disetujui Indah (LAELANA SITI NURINDAH, STAFF RETAIL STORE) sebelum diproses GA,
 * sama seperti gudang: Bu Dian (role executor, divisi WHM) menyetujui ATK area
 * TOP dan MKLI-DEPO lewat cakupan divisi WHM.
 *
 *  - Indah masuk divisi RETAIL (area HO) dan memegang role executor yang sudah
 *    ada, sama seperti Bu Dian. Akses diatur lewat role saja (terlihat di menu
 *    Pengguna), tanpa izin yang ditempel langsung ke akun;
 *  - divisi RETAIL mendapat cakupan semua tipe untuk kedua area Retail yang
 *    "menyetujui jumlah". Anggota divisi tanpa izin ApproveManager (mis. akun
 *    bersama RETAIL) tetap tidak bisa menyetujui.
 *
 * Indah dicari lewat nomor karyawan Talenta lalu email, bukan id, karena id
 * user di production bisa berbeda. Data yang tidak ditemukan dilewati.
 */
return new class extends Migration
{
    private const GUARD = 'web';

    private const ROLE = 'executor';

    private const EMPLOYEE_ID = '2015.11.23.02';

    private const EMAIL = 'indah@completeselular.com';

    private const DIVISION = 'RETAIL';

    private const AREAS = ['RETAIL', 'RETAIL (2)'];

    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        DB::transaction(function (): void {
            $role = Role::query()->where('name', self::ROLE)->where('guard_name', self::GUARD)->first();
            $division = $this->division();
            $indah = $this->indah();

            if ($indah !== null) {
                if ($division !== null && $indah->division_id === null) {
                    $indah->forceFill(['division_id' => $division->id])->save();
                }

                if ($role !== null) {
                    $indah->assignRole($role);
                }
            }

            if ($division === null) {
                return;
            }

            // Tipe kosong = semua tipe pengajuan dari area tersebut.
            foreach (Area::query()->whereIn('name', self::AREAS)->get() as $area) {
                ItemRequestScope::query()->updateOrCreate(
                    ['division_id' => $division->id, 'item_request_type_id' => null, 'area_id' => $area->id],
                    ['approves_quantity' => true],
                );
            }
        });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        DB::transaction(function (): void {
            $division = $this->division();

            if ($division !== null) {
                ItemRequestScope::query()
                    ->where('division_id', $division->id)
                    ->whereNull('item_request_type_id')
                    ->whereIn('area_id', Area::query()->whereIn('name', self::AREAS)->select('id'))
                    ->delete();
            }

            $indah = $this->indah();

            if ($indah !== null && $division !== null && (int) $indah->division_id === (int) $division->id) {
                $indah->forceFill(['division_id' => null])->save();
            }

            // Sebelum migrasi ini Indah belum memegang role apa pun.
            if ($indah?->hasRole(self::ROLE)) {
                $indah->removeRole(self::ROLE);
            }
        });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    private function indah(): ?User
    {
        return User::query()->where('employee_id', self::EMPLOYEE_ID)->first()
            ?? User::query()->where('email', self::EMAIL)->first();
    }

    private function division(): ?Division
    {
        return Division::query()->where('name', self::DIVISION)->first();
    }
};
