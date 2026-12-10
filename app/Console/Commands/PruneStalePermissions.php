<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Baris izin yang tidak ditawarkan halaman Roles dan tidak dikenal kode adalah
 * sisa lama (penamaan Shield lama, policy yang sudah dihapus). Tanpa --force
 * perintah ini hanya menampilkan daftarnya. Dijalankan manual setelah daftarnya
 * dibaca; tidak dipanggil dari migrasi, seeder, atau permissions:sync-super-role.
 */
class PruneStalePermissions extends Command
{
    protected $signature = 'permissions:prune-stale {--force : Hapus baris yang terdaftar}';

    protected $description = 'Tampilkan izin usang (tidak ada di katalog Shield); hapus hanya dengan --force';

    public function handle(): int
    {
        $stale = PermissionCatalog::stale();

        if ($stale->isEmpty()) {
            $this->info('Tidak ada permission usang.');

            return self::SUCCESS;
        }

        $tables = config('permission.table_names');
        $pivot = config('permission.column_names.permission_pivot_key') ?: 'permission_id';
        $ids = $stale->modelKeys();

        $roles = DB::table($tables['role_has_permissions'])
            ->whereIn($pivot, $ids)
            ->selectRaw("{$pivot} as permission_id, count(*) as total")
            ->groupBy($pivot)
            ->pluck('total', 'permission_id');

        $users = DB::table($tables['model_has_permissions'])
            ->whereIn($pivot, $ids)
            ->where('model_type', (new User)->getMorphClass())
            ->selectRaw("{$pivot} as permission_id, count(*) as total")
            ->groupBy($pivot)
            ->pluck('total', 'permission_id');

        $this->table(
            ['Permission', 'Role', 'User langsung'],
            $stale->map(fn (Permission $permission): array => [
                $permission->name,
                (int) ($roles[$permission->getKey()] ?? 0),
                (int) ($users[$permission->getKey()] ?? 0),
            ])->all(),
        );

        $count = $stale->count();

        if (! $this->option('force')) {
            $this->line("{$count} permission usang ditemukan. Jalankan dengan --force untuk menghapusnya.");

            return self::SUCCESS;
        }

        $registrar = app(PermissionRegistrar::class);

        // Pivot dihapus eksplisit: tidak semua database memasang cascade pada foreign key-nya.
        DB::transaction(function () use ($stale, $tables, $pivot, $ids): void {
            DB::table($tables['role_has_permissions'])->whereIn($pivot, $ids)->delete();
            DB::table($tables['model_has_permissions'])->whereIn($pivot, $ids)->delete();

            $stale->each(fn (Permission $permission) => $permission->delete());
        });

        $registrar->forgetCachedPermissions();

        $this->info("{$count} permission usang dihapus.");

        return self::SUCCESS;
    }
}
