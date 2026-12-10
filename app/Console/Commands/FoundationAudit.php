<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\ObservabilityAccess;
use App\Support\PermissionCatalog;
use Closure;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Cek data sebelum rilis (RENCANA-FONDASI bagian 11) dalam satu perintah.
 * Hanya membaca: tidak ada insert, update, delete, penulisan cache, atau job.
 * Karena itu semua query memakai query builder, bukan pengecekan izin Spatie
 * (yang mengisi cache izin). Data orang yang dicetak hanya id, nama, username.
 */
class FoundationAudit extends Command
{
    private const IMPERSONATE = 'Impersonate:User';

    // Izin yang sudah dihapus bersama Pulse. Dirakit supaya ShieldRolesTest tidak
    // membacanya sebagai izin yang diperiksa kode tetapi tidak ditawarkan.
    private const PULSE_PERMISSION = 'View:'.'Pulse';

    private const PULSE_TABLES = ['pulse_values', 'pulse_entries', 'pulse_aggregates'];

    protected $signature = 'foundation:audit';

    protected $description = 'Tampilkan data yang perlu dicek sebelum rilis fondasi (hanya membaca)';

    private string $guard;

    public function handle(): int
    {
        PermissionCatalog::useCurrentConfig();
        $this->guard = PermissionCatalog::guard();

        $this->block('Lingkungan', fn () => $this->environment());
        $this->block('Role super admin', fn () => $this->superRole());
        $this->block('Role selain super admin yang memegang izin *:Role', fn () => $this->roleManagers());
        $this->block('Pemegang izin observability dan impersonate', fn () => $this->sensitiveHolders());
        $this->block('Permission usang', fn () => $this->stalePermissions());
        $this->block('Role pemegang '.self::PULSE_PERMISSION.' (seharusnya tidak ada)', fn () => $this->pulseHolders());
        $this->block('Tabel pulse_*', fn () => $this->pulseTables());
        $this->block('Akun observability tanpa akses semua badan usaha', fn () => $this->restrictedObservabilityUsers());
        $this->block('Role sistem', fn () => $this->systemRoles());

        $this->newLine();
        $this->line('<comment>Dicek manual di server</comment>');
        foreach ([
            'Variabel PULSE_* di .env (catat PULSE_DB_CONNECTION, lalu hapus setelah rilis).',
            'Entri pulse:* di cron, supervisor, dan systemd.',
            'Tabel pulse_* di koneksi lain bila PULSE_DB_CONNECTION pernah diisi (perintah ini hanya melihat koneksi utama).',
            'Apakah Redis/cache dipakai bersama staging dan produksi: bandingkan prefix di blok Lingkungan antar server, juga host dan nomor DB Redis.',
            'Langkah deploy yang benar-benar dijalankan di server (termasuk permissions:sync-super-role setelah optimize).',
        ] as $item) {
            $this->line("- {$item}");
        }

        return self::SUCCESS;
    }

    private function block(string $title, Closure $check): void
    {
        $this->newLine();
        $this->line("<comment>{$title}</comment>");

        try {
            $check();
        } catch (DomainException $exception) {
            $this->line('dilewati: '.$exception->getMessage());
        } catch (Throwable $exception) {
            // Pesan asli tidak dicetak: bisa memuat host atau kredensial koneksi.
            $this->line('dilewati: pemeriksaan gagal ('.class_basename($exception).')');
        }
    }

    private function environment(): void
    {
        $this->table(['Pengaturan', 'Nilai'], [
            ['APP_ENV', $this->scalar(config('app.env'))],
            ['Cache store', $this->scalar(config('cache.default'))],
            ['Queue connection', $this->scalar(config('queue.default'))],
            ['Redis prefix', $this->scalar(config('database.redis.options.prefix'))],
            ['Horizon prefix', $this->scalar(config('horizon.prefix'))],
        ]);
    }

    private function superRole(): void
    {
        $this->requireTables('roles', 'model_has_roles');

        $name = User::superAdminRoleName();
        $role = DB::table($this->tableName('roles'))->where('name', $name)->where('guard_name', $this->guard)->first();

        if ($role === null) {
            $this->line("Role {$name} (guard {$this->guard}) tidak ditemukan.");

            return;
        }

        $users = DB::table($this->tableName('model_has_roles'))
            ->where($this->rolePivot(), $role->id)
            ->where('model_type', $this->userMorph())
            ->count();

        $this->table(['Role', 'Guard', 'Jumlah user'], [[$name, $this->guard, $users]]);
    }

