<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ObservabilityAccess;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LogViewerAccessTest extends TestCase
{
    use DatabaseTransactions;

    /** A host that is neither APP_URL nor a Sanctum stateful domain. */
    private const HOST = 'https://gais.example.test';

    protected function setUp(): void
    {
        // phpunit.xml disables the log viewer; its routes only register when enabled at boot.
        $this->setLogViewerEnabled('true');

        parent::setUp();

        config([
            'permission.cache.store' => 'array',
            'app.url' => 'http://localhost',
            'log-viewer.api_stateful_domains' => ['localhost'],
            'sanctum.stateful' => ['localhost'],
        ]);

        foreach (array_keys(ObservabilityAccess::shieldPermissions()) as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->setLogViewerEnabled('false');
    }

    public function test_log_viewer_api_uses_the_web_session_on_a_host_that_is_not_app_url(): void
    {
        $middleware = app('router')->getRoutes()->getByName('log-viewer.folders')->gatherMiddleware();

        $this->assertContains('web', $middleware);

        $this->asSessionOf($this->userWithRole('__log_viewer_view__', [ObservabilityAccess::VIEW_LOG_VIEWER]))
            ->get(self::HOST.'/log-viewer/api/folders')
            ->assertOk();
    }

    public function test_log_viewer_page_opens_for_a_view_permission_holder(): void
    {
        $this->asSessionOf($this->userWithRole('__log_viewer_view__', [ObservabilityAccess::VIEW_LOG_VIEWER]))
            ->get(self::HOST.'/log-viewer')
            ->assertOk();
    }

    public function test_horizon_only_user_cannot_call_log_viewer_api(): void
    {
        $this->asSessionOf($this->userWithRole('__log_viewer_horizon__', [ObservabilityAccess::VIEW_HORIZON]))
            ->get(self::HOST.'/log-viewer/api/folders')
            ->assertForbidden();
    }

    public function test_permission_holder_without_unrestricted_reach_cannot_call_log_viewer_api(): void
    {
        $restricted = $this->userWithRole(
            '__log_viewer_all__',
            array_keys(ObservabilityAccess::shieldPermissions()),
            unrestricted: false,
        );

        $this->asSessionOf($restricted)
            ->get(self::HOST.'/log-viewer/api/folders')
            ->assertForbidden();
    }

    public function test_account_deactivated_after_login_loses_log_viewer_ui_and_api(): void
    {
        $superAdmin = $this->userWithRole(
            config('filament-shield.super_admin.name'),
            array_keys(ObservabilityAccess::shieldPermissions()),
        );
        $holder = $this->userWithRole('__log_viewer_view__', [ObservabilityAccess::VIEW_LOG_VIEWER]);

        foreach ([$superAdmin, $holder] as $user) {
            $this->asSessionOf($user)->get(self::HOST.'/log-viewer')->assertOk();
            $this->asSessionOf($user)->get(self::HOST.'/log-viewer/api/folders')->assertOk();

            // Deactivated by someone else while this session stays open.
            User::query()->whereKey($user->getKey())->update(['login_disabled_at' => now()]);

            $this->asSessionOf($user)->get(self::HOST.'/log-viewer')->assertForbidden();
            $this->asSessionOf($user)->get(self::HOST.'/log-viewer/api/folders')->assertForbidden();
        }
    }

    public function test_deactivated_account_is_refused_before_any_gate_runs(): void
    {
        // Stands in for a super role hook that would grant every ability.
        Gate::before(fn (): bool => true);

        $user = $this->userWithRole('__log_viewer_none__', []);

        $this->asSessionOf($user)->get(self::HOST.'/log-viewer/api/folders')->assertOk();

        User::query()->whereKey($user->getKey())->update(['login_disabled_at' => now()]);

        $this->asSessionOf($user)->get(self::HOST.'/log-viewer')->assertForbidden();
        $this->asSessionOf($user)->get(self::HOST.'/log-viewer/api/folders')->assertForbidden();
    }

    public function test_guest_cannot_call_log_viewer_api(): void
    {
        $this->withHeader('Referer', self::HOST.'/log-viewer')
            ->get(self::HOST.'/log-viewer/api/folders')
            ->assertForbidden();
    }

    private function asSessionOf(User $user): static
    {
        // The guard keeps the user of the previous request; each call here is a new request of this session.
        $this->app['auth']->forgetGuards();

        return $this->withSession([auth('web')->getName() => $user->getAuthIdentifier()])
            ->withHeader('Referer', self::HOST.'/log-viewer');
    }

    /**
     * @param  list<string>  $permissions
     */
    private function userWithRole(string $roleName, array $permissions, bool $unrestricted = true): User
    {
        $role = Role::findOrCreate($roleName, 'web');
        $role->syncPermissions($permissions);

        $user = User::factory()->create(['access_all_business_entities' => $unrestricted]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function setLogViewerEnabled(string $value): void
    {
        putenv('LOG_VIEWER_ENABLED='.$value);
        $_ENV['LOG_VIEWER_ENABLED'] = $value;
        $_SERVER['LOG_VIEWER_ENABLED'] = $value;
    }
}
