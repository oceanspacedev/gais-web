<?php

namespace App\Console\Commands;

use App\Models\User;
use Filament\Facades\Filament;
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
    private const PANEL = 'admin';

    protected $signature = 'permissions:sync-super-role';

    protected $description = 'Buat izin yang belum ada dan berikan semua izin ke role super admin';

    public function handle(): int
    {
        $name = User::superAdminRoleName();
        $guard = Filament::getPanel(self::PANEL)->getAuthGuard();
        $role = Role::query()->where('name', $name)->where('guard_name', $guard)->first();

        if ($role === null) {
            $this->error("Role '{$name}' (guard {$guard}) tidak ditemukan.");

            return self::FAILURE;
        }

        $permissions = fn () => Permission::query()->where('guard_name', $guard);
        $existing = $permissions()->count();
        $held = $role->permissions()->count();

        // Opsi "permissions" hanya membuat baris izin; policy tidak dibuat.
        $exitCode = $this->callSilently('shield:generate', [
            '--all' => true,
            '--option' => 'permissions',
            '--panel' => self::PANEL,
            '--no-interaction' => true,
        ]);

        if ($exitCode !== self::SUCCESS) {
            $this->error('shield:generate gagal membuat izin.');

            return self::FAILURE;
        }

        $missing = $permissions()->whereNotIn('id', $role->permissions()->select('permissions.id'))->get();

        if ($missing->isNotEmpty()) {
            $role->givePermissionTo($missing);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $created = $permissions()->count() - $existing;
        $attached = $role->permissions()->count() - $held;

        $this->info("Role {$name}: {$created} izin dibuat, {$attached} izin ditambahkan.");

        return self::SUCCESS;
    }
}
