<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Role super admin tidak punya jalan pintas di Gate: ia hanya bisa melakukan
 * apa yang izinnya dicentang. Perintah ini membuat izin yang dikenal aplikasi
 * (resource, halaman, widget, dan izin custom Shield) lalu memberikan semua
 * izin ke role super admin. Aman dijalankan ulang; role lain tidak disentuh
 * dan tidak ada izin yang dilepas. File policy tidak dibuat atau diubah.
 */
class SyncSuperRolePermissions extends Command
{
    protected $signature = 'permissions:sync-super-role';

    protected $description = 'Buat izin yang belum ada dan berikan semua izin ke role super admin';

    public function handle(): int
    {
        // Dibaca lebih dulu: katalog memuat ulang config Shield bila config di-cache.
        $catalog = PermissionCatalog::names();
        $name = User::superAdminRoleName();
        $guard = PermissionCatalog::guard();
        $role = Role::query()->where('name', $name)->where('guard_name', $guard)->first();

        if ($role === null) {
            $this->error("Role '{$name}' (guard {$guard}) tidak ditemukan.");

            return self::FAILURE;
        }

        $permissions = fn () => Permission::query()->where('guard_name', $guard);
        $existing = $permissions()->count();
        $held = $role->permissions()->count();

        // Baris dibuat langsung dari katalog yang sama dengan permissions:prune-stale.
        // shield:generate tidak dipanggil, jadi policy tidak dibuat atau diubah.
        // firstOrCreate: di MySQL nama yang hanya beda huruf besar-kecil dianggap sama oleh index unik.
        // Baris seperti itu tidak memberi izin katalognya (Spatie membandingkan nama secara persis), jadi dilaporkan.
        $conflicts = [];

        foreach (array_diff($catalog, $permissions()->pluck('name')->all()) as $permission) {
            $row = Permission::query()->firstOrCreate(['name' => $permission, 'guard_name' => $guard]);

            if ($row->name !== $permission) {
                $conflicts[$permission] = $row->name;
            }
        }

        $missing = $permissions()->whereNotIn('id', $role->permissions()->select('permissions.id'))->get();

        if ($missing->isNotEmpty()) {
            $role->givePermissionTo($missing);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $created = $permissions()->count() - $existing;
        $attached = $role->permissions()->count() - $held;

        $this->info("Role {$name}: {$created} izin dibuat, {$attached} izin ditambahkan.");

        foreach ($conflicts as $permission => $existingName) {
            $this->warn("Izin '{$permission}' tidak dibuat: baris '{$existingName}' sudah ada dan database ini tidak membedakan huruf besar-kecil. Ubah nama baris itu, atau hapus dengan permissions:prune-stale --force lalu jalankan ulang perintah ini.");
        }

        return self::SUCCESS;
    }
}
