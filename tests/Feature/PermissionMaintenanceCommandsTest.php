<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ObservabilityAccess;
use App\Support\PermissionCatalog;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * permissions:prune-stale dan foundation:audit: katalognya sama dengan
 * permissions:sync-super-role, prune hanya menghapus dengan --force, dan
 * audit tidak menulis apa pun.
 */
class PermissionMaintenanceCommandsTest extends TestCase
{
    use DatabaseTransactions;

    private const STALE = '__Stale:Thing__';

    // Katalog peka huruf besar-kecil: ini bukan View:Horizon. Barisnya hanya bisa
    // berdampingan dengan View:Horizon bila kolom nama peka huruf besar-kecil
    // (SQLite); collation MySQL bawaan menolaknya lewat index unik.
    private const STALE_CASE = 'view:horizon';

    protected function setUp(): void
    {
        parent::setUp();

        config(['permission.cache.store' => 'array']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->withoutVite();

        Role::findOrCreate(User::superAdminRoleName(), 'web');
        $this->artisan('permissions:sync-super-role')->assertExitCode(0);

        // Sisa lama di database tes dibuang dulu supaya daftar usang hanya berisi baris tes ini.
        Permission::query()->where('guard_name', 'web')->whereNotIn('name', $this->catalog())->delete();
    }

    public function test_catalog_is_what_the_roles_page_offers(): void
    {
        $this->assertSame('web', PermissionCatalog::guard());
        $this->assertSame($this->catalog(), PermissionCatalog::names());
        $this->assertContains('View:Horizon', PermissionCatalog::names());
        $this->assertContains('Impersonate:User', PermissionCatalog::names());
        $this->assertCount(0, PermissionCatalog::stale());
    }

    public function test_prune_reports_nothing_when_every_row_is_in_the_catalog(): void
    {
        $this->artisan('permissions:prune-stale')
            ->expectsOutput('Tidak ada permission usang.')
            ->assertExitCode(0);

        $this->artisan('permissions:prune-stale', ['--force' => true])
            ->expectsOutput('Tidak ada permission usang.')
            ->assertExitCode(0);
    }

    public function test_prune_lists_stale_rows_with_their_holders_and_deletes_nothing_by_default(): void
    {
        [$role, $user] = $this->seedStaleRows();
        $counts = $this->permissionTableCounts();

        $this->artisan('permissions:prune-stale')
            ->expectsTable(['Permission', 'Role', 'User langsung'], [
                [self::STALE, 2, 1],
                ...array_map(fn (string $name): array => [$name, 0, 0], $this->caseVariants()),
            ])
            ->expectsOutput(count($this->staleNames()).' permission usang ditemukan. Jalankan dengan --force untuk menghapusnya.')
            ->assertExitCode(0);

        $this->assertSame($counts, $this->permissionTableCounts());
        $this->assertTrue($role->fresh()->hasPermissionTo(self::STALE));
        $this->assertTrue($user->fresh()->hasDirectPermission(self::STALE));
    }

    public function test_prune_force_deletes_exactly_the_stale_rows_and_sync_stays_idempotent(): void
    {
        [$role, $user] = $this->seedStaleRows();
        $super = Role::findByName(User::superAdminRoleName(), 'web');
        $staleIds = Permission::query()->where('guard_name', 'web')->whereIn('name', $this->staleNames())->pluck('id')->all();
        $otherGuard = Permission::query()->where('guard_name', 'api')->pluck('name')->sort()->values()->all();

        $this->assertCount(count($this->staleNames()), $staleIds);
        $this->assertSame(['View:Horizon', self::STALE], $otherGuard);

        $this->artisan('permissions:prune-stale', ['--force' => true])
            ->expectsOutput(count($this->staleNames()).' permission usang dihapus.')
            ->assertExitCode(0);

        $this->assertSame(
            $this->sorted($this->catalog()),
            Permission::query()->where('guard_name', 'web')->pluck('name')->sort()->values()->all(),
            'Hanya baris usang yang boleh hilang.',
        );
        $this->assertSame($otherGuard, Permission::query()->where('guard_name', 'api')->pluck('name')->sort()->values()->all());
        $this->assertSame(0, DB::table('role_has_permissions')->whereIn('permission_id', $staleIds)->count());
        $this->assertSame(0, DB::table('model_has_permissions')->whereIn('permission_id', $staleIds)->count());
        $this->assertSame(['Export:Asset', 'ViewAny:Asset'], $this->permissionNames($role));
        $this->assertSame($this->sorted($this->catalog()), $this->permissionNames($super));
        $this->assertSame(['ViewAny:Asset'], $user->fresh()->getDirectPermissions()->pluck('name')->all());

        $counts = $this->permissionTableCounts();

        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('0 izin dibuat, 0 izin ditambahkan')
            ->assertExitCode(0);

        $this->assertSame($counts, $this->permissionTableCounts());
        $this->assertCount(0, PermissionCatalog::stale());

        // Menyimpan role lewat halaman Roles tanpa perubahan tidak lagi mengubah izinnya.
        $admin = User::factory()->create(['access_all_business_entities' => true]);
        $admin->assignRole($super);
        $this->actingAs($admin->fresh());

        foreach ([$role, $super] as $saved) {
            $before = $this->permissionNames($saved);

            Livewire::test(EditRole::class, ['record' => $saved->getKey()])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertSame($before, $this->permissionNames($saved), "Menyimpan role {$saved->name} mengubah izinnya.");
        }

        $this->assertSame($counts, $this->permissionTableCounts());
    }

    public function test_sync_reports_a_catalog_name_that_only_exists_in_another_letter_case(): void
    {
        $super = Role::findByName(User::superAdminRoleName(), 'web');
        $caseSensitive = $this->namesAreCaseSensitive();

        // Sisa lama: baris View:Horizon tersimpan dengan huruf kecil.
        DB::table('permissions')->where('guard_name', 'web')->where('name', 'View:Horizon')->update(['name' => self::STALE_CASE]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $counts = $this->permissionTableCounts();
        $sync = $this->artisan('permissions:sync-super-role');

        if ($caseSensitive) {
            // Database menyimpan keduanya: nama katalog dibuat di samping sisa lama.
            $sync->expectsOutputToContain('1 izin dibuat, 1 izin ditambahkan')
                ->doesntExpectOutputToContain('huruf besar-kecil')
                ->assertExitCode(0);
            $sync->run();

            $this->assertTrue($super->fresh()->hasPermissionTo('View:Horizon'));
        } else {
            // Index unik menyamakan keduanya: tidak ada baris baru, dan perintah menyebut bentroknya alih-alih gagal.
            $sync->expectsOutputToContain("Izin 'View:Horizon' tidak dibuat")
                ->expectsOutputToContain("'".self::STALE_CASE."'")
                ->expectsOutputToContain('0 izin dibuat, 0 izin ditambahkan')
                ->assertExitCode(0);
            $sync->run();

            $this->assertSame($counts, $this->permissionTableCounts());
            $this->assertSame(0, DB::table('permissions')->where('guard_name', 'web')->whereRaw('binary name = ?', ['View:Horizon'])->count());
        }

        // Baris huruf kecil tetap terhitung usang, jadi prune --force membukakan jalan bagi sync berikutnya.
        $this->assertContains(self::STALE_CASE, PermissionCatalog::stale()->pluck('name')->all());

        $this->artisan('permissions:prune-stale', ['--force' => true])->assertExitCode(0);
        $this->artisan('permissions:sync-super-role')
            ->doesntExpectOutputToContain('huruf besar-kecil')
            ->assertExitCode(0);

        $this->assertSame($this->sorted($this->catalog()), $this->permissionNames($super));
    }

    public function test_audit_prints_every_block_and_writes_nothing(): void
    {
        $this->seedStaleRows();

        foreach (['general_affair', 'office_boy'] as $name) {
            Role::findOrCreate($name, 'web');
        }

        $superUser = User::factory()->create(['name' => 'Audit Super', 'access_all_business_entities' => true]);
        $superUser->assignRole(User::superAdminRoleName());

        $manager = Role::findOrCreate('__audit_role_manager__', 'web');
        $manager->givePermissionTo(['Update:Role', ObservabilityAccess::VIEW_LOG_VIEWER]);

        $restricted = User::factory()->create(['name' => 'Audit Terbatas', 'access_all_business_entities' => false]);
        $restricted->assignRole($manager);

        $direct = User::factory()->create(['name' => 'Audit Langsung', 'access_all_business_entities' => false]);
        $direct->givePermissionTo(ObservabilityAccess::VIEW_HORIZON);

        $unrestricted = User::factory()->create(['name' => 'Audit Bebas', 'access_all_business_entities' => true]);
        $unrestricted->assignRole($manager);

        $pulse = Permission::findOrCreate('View:Pulse', 'web');
        Role::findOrCreate('__audit_pulse__', 'web')->givePermissionTo($pulse);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Queue::fake();
        Bus::fake();

        $tables = ['users', 'roles', 'permissions', 'role_has_permissions', 'model_has_roles', 'model_has_permissions', 'jobs', 'failed_jobs', 'cache'];
        $tables = array_values(array_filter($tables, Schema::hasTable(...)));
        $counts = $this->rowCounts($tables);

        $this->assertContains('permissions', $tables);

        $this->artisan('foundation:audit')
            ->expectsOutputToContain('Lingkungan')
            ->expectsOutputToContain('Role super admin')
            ->expectsOutputToContain('Role selain super admin yang memegang izin *:Role')
            ->expectsOutputToContain('Pemegang izin observability dan impersonate')
            ->expectsOutputToContain('Permission usang')
            ->expectsOutputToContain((count($this->staleNames()) + 1).' permission usang (guard web)')
            ->expectsOutputToContain('Role pemegang View:Pulse (seharusnya tidak ada)')
            ->expectsOutputToContain('Baris permission View:Pulse: masih ada')
            ->expectsOutputToContain('Tabel pulse_*')
            ->expectsOutputToContain('Akun observability tanpa akses semua badan usaha')
            ->expectsOutputToContain('Role sistem')
            ->expectsOutputToContain('Dicek manual di server')
            ->doesntExpectOutputToContain('dilewati: pemeriksaan gagal')
            ->doesntExpectOutputToContain('@')
            ->assertExitCode(0);

        $this->assertSame($counts, $this->rowCounts($tables));
        $this->assertFalse(Cache::store('array')->has(config('permission.cache.key')), 'Audit tidak boleh mengisi cache izin.');
        Queue::assertNothingPushed();
        Bus::assertNothingDispatched();
    }

    public function test_audit_tables_name_the_right_roles_and_accounts(): void
    {
        $manager = Role::findOrCreate('__audit_role_manager__', 'web');
        $manager->givePermissionTo(['Update:Role', ObservabilityAccess::VIEW_LOG_VIEWER]);

        $restricted = User::factory()->create(['name' => 'Audit Terbatas', 'access_all_business_entities' => false]);
        $restricted->assignRole($manager);

        $direct = User::factory()->create(['name' => 'Audit Langsung', 'access_all_business_entities' => false]);
        $direct->givePermissionTo(ObservabilityAccess::VIEW_HORIZON);

        $unrestricted = User::factory()->create(['name' => 'Audit Bebas', 'access_all_business_entities' => true]);
        $unrestricted->assignRole($manager);

        // Hanya akun tes ini yang boleh muncul, apa pun isi database tes.
        User::query()->whereKeyNot([$restricted->id, $direct->id, $unrestricted->id])->update(['access_all_business_entities' => true]);
        DB::table('role_has_permissions')
            ->where('role_id', '!=', $manager->id)
            ->whereIn('role_id', Role::query()->where('name', '!=', User::superAdminRoleName())->select('id'))
            ->whereIn('permission_id', Permission::query()->where('name', 'like', '%:Role')->select('id'))
            ->delete();

        $this->artisan('foundation:audit')
            ->expectsTable(['Role', 'Izin'], [['__audit_role_manager__', 'Update:Role']])
            ->expectsTable(['Tabel', 'Status', 'Jumlah baris', 'Ukuran'], array_map(
                fn (string $table): array => [$table, 'tidak ada', '-', '-'],
                ['pulse_values', 'pulse_entries', 'pulse_aggregates'],
            ))
            ->expectsTable(['ID', 'Nama/username', 'Lewat', 'Izin'], [
                [$restricted->id, 'Audit Terbatas', '__audit_role_manager__', 'View:LogViewer'],
                [$direct->id, 'Audit Langsung', 'langsung', 'View:Horizon'],
            ])
            ->doesntExpectOutputToContain('Audit Bebas')
            ->assertExitCode(0);
    }

    public function test_audit_skips_a_check_whose_table_is_missing(): void
    {
        config(['permission.table_names.model_has_roles' => '__missing_model_has_roles__']);

        $this->artisan('foundation:audit')
            ->expectsOutputToContain('dilewati: tabel __missing_model_has_roles__ belum ada')
            ->expectsOutputToContain('Role sistem')
            ->assertExitCode(0);
    }

    /**
     * Baris usang dengan pemegang (dua role, satu user langsung), satu baris
     * usang tanpa pemegang, dan baris guard lain yang tidak boleh tersentuh.
     *
     * @return array{Role, User}
     */
    private function seedStaleRows(): array
    {
        $stale = Permission::create(['name' => self::STALE, 'guard_name' => 'web']);

        foreach ($this->caseVariants() as $name) {
            Permission::create(['name' => $name, 'guard_name' => 'web']);
        }

        Permission::create(['name' => self::STALE, 'guard_name' => 'api']);
        Permission::create(['name' => 'View:Horizon', 'guard_name' => 'api']);

        $role = Role::findOrCreate('__prune_role__', 'web');
        $role->syncPermissions(['ViewAny:Asset', 'Export:Asset', $stale]);
        Role::findByName(User::superAdminRoleName(), 'web')->givePermissionTo($stale);

        $user = User::factory()->create();
        $user->givePermissionTo(['ViewAny:Asset', $stale]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return [$role, $user];
    }

    /**
     * Apakah kolom nama izin membedakan huruf besar-kecil. View:Horizon sudah
     * dibuat setUp(); di collation yang tidak peka, pencarian huruf kecil ikut menemukannya.
     */
    private function namesAreCaseSensitive(): bool
    {
        return ! DB::table('permissions')->where('guard_name', 'web')->where('name', strtoupper(self::STALE_CASE))->exists();
    }

    /**
     * Varian huruf yang bisa disimpan database ini di samping nama katalognya.
     *
     * @return list<string>
     */
    private function caseVariants(): array
    {
        return $this->namesAreCaseSensitive() ? [self::STALE_CASE] : [];
    }

    /**
     * @return list<string>
     */
    private function staleNames(): array
    {
        return [self::STALE, ...$this->caseVariants()];
    }

    /**
     * @return list<string>
     */
    private function catalog(): array
    {
        return array_values(FilamentShield::getEntitiesPermissions());
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function sorted(array $names): array
    {
        return collect($names)->sort()->values()->all();
    }

    /**
     * @return list<string>
     */
    private function permissionNames(Role $role): array
    {
        return $role->fresh()->permissions()->pluck('name')->sort()->values()->all();
    }

    /**
     * @return array<string, int>
     */
    private function permissionTableCounts(): array
    {
        return $this->rowCounts(['permissions', 'role_has_permissions', 'model_has_permissions', 'roles']);
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, int>
     */
    private function rowCounts(array $tables): array
    {
        return collect($tables)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
    }
}
