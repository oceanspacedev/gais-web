<?php

namespace Tests\Feature;

use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\BusinessEntity;
use App\Models\User;
use App\Support\AuditedImpersonateManager;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use STS\FilamentImpersonate\Actions\Impersonate;
use STS\FilamentImpersonate\Facades\Impersonation;
use Tests\TestCase;

class UserImpersonationTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Impersonation is limited to the impersonator's business entities, so
     * every user in these tests shares one entity.
     */
    private BusinessEntity $entity;

    protected function setUp(): void
    {
        parent::setUp();

        config(['permission.cache.store' => 'array']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        foreach (['Impersonate:User', 'ViewAny:User', 'View:User', 'Update:User'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $this->entity = BusinessEntity::create(['name' => '__impersonate_entity__']);
    }

    public function test_shield_exposes_impersonate_as_a_user_resource_permission(): void
    {
        $permissions = FilamentShield::getResourcePolicyActionsWithPermissions(UserResource::class);

        $this->assertSame('Impersonate:User', $permissions['impersonate'] ?? null);
        $this->assertContains('impersonate', config('filament-shield.policies.single_parameter_methods'));
    }

    public function test_impersonate_texts_use_the_shared_wording_in_both_languages(): void
    {
        app()->setLocale('id');

        $this->assertSame('Masuk sebagai akun lain', FilamentShield::getAffixLabel('impersonate'));
        $this->assertSame('Masuk sebagai', __('filament-impersonate::action.label'));
        $this->assertSame('Masuk sebagai Budi?', __('filament-impersonate::action.modal_heading', ['name' => 'Budi']));
        $this->assertSame('Anda sedang masuk sebagai', __('filament-impersonate::banner.impersonating'));
        $this->assertSame('Kembali ke akun saya', __('filament-impersonate::banner.leave'));

        app()->setLocale('en');

        $this->assertSame('Sign in as another account', FilamentShield::getAffixLabel('impersonate'));
        $this->assertSame('Sign in as', __('filament-impersonate::action.label'));
        $this->assertSame('You are signed in as', __('filament-impersonate::banner.impersonating'));
        $this->assertSame('Back to my account', __('filament-impersonate::banner.leave'));
    }

    public function test_the_impersonation_manager_is_the_audited_one(): void
    {
        $this->assertInstanceOf(AuditedImpersonateManager::class, Impersonation::getFacadeRoot());
    }

    public function test_impersonate_requires_the_shield_permission(): void
    {
        $withoutPermission = $this->userWithRole('__impersonate_none__', ['ViewAny:User']);
        $withPermission = $this->userWithRole('__impersonate_allowed__', ['ViewAny:User', 'Impersonate:User']);

        $this->assertFalse($withoutPermission->canImpersonate());
        $this->assertTrue($withPermission->canImpersonate());
    }

    public function test_account_with_login_disabled_cannot_impersonate(): void
    {
        $impersonator = $this->userWithRole('__impersonate_allowed__', ['Impersonate:User']);
        $impersonator->update(['login_disabled' => true]);

        $this->assertFalse($impersonator->fresh()->canImpersonate());
    }

    public function test_target_with_login_disabled_cannot_be_impersonated(): void
    {
        $target = $this->userWithRole('__impersonate_target__');

        $this->actingAs($this->userWithRole('__impersonate_allowed__', ['Impersonate:User']));
        $this->assertTrue($target->fresh()->canBeImpersonated());

        $target->update(['login_disabled' => true]);
        $this->assertFalse($target->fresh()->canBeImpersonated());
    }

    public function test_limited_impersonator_cannot_impersonate_a_target_that_reaches_more_business_entities(): void
    {
        $impersonator = $this->userWithRole('__impersonate_allowed__', ['Impersonate:User']);
        $target = $this->userWithRole('__impersonate_target__');
        $this->actingAs($impersonator);

        // Sama-sama di badan usaha pelaku, tetapi target menjangkau semua badan usaha.
        $target->update(['access_all_business_entities' => true]);
        $this->assertFalse($target->fresh()->canBeImpersonated());

        // Target dengan akses tambahan ke badan usaha yang tidak dijangkau pelaku.
        $otherEntity = BusinessEntity::create(['name' => '__impersonate_other_entity__']);
        $target->update(['access_all_business_entities' => false]);
        $target->accessibleBusinessEntities()->attach($otherEntity);
        $this->assertFalse($target->fresh()->canBeImpersonated());

        $impersonator->accessibleBusinessEntities()->attach($otherEntity);
        $this->actingAs($impersonator->fresh());
        $this->assertTrue($target->fresh()->canBeImpersonated());

        // Pelaku yang menjangkau semua badan usaha boleh, termasuk target yang juga begitu.
        $target->update(['access_all_business_entities' => true]);
        $impersonator->update(['access_all_business_entities' => true]);
        $this->actingAs($impersonator->fresh());
        $this->assertTrue($target->fresh()->canBeImpersonated());
    }

    public function test_target_holding_a_permission_the_impersonator_lacks_cannot_be_impersonated(): void
    {
        $impersonator = $this->userWithRole('__impersonate_allowed__', ['ViewAny:User', 'Impersonate:User']);
        // Role yang dicakup pelaku dihitung sekali per request, jadi semua role dibuat lebih dulu.
        $subset = $this->userWithRole('__impersonate_subset__', ['ViewAny:User']);
        $wider = $this->userWithRole('__impersonate_wider__', ['ViewAny:User', 'Update:User']);
        $target = $this->userWithRole('__impersonate_target__');
        $this->actingAs($impersonator);

        // Lewat role.
        $this->assertTrue($subset->canBeImpersonated());
        $this->assertFalse($wider->canBeImpersonated());

        // Lewat permission langsung.
        $target->givePermissionTo('ViewAny:User');
        $this->assertTrue($target->fresh()->canBeImpersonated());

        $target->givePermissionTo('Update:User');
        $this->assertFalse($target->fresh()->canBeImpersonated());

        // Permission langsung milik pelaku ikut dihitung.
        $impersonator->givePermissionTo('Update:User');
        $this->actingAs($impersonator->fresh());
        $this->assertTrue($target->fresh()->canBeImpersonated());
    }

    public function test_subset_rule_also_applies_to_a_super_admin_impersonator(): void
    {
        // Role super_admin hanya berisi baris permission, tanpa Gate::before.
        $superAdmin = $this->userWithRole(config('filament-shield.super_admin.name'), ['ViewAny:User', 'Impersonate:User']);
        $superAdmin->update(['access_all_business_entities' => true]);
        $subset = $this->userWithRole('__impersonate_subset__', ['ViewAny:User']);
        $wider = $this->userWithRole('__impersonate_wider__', ['ViewAny:User', 'Update:User']);
        $this->actingAs($superAdmin->fresh());

        $this->assertTrue($subset->canBeImpersonated());
        $this->assertFalse($wider->canBeImpersonated());
    }

    public function test_only_panel_users_can_be_impersonated(): void
    {
        $this->actingAs($this->userWithRole('__impersonate_allowed__', ['Impersonate:User']));

        $this->assertTrue($this->userWithRole('__impersonate_target__')->canBeImpersonated());
        $this->assertFalse(User::factory()->create(['business_entity_id' => $this->entity->id])->canBeImpersonated());
    }

    public function test_users_outside_the_impersonators_business_entities_cannot_be_impersonated(): void
    {
        $otherEntity = BusinessEntity::create(['name' => '__impersonate_other_entity__']);
        $target = $this->userWithRole('__impersonate_target__');
        $target->update(['business_entity_id' => $otherEntity->id]);

        $this->actingAs($this->userWithRole('__impersonate_allowed__', ['Impersonate:User']));
        $this->assertFalse($target->fresh()->canBeImpersonated());

        // Super admin menjangkau semua badan usaha lewat flag, bukan lewat rolenya.
        $superAdmin = $this->userWithRole(config('filament-shield.super_admin.name'));
        $this->actingAs($superAdmin);
        $this->assertFalse($target->fresh()->canBeImpersonated());

        $superAdmin->update(['access_all_business_entities' => true]);
        $this->actingAs($superAdmin->fresh());
        $this->assertTrue($target->fresh()->canBeImpersonated());
    }

    public function test_super_admin_cannot_be_impersonated(): void
    {
        $superAdminRole = config('filament-shield.super_admin.name');
        $target = $this->userWithRole($superAdminRole);

        $this->actingAs($this->userWithRole('__impersonate_allowed__', ['Impersonate:User']));
        $this->assertFalse($target->canBeImpersonated());

        $superAdmin = $this->userWithRole($superAdminRole);
        $superAdmin->update(['access_all_business_entities' => true]);
        $this->actingAs($superAdmin->fresh());
        $this->assertFalse($target->canBeImpersonated());
    }

    public function test_table_action_is_hidden_without_permission(): void
    {
        $target = $this->userWithRole('__impersonate_target__');

        $this->actingAs($this->userWithRole('__impersonate_none__', ['ViewAny:User']));

        Livewire::test(ListUsers::class)
            ->assertActionHidden(TestAction::make('impersonate')->table($target));
    }

    public function test_edit_header_action_is_hidden_without_permission(): void
    {
        $target = $this->userWithRole('__impersonate_target__');

        $this->actingAs($this->userWithRole('__impersonate_none__', ['ViewAny:User', 'View:User', 'Update:User']));

        Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
            ->assertActionHidden('impersonate');
    }

    public function test_forged_action_calls_without_permission_do_not_switch_the_user(): void
    {
        $actor = $this->userWithRole('__impersonate_none__', ['ViewAny:User', 'View:User', 'Update:User']);
        $target = $this->userWithRole('__impersonate_target__');

        $this->actingAs($actor);

        Livewire::test(ListUsers::class)
            ->call('mountAction', 'impersonate', [], ['table' => true, 'recordKey' => (string) $target->getKey()])
            ->call('callMountedAction')
            ->assertNoRedirect();

        Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
            ->call('mountAction', 'impersonate')
            ->call('callMountedAction')
            ->assertNoRedirect();

        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertFalse(session()->has('impersonated_by'));
        $this->assertSame($actor->getKey(), Filament::auth()->id());
    }

    public function test_table_action_impersonates_the_selected_user(): void
    {
        $impersonator = $this->userWithRole('__impersonate_allowed__', ['ViewAny:User', 'Impersonate:User']);
        $target = $this->userWithRole('__impersonate_target__');

        $this->actingAs($impersonator);

        Livewire::test(ListUsers::class)
            ->assertActionVisible(TestAction::make('impersonate')->table($target))
            ->assertActionHidden(TestAction::make('impersonate')->table($impersonator))
            ->callAction(TestAction::make('impersonate')->table($target))
            ->assertRedirect(Filament::getPanel('admin')->getUrl());

        $this->assertTrue(Impersonation::isImpersonating());
        $this->assertSame($impersonator->getKey(), Impersonation::getImpersonatorId());
        $this->assertSame($impersonator->getKey(), session('impersonated_by'));
        $this->assertSame(UserResource::getUrl('index'), session('impersonate.back_to'));
        $this->assertSame($target->getKey(), Filament::auth()->id());
    }

    public function test_edit_header_action_impersonates_and_returns_to_the_users_index(): void
    {
        $impersonator = $this->userWithRole('__impersonate_allowed__', ['ViewAny:User', 'View:User', 'Update:User', 'Impersonate:User']);
        $target = $this->userWithRole('__impersonate_target__');

        $this->actingAs($impersonator);

        Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
            ->callAction('impersonate')
            ->assertRedirect(Filament::getPanel('admin')->getUrl());

        $this->assertSame($impersonator->getKey(), session('impersonated_by'));
        $this->assertSame(UserResource::getUrl('index'), session('impersonate.back_to'));
        $this->assertSame($target->getKey(), Filament::auth()->id());
    }

    public function test_action_asks_for_confirmation_with_the_target_name(): void
    {
        $impersonator = $this->userWithRole('__impersonate_allowed__', ['ViewAny:User', 'Impersonate:User']);
        $target = $this->userWithRole('__impersonate_target__');

        // The expected sentences are the Indonesian ones, whatever APP_LOCALE the checkout runs with.
        app()->setLocale('id');

        $this->actingAs($impersonator);

        Livewire::test(ListUsers::class)
            ->mountAction(TestAction::make('impersonate')->table($target))
            ->assertMountedActionModalSee('Masuk sebagai '.$target->name.'?')
            ->assertMountedActionModalSee('Semua tindakan selama sesi ini tercatat atas nama akun tersebut.');

        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($impersonator->getKey(), Filament::auth()->id());
    }

    public function test_users_table_checks_targets_without_queries_per_row(): void
    {
        $impersonator = $this->userWithRole('__impersonate_allowed__', ['ViewAny:User', 'Impersonate:User']);
        $this->actingAs($impersonator);

        $countQueries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();

            Livewire::test(ListUsers::class)->searchTable('__impersonate_row__');

            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $addTargets = function (int $count): void {
            foreach (range(1, $count) as $ignored) {
                $target = $this->userWithRole('__impersonate_target__', ['ViewAny:User']);
                $target->update(['name' => '__impersonate_row__ '.$target->getKey()]);
                $target->givePermissionTo('ViewAny:User');
            }
        };

        $addTargets(2);
        $countQueries();
        $withTwo = $countQueries();

        $addTargets(4);
        $withSix = $countQueries();

        $this->assertSame($withTwo, $withSix);
    }

    public function test_revoking_the_permission_from_the_role_hides_and_blocks_the_action(): void
    {
        $impersonator = $this->userWithRole('__impersonate_revoked__', ['ViewAny:User', 'Impersonate:User']);
        $target = $this->userWithRole('__impersonate_target__');

        $this->actingAs($impersonator);

        Livewire::test(ListUsers::class)
            ->assertActionVisible(TestAction::make('impersonate')->table($target));

        Role::findByName('__impersonate_revoked__', 'web')->revokePermissionTo('Impersonate:User');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $impersonator = $impersonator->fresh();
        $this->actingAs($impersonator);

        $this->assertFalse($impersonator->canImpersonate());

        Livewire::test(ListUsers::class)
            ->assertActionHidden(TestAction::make('impersonate')->table($target));

        // Tombol tersembunyi; aksi plugin juga menolak bila dipanggil langsung.
        $this->assertFalse((new Impersonate('impersonate'))->impersonate($target));
        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($impersonator->getKey(), Filament::auth()->id());
    }

    public function test_leave_route_returns_to_the_users_index_and_both_steps_are_logged(): void
    {
        $impersonator = $this->userWithRole('__impersonate_allowed__', ['ViewAny:User', 'Impersonate:User']);
        $target = $this->userWithRole('__impersonate_target__');

        Log::spy();
        $this->impersonate($impersonator, $target);

        $this->assertSame($target->getKey(), Filament::auth()->id());

        $this->get(route('filament-impersonate.leave'))
            ->assertRedirect(UserResource::getUrl('index'));

        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($impersonator->getKey(), Filament::auth()->id());

        $context = fn (array $context): bool => $context['impersonator_id'] === $impersonator->getKey()
            && $context['impersonated_id'] === $target->getKey()
            && array_key_exists('ip', $context);

        Log::shouldHaveReceived('info')->with('Impersonation started.', \Mockery::on($context))->once();
        Log::shouldHaveReceived('info')->with('Impersonation ended.', \Mockery::on($context))->once();
    }

    public function test_leave_route_without_impersonation_changes_nothing(): void
    {
        $user = $this->userWithRole('__impersonate_allowed__', ['ViewAny:User', 'Impersonate:User']);

        Log::spy();

        $this->actingAs($user)
            ->get(route('filament-impersonate.leave'))
            ->assertRedirect('/');

        $this->assertSame($user->getKey(), Filament::auth()->id());
        Log::shouldNotHaveReceived('info');
    }

    public function test_leave_logs_out_when_the_impersonator_was_deleted(): void
    {
        $impersonator = $this->userWithRole('__impersonate_allowed__', ['ViewAny:User', 'Impersonate:User']);
        $target = $this->userWithRole('__impersonate_target__');

        $this->impersonate($impersonator, $target);
        $impersonator->delete();

        $this->assertImpersonatorMayNotReturn($impersonator, $target);
    }

    public function test_leave_logs_out_when_the_impersonator_lost_the_permission(): void
    {
        $impersonator = $this->userWithRole('__impersonate_revoked__', ['ViewAny:User', 'Impersonate:User']);
        $target = $this->userWithRole('__impersonate_target__');

        $this->impersonate($impersonator, $target);
        Role::findByName('__impersonate_revoked__', 'web')->revokePermissionTo('Impersonate:User');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertImpersonatorMayNotReturn($impersonator, $target);
    }

    public function test_leave_logs_out_when_the_impersonator_was_deactivated(): void
    {
        $impersonator = $this->userWithRole('__impersonate_allowed__', ['ViewAny:User', 'Impersonate:User']);
        $target = $this->userWithRole('__impersonate_target__');

        $this->impersonate($impersonator, $target);
        $impersonator->update(['login_disabled' => true]);

        $this->assertImpersonatorMayNotReturn($impersonator, $target);
    }

    public function test_leave_clears_leftover_keys_of_a_guest(): void
    {
        $impersonator = $this->userWithRole('__impersonate_allowed__', ['ViewAny:User', 'Impersonate:User']);

        Log::spy();

        $this->withSession([
            'impersonated_by' => $impersonator->getKey(),
            'impersonator_guard' => 'web',
            'impersonator_guard_using' => 'web',
        ])
            ->get(route('filament-impersonate.leave'))
            ->assertRedirect(Filament::getPanel('admin')->getLoginUrl())
            ->assertSessionMissing('impersonated_by')
            ->assertSessionMissing('impersonator_guard');

        $this->assertGuest();
        Log::shouldNotHaveReceived('warning');
    }

    public function test_logout_while_impersonating_logs_the_end(): void
    {
        $impersonator = $this->userWithRole('__impersonate_allowed__', ['ViewAny:User', 'Impersonate:User']);
        $target = $this->userWithRole('__impersonate_target__');

        $this->impersonate($impersonator, $target);
        Log::spy();

        $this->post(Filament::getPanel('admin')->getLogoutUrl())->assertRedirect();

        $this->assertGuest();
        $this->assertFalse(Impersonation::isImpersonating());
        Log::shouldHaveReceived('info')->with('Impersonation ended.', \Mockery::on(
            fn (array $context): bool => $context['impersonator_id'] === $impersonator->getKey()
                && array_key_exists('impersonated_id', $context)
                && array_key_exists('ip', $context)
        ))->once();
    }

    public function test_banner_shows_both_accounts_in_indonesian_and_english(): void
    {
        $this->withoutVite();

        $impersonator = $this->userWithRole('__impersonate_allowed__', ['ViewAny:User', 'Impersonate:User']);
        $impersonator->update(['name' => '__impersonate_pelaku__']);
        $target = $this->userWithRole('__impersonate_target__');
        $target->update(['name' => '__impersonate_sasaran__']);

        $this->actingAs($impersonator)
            ->get('/admin')
            ->assertOk()
            ->assertDontSee('impersonate-banner', false);

        $this->impersonate($impersonator, $target);

        $this->withSession(['locale' => 'id'])
            ->get('/admin')
            ->assertOk()
            ->assertSee('id="impersonate-banner"', false)
            ->assertSeeInOrder([
                'Anda sedang masuk sebagai',
                '__impersonate_sasaran__',
                'Akun Anda:',
                '__impersonate_pelaku__',
                'href="'.route('filament-impersonate.leave').'"',
                'Kembali ke akun saya',
            ], false);

        $this->withSession(['locale' => 'en'])
            ->get('/admin')
            ->assertOk()
            ->assertSeeInOrder([
                'You are signed in as',
                '__impersonate_sasaran__',
                'Your account:',
                '__impersonate_pelaku__',
                'Back to my account',
            ], false);
    }

    public function test_edit_page_shows_impersonate_header_action(): void
    {
        $target = $this->userWithRole('__impersonate_target__');

        $this->actingAs($this->userWithRole('__impersonate_allowed__', [
            'ViewAny:User',
            'View:User',
            'Update:User',
            'Impersonate:User',
        ]));

        Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
            ->assertActionVisible('impersonate');
    }

    private function impersonate(User $impersonator, User $target): void
    {
        $this->actingAs($impersonator);

        Livewire::test(ListUsers::class)
            ->callAction(TestAction::make('impersonate')->table($target));

        $this->assertSame($target->getKey(), Filament::auth()->id());
    }

    /**
     * The leave route ends the whole session instead of signing the impersonator back in.
     */
    private function assertImpersonatorMayNotReturn(User $impersonator, User $target): void
    {
        Log::spy();
        $token = session()->token();

        $this->get(route('filament-impersonate.leave'))
            ->assertRedirect(Filament::getPanel('admin')->getLoginUrl())
            ->assertSessionMissing('impersonated_by')
            ->assertSessionMissing('impersonate.back_to');

        $this->assertGuest();
        $this->assertNotSame($token, session()->token());

        Log::shouldHaveReceived('warning')->with('Impersonation ended: the impersonator may not return.', \Mockery::on(
            fn (array $context): bool => $context['impersonator_id'] === $impersonator->getKey()
                && $context['impersonated_id'] === $target->getKey()
                && array_key_exists('ip', $context)
        ))->once();
    }

    /**
     * @param  list<string>  $permissions
     */
    private function userWithRole(string $roleName, array $permissions = []): User
    {
        $role = Role::findOrCreate($roleName, 'web');
        $role->syncPermissions($permissions);

        $user = User::factory()->create(['business_entity_id' => $this->entity->id]);
        $user->assignRole($role);

        return $user->fresh();
    }
}
