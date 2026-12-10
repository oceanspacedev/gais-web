<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ObservabilityAccess;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ObservabilityAccessTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config(['permission.cache.store' => 'array']);

        foreach (array_keys(ObservabilityAccess::shieldPermissions()) as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
    }

    public function test_guests_cannot_access_horizon_or_log_viewer(): void
    {
        $this->assertFalse(ObservabilityAccess::allowed(null));
        $this->assertSame('horizon', config('horizon.path'));
        $this->assertSame('log-viewer', config('log-viewer.route_path'));
        $this->assertTrue(Gate::has('viewLogViewer'));
        $this->assertTrue(Gate::has('viewHorizon'));
    }

    public function test_filament_items_are_horizon_and_log_viewer_without_nav_group(): void
    {
        $items = ObservabilityAccess::filamentNavigationItems();

        $this->assertCount(2, $items);
        $this->assertSame('Horizon', $items[0]->getLabel());
        $this->assertSame('Log Viewer', $items[1]->getLabel());
        $this->assertNull($items[0]->getGroup());
        $this->assertNull($items[1]->getGroup());
        $this->assertStringContainsString('/horizon', $items[0]->getUrl());
        $this->assertStringContainsString('/log-viewer', $items[1]->getUrl());
    }

    public function test_observability_permissions_are_shield_custom_permissions(): void
    {
        $this->assertTrue(config('filament-shield.shield_resource.tabs.custom_permissions'));
        $this->assertSame(
            ['View:Horizon', 'View:LogViewer', 'Download:LogViewer', 'Delete:LogViewer', 'Manage:SumoImport'],
            array_keys(FilamentShield::getCustomPermissions()),
        );
    }

    public function test_observability_permission_labels_follow_the_app_locale(): void
    {
        $expected = [
            'id' => ['Lihat Horizon (termasuk retry job)', 'Lihat Log Viewer', 'Unduh file log', 'Hapus file log'],
            'en' => ['View Horizon (including job retry)', 'View Log Viewer', 'Download Log Files', 'Delete Log Files'],
        ];

        foreach ($expected as $locale => $labels) {
            app()->setLocale($locale);

            $this->assertSame($labels, array_map(
                fn (string $permission, string $label): string => FilamentShield::getCustomPermissionLabel($permission, $label),
                array_keys(ObservabilityAccess::shieldPermissions()),
                ObservabilityAccess::shieldPermissions(),
            ), $locale);
        }
    }

    public function test_super_admin_role_without_the_permissions_is_denied(): void
    {
        $user = $this->userWithRole(config('filament-shield.super_admin.name'));

        $this->assertFalse(ObservabilityAccess::allowed($user));
        $this->assertFalse(Gate::forUser($user)->allows('viewHorizon'));
        $this->assertFalse(Gate::forUser($user)->allows('viewLogViewer'));
    }

    public function test_super_admin_role_with_the_permissions_can_access_every_tool(): void
    {
        $user = $this->userWithRole(
            config('filament-shield.super_admin.name'),
            array_keys(ObservabilityAccess::shieldPermissions()),
        );

        foreach (['viewHorizon', 'viewLogViewer', 'downloadLogFile', 'deleteLogFolder'] as $ability) {
            $this->assertTrue(Gate::forUser($user)->allows($ability), $ability);
        }
    }

    public function test_pulse_is_gone(): void
    {
        $this->assertFalse(Gate::has('viewPulse'));
        $this->assertArrayNotHasKey('laravel/pulse', json_decode(file_get_contents(base_path('composer.json')), true)['require']);
        $this->get('/pulse')->assertNotFound();
    }

    public function test_role_without_observability_permissions_is_denied(): void
    {
        $user = $this->userWithRole('__observability_none__');

        $this->assertFalse(ObservabilityAccess::allowed($user));
        $this->assertFalse(Gate::forUser($user)->allows('viewHorizon'));
        $this->assertFalse(Gate::forUser($user)->allows('viewLogViewer'));
    }

    public function test_horizon_and_log_viewer_are_granted_independently(): void
    {
        $horizonOnly = $this->userWithRole('__observability_horizon__', [ObservabilityAccess::VIEW_HORIZON]);
        $logsOnly = $this->userWithRole('__observability_logs__', [ObservabilityAccess::VIEW_LOG_VIEWER]);

        $this->assertTrue(Gate::forUser($horizonOnly)->allows('viewHorizon'));
        $this->assertFalse(Gate::forUser($horizonOnly)->allows('viewLogViewer'));
        $this->assertTrue(ObservabilityAccess::allowed($horizonOnly));

        $this->assertFalse(Gate::forUser($logsOnly)->allows('viewHorizon'));
        $this->assertTrue(Gate::forUser($logsOnly)->allows('viewLogViewer'));
        $this->assertFalse(Gate::forUser($logsOnly)->allows('downloadLogFile'));
        $this->assertFalse(Gate::forUser($logsOnly)->allows('deleteLogFile'));
    }

    public function test_log_download_and_delete_require_view_permission(): void
    {
        $withoutView = $this->userWithRole('__observability_no_view__', [
            ObservabilityAccess::DOWNLOAD_LOGS,
            ObservabilityAccess::DELETE_LOGS,
        ]);
        $withView = $this->userWithRole('__observability_full_logs__', [
            ObservabilityAccess::VIEW_LOG_VIEWER,
            ObservabilityAccess::DOWNLOAD_LOGS,
            ObservabilityAccess::DELETE_LOGS,
        ]);

        $this->assertFalse(Gate::forUser($withoutView)->allows('downloadLogFile'));
        $this->assertFalse(Gate::forUser($withoutView)->allows('deleteLogFile'));

        foreach (['downloadLogFile', 'downloadLogFolder', 'deleteLogFile', 'deleteLogFolder'] as $ability) {
            $this->assertTrue(Gate::forUser($withView)->allows($ability), $ability);
        }
    }

    public function test_permissions_do_not_count_without_unrestricted_business_entity_access(): void
    {
        $restricted = $this->userWithRole(
            '__observability_restricted__',
            array_keys(ObservabilityAccess::shieldPermissions()),
            unrestricted: false,
        );

        $this->assertFalse(ObservabilityAccess::allowed($restricted));
        $this->assertFalse(ObservabilityAccess::canViewHorizon($restricted));
        $this->assertFalse(ObservabilityAccess::canViewLogViewer($restricted));
        $this->assertFalse(ObservabilityAccess::canDownloadLogs($restricted));
        $this->assertFalse(ObservabilityAccess::canDeleteLogs($restricted));

        foreach (['viewHorizon', 'viewLogViewer', 'downloadLogFile', 'downloadLogFolder', 'deleteLogFile', 'deleteLogFolder'] as $ability) {
            $this->assertFalse(Gate::forUser($restricted)->allows($ability), $ability);
        }

        $restricted->forceFill(['access_all_business_entities' => true])->save();

        $this->assertTrue(ObservabilityAccess::canViewHorizon($restricted->fresh()));
        $this->assertTrue(ObservabilityAccess::canDeleteLogs($restricted->fresh()));
    }

    public function test_horizon_over_http_follows_view_horizon_and_unrestricted_reach(): void
    {
        $this->get('/horizon')->assertForbidden();

        $allowed = $this->userWithRole('__observability_horizon__', [ObservabilityAccess::VIEW_HORIZON]);
        $logsOnly = $this->userWithRole('__observability_logs__', [ObservabilityAccess::VIEW_LOG_VIEWER]);
        $restricted = $this->userWithRole('__observability_horizon__', [ObservabilityAccess::VIEW_HORIZON], unrestricted: false);
        $withoutPermission = $this->userWithRole('__observability_none__');

        $this->actingAs($allowed)->get('/horizon')->assertOk();
        $this->actingAs($logsOnly)->get('/horizon')->assertForbidden();
        $this->actingAs($restricted)->get('/horizon')->assertForbidden();
        $this->actingAs($withoutPermission)->get('/horizon')->assertForbidden();
    }

    public function test_account_deactivated_after_login_loses_horizon_ui_and_api(): void
    {
        $superAdmin = $this->userWithRole(
            config('filament-shield.super_admin.name'),
            array_keys(ObservabilityAccess::shieldPermissions()),
        );
        $holder = $this->userWithRole('__observability_horizon__', [ObservabilityAccess::VIEW_HORIZON]);

        foreach ([$superAdmin, $holder] as $user) {
            $this->actingAs($user)->get('/horizon')->assertOk();
            $this->actingAs($user)->getJson('/horizon/api/stats')->assertOk();

            // Deactivated by someone else while this session stays open.
            User::query()->whereKey($user->getKey())->update(['login_disabled_at' => now()]);

            $this->actingAs($user->fresh())->get('/horizon')->assertForbidden();
            $this->actingAs($user->fresh())->getJson('/horizon/api/stats')->assertForbidden();

            foreach (['viewHorizon', 'viewLogViewer', 'downloadLogFile', 'deleteLogFile'] as $ability) {
                $this->assertFalse(Gate::forUser($user->fresh())->allows($ability), $ability);
            }
        }
    }

    public function test_deactivated_account_is_refused_before_any_gate_runs(): void
    {
        // Stands in for an authorization that would let everyone through.
        $authUsing = Horizon::$authUsing;
        Horizon::auth(fn (): bool => true);

        try {
            $user = $this->userWithRole('__observability_none__');

            $this->actingAs($user)->get('/horizon')->assertOk();

            User::query()->whereKey($user->getKey())->update(['login_disabled_at' => now()]);

            $this->actingAs($user->fresh())->get('/horizon')->assertForbidden();
            $this->actingAs($user->fresh())->getJson('/horizon/api/stats')->assertForbidden();
        } finally {
            Horizon::$authUsing = $authUsing;
        }
    }

    public function test_admin_sidebar_footer_links_follow_each_permission(): void
    {
        $this->withoutVite();

        $superAdmin = config('filament-shield.super_admin.name');
        $horizon = 'href="'.url('/horizon').'"';
        $logViewer = 'href="'.url('/log-viewer').'"';

        $this->actingAs($this->userWithRole($superAdmin, array_keys(ObservabilityAccess::shieldPermissions())))
            ->get('/admin')
            ->assertOk()
            ->assertSee($horizon, false)
            ->assertSee($logViewer, false);

        $this->actingAs($this->userWithRole($superAdmin, [ObservabilityAccess::VIEW_LOG_VIEWER]))
            ->get('/admin')
            ->assertOk()
            ->assertDontSee($horizon, false)
            ->assertSee($logViewer, false);

        $this->actingAs($this->userWithRole($superAdmin, array_keys(ObservabilityAccess::shieldPermissions()), unrestricted: false))
            ->get('/admin')
            ->assertOk()
            ->assertDontSee($horizon, false)
            ->assertDontSee($logViewer, false);

        $this->actingAs($this->userWithRole($superAdmin))
            ->get('/admin')
            ->assertOk()
            ->assertDontSee($horizon, false)
            ->assertDontSee($logViewer, false);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function userWithRole(string $roleName, array $permissions = [], bool $unrestricted = true): User
    {
        $role = Role::findOrCreate($roleName, 'web');
        $role->syncPermissions($permissions);

        $user = User::factory()->create(['access_all_business_entities' => $unrestricted]);
        $user->assignRole($role);

        return $user->fresh();
    }
}