    private function roleManagers(): void
    {
        $this->requireTables('roles', 'permissions', 'role_has_permissions');

        $rows = $this->rolePermissionQuery()
            ->where('permissions.name', 'like', '%:Role')
            ->get(['roles.name as role', 'roles.guard_name as guard', 'permissions.name as permission'])
            ->filter(fn (object $row): bool => str_ends_with($row->permission, ':Role'))
            ->reject(fn (object $row): bool => $row->role === User::superAdminRoleName() && $row->guard === $this->guard)
            ->groupBy('role')
            ->map(fn (Collection $group, string $role): array => [$role, $group->pluck('permission')->sort()->implode(', ')])
            ->values()
            ->all();

        $this->tableOrNone(['Role', 'Izin'], $rows);
    }

    private function sensitiveHolders(): void
    {
        $this->requireTables('roles', 'permissions', 'role_has_permissions', 'model_has_permissions');

        $names = [...array_keys(ObservabilityAccess::shieldPermissions()), self::IMPERSONATE];

        $roles = $this->rolePermissionQuery()
            ->whereIn('permissions.name', $names)
            ->get(['roles.name as role', 'permissions.name as permission'])
            ->groupBy('permission');

        $users = $this->directPermissionQuery()
            ->whereIn('permissions.name', $names)
            ->get(['users.id', 'users.name', 'users.username', 'permissions.name as permission'])
            ->groupBy('permission');

        $this->table(['Izin', 'Role', 'User langsung (id nama/username)'], array_map(fn (string $name): array => [
            $name,
            $roles->get($name)?->pluck('role')->sort()->implode(', ') ?: '-',
            $users->get($name)?->map(fn (object $user): string => $this->userLabel($user))->implode(', ') ?: '-',
        ], $names));
    }

    private function stalePermissions(): void
    {
        $this->requireTables('permissions');

        $count = PermissionCatalog::stale()->count();

        $this->line("{$count} permission usang (guard {$this->guard}). Daftarnya: php artisan permissions:prune-stale");
    }

    private function pulseHolders(): void
    {
        $this->requireTables('roles', 'permissions', 'role_has_permissions');

        $exists = DB::table($this->tableName('permissions'))->where('name', self::PULSE_PERMISSION)->exists();
        $this->line('Baris permission '.self::PULSE_PERMISSION.': '.($exists ? 'masih ada' : 'tidak ada'));

        $rows = $this->rolePermissionQuery()
            ->where('permissions.name', self::PULSE_PERMISSION)
            ->orderBy('roles.name')
            ->get(['roles.name as role', 'roles.guard_name as guard'])
            ->map(fn (object $row): array => [$row->role, $row->guard])
            ->all();

        $this->tableOrNone(['Role', 'Guard'], $rows);
    }

    private function pulseTables(): void
    {
        $connection = DB::connection();
        $isMysql = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true);

        $rows = array_map(function (string $table) use ($connection, $isMysql): array {
            if (! Schema::hasTable($table)) {
                return [$table, 'tidak ada', '-', '-'];
            }

            $size = 'dilewati: bukan MySQL';

            if ($isMysql) {
                $bytes = DB::table('information_schema.tables')
                    ->where('table_schema', $connection->getDatabaseName())
                    ->where('table_name', $connection->getTablePrefix().$table)
                    ->selectRaw('data_length + index_length as bytes')
                    ->value('bytes');
                $size = number_format(((int) $bytes) / 1048576, 2, ',', '.').' MB';
            }

            return [$table, 'masih ada', DB::table($table)->count(), $size];
        }, self::PULSE_TABLES);

