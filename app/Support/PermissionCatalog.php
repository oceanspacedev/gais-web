<?php

namespace App\Support;

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Collection;
use Spatie\Permission\Models\Permission;

/**
 * Katalog izin yang dikenal aplikasi: yang ditawarkan halaman Roles (resource,
 * halaman, widget, dan izin custom Shield) untuk panel admin. Dipakai bersama
 * oleh permissions:sync-super-role, permissions:prune-stale, dan
 * foundation:audit supaya ketiganya sepakat soal izin mana yang sah.
 */
final class PermissionCatalog
{
    public const PANEL = 'admin';

    /**
     * Migrasi berjalan sebelum `optimize`, jadi config yang di-cache bisa masih
     * milik rilis sebelumnya. Katalog selalu dibaca dari file config rilis ini.
     */
    public static function useCurrentConfig(): void
    {
        if (app()->configurationIsCached()) {
            config(['filament-shield' => require config_path('filament-shield.php')]);
        }
    }

    public static function guard(): string
    {
        return Filament::getPanel(self::PANEL)->getAuthGuard();
    }

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        self::useCurrentConfig();

        Filament::setCurrentPanel(Filament::getPanel(self::PANEL));

        return array_values(array_unique(FilamentShield::getEntitiesPermissions() ?? []));
    }

    /**
     * Baris izin guard panel yang namanya tidak ada di katalog (peka huruf
     * besar-kecil). Guard lain tidak pernah ikut.
     *
     * @return Collection<int, Permission>
     */
    public static function stale(): Collection
    {
        $names = self::names();

        return Permission::query()
            ->where('guard_name', self::guard())
            ->orderBy('name')
            ->get()
            ->reject(fn (Permission $permission): bool => in_array($permission->name, $names, true))
            ->values();
    }
}
