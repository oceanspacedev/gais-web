<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DropPulseMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'permission.cache.store' => 'array',
        ]);
        DB::purge('sqlite');

        foreach (['pulse_values', 'pulse_entries', 'pulse_aggregates'] as $table) {
            Schema::create($table, fn (Blueprint $blueprint) => $blueprint->id());
        }

        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
    }

    public function test_migration_drops_pulse_tables_and_only_the_pulse_permission(): void
    {
        DB::table('permissions')->insert([
            ['id' => 1, 'name' => 'View:Pulse', 'guard_name' => 'web'],
            ['id' => 2, 'name' => 'View:Horizon', 'guard_name' => 'web'],
        ]);
        DB::table('role_has_permissions')->insert([
            ['permission_id' => 1, 'role_id' => 1],
            ['permission_id' => 2, 'role_id' => 1],
        ]);
        DB::table('model_has_permissions')->insert([
            ['permission_id' => 1, 'model_type' => 'App\\Models\\User', 'model_id' => 1],
            ['permission_id' => 2, 'model_type' => 'App\\Models\\User', 'model_id' => 1],
        ]);

        $this->migration()->up();

        foreach (['pulse_values', 'pulse_entries', 'pulse_aggregates'] as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }
        $this->assertSame(['View:Horizon'], DB::table('permissions')->pluck('name')->all());
        $this->assertSame([2], DB::table('role_has_permissions')->pluck('permission_id')->all());
        $this->assertSame([2], DB::table('model_has_permissions')->pluck('permission_id')->all());
    }

    public function test_migration_runs_when_pulse_was_never_installed(): void
    {
        foreach (['pulse_values', 'pulse_entries', 'pulse_aggregates'] as $table) {
            Schema::drop($table);
        }
        DB::table('permissions')->insert(['id' => 2, 'name' => 'View:Horizon', 'guard_name' => 'web']);

        $this->migration()->up();

        $this->assertSame(['View:Horizon'], DB::table('permissions')->pluck('name')->all());
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_06_100001_drop_pulse.php');
    }
}