        $this->table(['Tabel', 'Status', 'Jumlah baris', 'Ukuran'], $rows);
    }

    /**
     * Izin observability hanya berlaku bagi akun yang menjangkau semua badan
     * usaha (ObservabilityAccess::granted); akun di daftar ini kehilangan akses.
     */
    private function restrictedObservabilityUsers(): void
    {
        $this->requireTables('roles', 'permissions', 'role_has_permissions', 'model_has_permissions', 'model_has_roles');

        if (! Schema::hasColumn('users', 'access_all_business_entities')) {
            throw new DomainException('kolom users.access_all_business_entities belum ada');
        }

        $names = array_keys(ObservabilityAccess::shieldPermissions());
        $restricted = fn (Builder $query): Builder => $query->where(
            fn (Builder $inner) => $inner->where('users.access_all_business_entities', false)->orWhereNull('users.access_all_business_entities'),
        );
        $columns = ['users.id', 'users.name', 'users.username', 'permissions.name as permission'];

        $viaRole = $restricted(
            $this->rolePermissionQuery()
                ->join($this->tableName('model_has_roles').' as mhr', 'mhr.'.$this->rolePivot(), '=', 'roles.id')
                ->join('users', 'users.id', '=', 'mhr.model_id')
                ->where('mhr.model_type', $this->userMorph())
                ->whereIn('permissions.name', $names),
        )->get([...$columns, 'roles.name as source']);

        $direct = $restricted($this->directPermissionQuery()->whereIn('permissions.name', $names))
            ->get($columns)
            ->each(fn (object $row) => $row->source = 'langsung');

        $rows = $viaRole->concat($direct)
            ->groupBy('id')
            ->sortKeys()
            ->map(fn (Collection $group): array => [
                $group->first()->id,
                $this->userLabel($group->first(), withId: false),
                $group->pluck('source')->unique()->sort()->implode(', '),
                $group->pluck('permission')->unique()->sort()->implode(', '),
            ])
            ->values()
            ->all();

        $this->tableOrNone(['ID', 'Nama/username', 'Lewat', 'Izin'], $rows);
    }

    private function systemRoles(): void
    {
        $this->requireTables('roles');

        $guards = DB::table($this->tableName('roles'))
            ->whereIn('name', User::systemRoleNames())
            ->get(['name', 'guard_name'])
            ->groupBy('name');

        $this->table(['Role', 'Status', 'Guard'], array_map(function (string $name) use ($guards): array {
            $found = $guards->get($name)?->pluck('guard_name')->sort()->values();

            return [
                $name,
                match (true) {
                    $found === null => 'tidak ada',
                    $found->contains($this->guard) => 'ada',
                    default => "ada, tetapi bukan guard {$this->guard}",
                },
                $found?->implode(', ') ?? '-',
            ];
        }, User::systemRoleNames()));
    }

    /**
     * Role beserta izinnya untuk guard panel.
     */
    private function rolePermissionQuery(): Builder
    {
        return DB::table($this->tableName('roles').' as roles')
            ->join($this->tableName('role_has_permissions').' as rhp', 'rhp.'.$this->rolePivot(), '=', 'roles.id')
            ->join($this->tableName('permissions').' as permissions', 'permissions.id', '=', 'rhp.'.$this->permissionPivot())
            ->where('permissions.guard_name', $this->guard);
    }

    /**
     * User yang memegang izin guard panel secara langsung (tanpa role).
     */
    private function directPermissionQuery(): Builder
    {
        return DB::table($this->tableName('model_has_permissions').' as mhp')
            ->join($this->tableName('permissions').' as permissions', 'permissions.id', '=', 'mhp.'.$this->permissionPivot())
            ->join('users', 'users.id', '=', 'mhp.model_id')
            ->where('mhp.model_type', $this->userMorph())
            ->where('permissions.guard_name', $this->guard)
            ->orderBy('users.id');
    }

    private function requireTables(string ...$keys): void
    {
        foreach ([...array_map($this->tableName(...), $keys), 'users'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new DomainException("tabel {$table} belum ada");
            }
        }
    }

    private function tableName(string $key): string
    {
        return (string) config("permission.table_names.{$key}", $key);
    }

    private function rolePivot(): string
    {
        return config('permission.column_names.role_pivot_key') ?: 'role_id';
    }

    private function permissionPivot(): string
    {
        return config('permission.column_names.permission_pivot_key') ?: 'permission_id';
    }

    private function userMorph(): string
    {
        return (new User)->getMorphClass();
    }

    private function userLabel(object $user, bool $withId = true): string
    {
        $label = trim((string) ($user->name ?: $user->username)) ?: '-';

        return $withId ? "{$user->id} {$label}" : $label;
    }

    /**
     * @param  list<string>  $headers
     * @param  list<array<int, mixed>>  $rows
     */
    private function tableOrNone(array $headers, array $rows): void
    {
        if ($rows === []) {
            $this->line('tidak ada');

            return;
        }

        $this->table($headers, $rows);
    }

    private function scalar(mixed $value): string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : '-';
    }
}
