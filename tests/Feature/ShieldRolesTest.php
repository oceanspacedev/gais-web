<?php

namespace Tests\Feature;

use App\Models\User;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\ListRoles;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use FilesystemIterator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use TomatoPHP\FilamentSettingsHub\Traits\UseShield;

/**
 * Halaman Roles (Shield): katalog izin sama dengan yang diperiksa kode, role
 * super admin memegang semua izin, hanya super admin yang mengubah role, dan
 * role sistem tidak bisa diganti nama atau dihapus.
 */
class ShieldRolesTest extends TestCase
{
    use DatabaseTransactions;

    private const PERMISSION_KEY = '/^[A-Z][A-Za-z]+:[A-Z][A-Za-z0-9]+$/';

    /**
     * Izin yang ditawarkan di halaman Roles tetapi tidak diperiksa kode. Kosong:
     * setiap pengecualian harus ditulis di sini beserta alasannya.
     *
     * @var list<string>
     */
    private const OFFERED_BUT_NOT_ENFORCED = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['permission.cache.store' => 'array']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->withoutVite();
    }

    public function test_every_permission_the_code_checks_is_offered_on_the_roles_page(): void
    {
        $missing = array_values(array_filter(
            $this->permissionKeysInCode(),
            fn (string $key): bool => ! in_array($key, $this->offeredPermissionKeys(), true),
        ));

        $this->assertSame([], $missing, 'Izin diperiksa kode tetapi tidak bisa dicentang di halaman Roles.');
    }

    public function test_every_permission_offered_on_the_roles_page_is_checked_by_the_code(): void
    {
        $known = [...$this->permissionKeysInCode(), ...$this->permissionKeysCheckedByShieldTraits()];

        $unknown = array_values(array_filter(
            $this->offeredPermissionKeys(),
            fn (string $key): bool => ! in_array($key, $known, true) && ! in_array($key, self::OFFERED_BUT_NOT_ENFORCED, true),
        ));

        $this->assertSame([], $unknown, 'Izin bisa dicentang di halaman Roles tetapi tidak diperiksa kode.');

        foreach (self::OFFERED_BUT_NOT_ENFORCED as $key) {
            $this->assertContains($key, $this->offeredPermissionKeys(), "{$key} tidak lagi ditawarkan; hapus dari daftar pengecualian.");
        }
    }

    public function test_custom_permission_keys_are_offered_exactly_as_written(): void
    {
        $this->assertFalse(config('filament-shield.permissions.format_custom_permission_keys'));
        $this->assertSame(
            array_keys(config('filament-shield.custom_permissions')),
            array_keys(FilamentShield::getCustomPermissions()),
        );
    }

    public function test_sync_command_gives_the_super_role_every_permission_and_is_idempotent(): void
    {
        $super = Role::findOrCreate(User::superAdminRoleName(), 'web');
        $other = Role::findOrCreate('__shield_other__', 'web');
        $other->syncPermissions([Permission::findOrCreate('ViewAny:Asset', 'web')]);
        $stray = Permission::findOrCreate('__Shield:Stray__', 'web');
        Permission::query()->where('name', 'View:TechnicalDocs')->delete();
        $super->syncPermissions([]);
        $policies = $this->policyFileHashes();

        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('Role super_admin:')
            ->assertExitCode(0);

        $all = Permission::query()->where('guard_name', 'web')->pluck('name')->sort()->values()->all();

        $this->assertSame([], array_values(array_diff($this->offeredPermissionKeys(), $all)), 'Izin katalog belum dibuat.');
        $this->assertContains('View:TechnicalDocs', $all);
        $this->assertSame($all, $this->permissionNames($super));
        $this->assertTrue($super->fresh()->hasPermissionTo($stray));
        $this->assertSame(['ViewAny:Asset'], $this->permissionNames($other));
        $this->assertSame($policies, $this->policyFileHashes(), 'Perintah ini tidak boleh membuat atau mengubah policy.');

        $permissionCount = Permission::query()->count();

        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('0 izin dibuat, 0 izin ditambahkan')
            ->assertExitCode(0);

        $this->assertSame($permissionCount, Permission::query()->count());
        $this->assertSame($all, $this->permissionNames($super));

        $super->revokePermissionTo('Update:Role');

        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('0 izin dibuat, 1 izin ditambahkan')
            ->assertExitCode(0);

        $this->assertTrue($super->fresh()->hasPermissionTo('Update:Role'));
        $this->assertSame(['ViewAny:Asset'], $this->permissionNames($other));
    }

    public function test_sync_command_fails_when_the_super_role_is_missing(): void
    {
        config(['filament-shield.super_admin.name' => '__shield_missing__']);
        $roleCount = Role::query()->count();

        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain("Role '__shield_missing__'")
            ->assertExitCode(1);

        $this->assertSame($roleCount, Role::query()->count(), 'Role super admin tidak boleh dibuat diam-diam.');
    }

    public function test_migration_restores_the_invariant_and_skips_installs_without_the_super_role(): void
    {
        $super = Role::findOrCreate(User::superAdminRoleName(), 'web');
        $super->syncPermissions([]);
        $migration = require database_path('migrations/2026_12_06_100002_sync_super_role_permissions.php');

        $migration->up();

        $this->assertSame(
            Permission::query()->where('guard_name', 'web')->pluck('name')->sort()->values()->all(),
            $this->permissionNames($super),
        );

        config(['filament-shield.super_admin.name' => '__shield_missing__']);
        $migration->up();

        $this->assertFalse(Role::query()->where('name', '__shield_missing__')->exists());
    }

    public function test_super_admin_can_do_everything_the_roles_page_offers_but_the_role_name_alone_grants_nothing(): void
    {
        $super = Role::findOrCreate(User::superAdminRoleName(), 'web');
        $super->syncPermissions([]);
        $user = User::factory()->create();
        $user->assignRole($super);

        $this->assertFalse($user->can('viewAny', Role::class));
        $this->assertFalse($user->can('update', $super));

        $this->artisan('permissions:sync-super-role')->assertExitCode(0);
        $user = $user->fresh();

        foreach ($this->offeredPermissionKeys() as $permission) {
            $this->assertTrue($user->can($permission), "super_admin tidak memegang {$permission}.");
        }

        foreach (['viewAny', 'create', 'deleteAny'] as $ability) {
            $this->assertTrue($user->can($ability, Role::class), $ability);
        }

        foreach (['view', 'update', 'delete'] as $ability) {
            $this->assertTrue($user->can($ability, $super), $ability);
        }
    }

    public function test_only_the_super_admin_role_may_create_update_or_delete_roles(): void
    {
        $rolePermissions = array_values(FilamentShield::getResourcePolicyActionsWithPermissions(RoleResource::class));
        $this->assertContains('Update:Role', $rolePermissions);

        $manager = $this->userWithRole('__shield_role_manager__', $rolePermissions);
        $target = Role::findOrCreate('__shield_target__', 'web');

        $this->assertTrue($manager->can('viewAny', Role::class));
        $this->assertTrue($manager->can('view', $target));

        foreach (['create', 'deleteAny', 'forceDeleteAny', 'restoreAny'] as $ability) {
            $this->assertFalse($manager->can($ability, Role::class), $ability);
        }

        foreach (['update', 'delete', 'forceDelete', 'restore'] as $ability) {
            $this->assertFalse($manager->can($ability, $target), $ability);
        }

        $this->actingAs($manager);

        $this->assertTrue(RoleResource::canViewAny());
        $this->assertFalse(RoleResource::canCreate());
        $this->assertFalse(RoleResource::canEdit($target));
        $this->assertFalse(RoleResource::canDelete($target));
        $this->assertFalse(RoleResource::canDeleteAny());

        Livewire::test(ListRoles::class)->assertOk();
        Livewire::test(EditRole::class, ['record' => $target->getKey()])->assertForbidden();

        $super = $this->userWithRole(User::superAdminRoleName(), $rolePermissions);
        $this->actingAs($super);

        $this->assertTrue(RoleResource::canCreate());
        $this->assertTrue(RoleResource::canEdit($target));
        $this->assertTrue(RoleResource::canDelete($target));
        $this->assertTrue(RoleResource::canDeleteAny());
    }

    public function test_system_roles_cannot_be_renamed_or_deleted(): void
    {
        $this->assertSame(['super_admin', 'general_affair', 'office_boy'], User::systemRoleNames());

        foreach (User::systemRoleNames() as $name) {
            $role = Role::findOrCreate($name, 'web');

            $this->assertFalse($role->delete(), $name);
            $this->assertModelExists($role);

            try {
                $role->update(['name' => "{$name}_renamed"]);
                $this->fail("Role sistem {$name} bisa diganti nama.");
            } catch (ValidationException $exception) {
                $this->assertSame(
                    ['data.name' => ['Nama role sistem tidak boleh diubah karena dipakai langsung oleh aplikasi.']],
                    $exception->errors(),
                );
            }

            $this->assertSame($name, $role->fresh()->name);
        }

        $custom = Role::findOrCreate('__shield_custom__', 'web');
        $custom->update(['name' => '__shield_custom_renamed__']);

        $this->assertSame('__shield_custom_renamed__', $custom->fresh()->name);
        $this->assertTrue($custom->delete());
        $this->assertModelMissing($custom);
    }

    public function test_system_roles_cannot_leave_the_web_guard(): void
    {
        foreach (User::systemRoleNames() as $name) {
            $role = Role::findOrCreate($name, 'web');

            try {
                $role->update(['guard_name' => 'api']);
                $this->fail("Role sistem {$name} bisa dipindah guard.");
            } catch (ValidationException $exception) {
                $this->assertSame(
                    ['data.guard_name' => ['Guard role sistem tidak boleh diubah karena dipakai langsung oleh aplikasi.']],
                    $exception->errors(),
                );
            }

            $this->assertSame('web', $role->fresh()->guard_name);
        }

        $custom = Role::findOrCreate('__shield_custom_guard__', 'web');
        $custom->update(['guard_name' => 'api']);

        $this->assertSame('api', $custom->fresh()->guard_name);
    }

    public function test_roles_page_explains_why_a_system_role_stays(): void
    {
        $this->actingAs($this->superAdmin());
        $role = Role::findOrCreate(User::GENERAL_AFFAIR_ROLE, 'web');

        Livewire::test(EditRole::class, ['record' => $role->getKey()])
            ->callAction(DeleteAction::class)
            ->assertNotified('Data tidak dapat dihapus');

        $this->assertModelExists($role);

        Livewire::test(EditRole::class, ['record' => $role->getKey()])
            ->fillForm(['name' => 'ga_renamed'])
            ->call('save')
            ->assertHasFormErrors(['name']);

        $this->assertSame(User::GENERAL_AFFAIR_ROLE, $role->fresh()->name);

        Livewire::test(ListRoles::class)
            ->callTableBulkAction('delete', [$role]);

        $this->assertModelExists($role);
    }

    public function test_saving_a_system_role_without_changes_keeps_its_permissions(): void
    {
        $this->actingAs($this->superAdmin());
        $offered = $this->offeredPermissionKeys();

        Role::findOrCreate(User::GENERAL_AFFAIR_ROLE, 'web')->givePermissionTo(['ViewAny:Asset', 'Export:Asset', 'View:Horizon', 'Manage:SumoImport', 'View:CustomAssetWidget', 'View:TechnicalDocs']);
        Role::findOrCreate(User::OFFICE_BOY_ROLE, 'web')->givePermissionTo(['ViewAny:ObChecksheet', 'Create:ObChecksheet']);

        foreach (User::systemRoleNames() as $name) {
            $role = Role::findByName($name, 'web');
            // Izin lama di luar katalog (mis. Replicate:AssetSale) tidak punya kotak centang.
            $before = array_values(array_intersect($this->permissionNames($role), $offered));

            $this->assertNotEmpty($before, $name);

            Livewire::test(EditRole::class, ['record' => $role->getKey()])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertSame($before, $this->permissionNames($role), "Menyimpan role {$name} tanpa perubahan mengubah izinnya.");
        }
    }

    /**
     * @return list<string>
     */
    private function offeredPermissionKeys(): array
    {
        return array_values(FilamentShield::getEntitiesPermissions());
    }

    /**
     * Setiap literal berformat izin Shield di app/, routes/, dan config/, plus
     * izin yang dirakit config/sumo-import.php untuk role hasil impor.
     *
     * @return list<string>
     */
    private function permissionKeysInCode(): array
    {
        $keys = array_filter(
            Arr::flatten(config('sumo-import')),
            fn (mixed $value): bool => is_string($value) && preg_match(self::PERMISSION_KEY, $value) === 1,
        );

        foreach (['app', 'routes', 'config'] as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($directory), FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                preg_match_all('/([\'"])([A-Z][A-Za-z]+:[A-Z][A-Za-z0-9]+)\1/', (string) file_get_contents($file->getPathname()), $matches);
                $keys = [...$keys, ...$matches[2]];
            }
        }

        $keys = array_values(array_unique($keys));
        sort($keys);

        $this->assertGreaterThan(300, count($keys), 'Pemindaian izin di kode tidak menemukan apa-apa.');

        return $keys;
    }

    /**
     * Halaman dan widget yang memeriksa izinnya lewat trait Shield: key-nya
     * dirakit dari nama kelas, jadi tidak muncul sebagai literal.
     *
     * @return list<string>
     */
    private function permissionKeysCheckedByShieldTraits(): array
    {
        $entities = [
            ...array_map(fn (array $page): array => [$page['pageFqcn'], $page['permissions']], array_values(FilamentShield::getPages())),
            ...array_map(fn (array $widget): array => [$widget['widgetFqcn'], $widget['permissions']], array_values(FilamentShield::getWidgets())),
        ];

        $keys = [];

        foreach ($entities as [$class, $permissions]) {
            if (array_intersect([HasPageShield::class, HasWidgetShield::class, UseShield::class], array_keys(class_uses_recursive($class))) !== []) {
                $keys[] = array_key_first($permissions);
            }
        }

        return $keys;
    }

    /**
     * @return array<string, string>
     */
    private function policyFileHashes(): array
    {
        $hashes = [];

        foreach (glob(app_path('Policies/*')) ?: [] as $file) {
            $hashes[basename($file)] = md5_file($file).'@'.filemtime($file);
        }

        return $hashes;
    }

    /**
     * @return list<string>
     */
    private function permissionNames(Role $role): array
    {
        return $role->fresh()->permissions()->pluck('name')->sort()->values()->all();
    }

    private function superAdmin(): User
    {
        $role = Role::findOrCreate(User::superAdminRoleName(), 'web');
        $this->artisan('permissions:sync-super-role')->assertExitCode(0);

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user->fresh();
    }

    /**
     * @param  list<string>  $permissions
     */
    private function userWithRole(string $roleName, array $permissions): User
    {
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $role = Role::findOrCreate($roleName, 'web');
        $role->syncPermissions($permissions);

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user->fresh();
    }
}
