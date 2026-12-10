<?php

namespace Tests\Feature;

use App\Filament\Resources\ProblemReportCategoryResource\Pages\ManageProblemReportCategories;
use App\Models\BusinessEntity;
use App\Models\ProblemReportCategory;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * PIC lokasi/cakupan diatur dari form master: pilihannya hanya pemroses laporan
 * di badan usaha yang boleh dilihat admin, dan PIC di luar jangkauannya tidak
 * terlihat maupun terhapus.
 */
class ProblemReportCategoryPicTest extends TestCase
{
    use DatabaseTransactions;

    private BusinessEntity $own;

    private BusinessEntity $other;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_pic_candidates_are_active_report_processors_in_business_entities_the_admin_may_see(): void
    {
        $admin = $this->scopedAdmin();
        $processor = $this->processor($this->own);
        $elsewhere = $this->processor($this->other);
        $disabled = $this->processor($this->own, ['login_disabled' => true]);
        $employee = User::factory()->create(['business_entity_id' => $this->own->id]);

        $candidates = ProblemReportCategory::constrainPicCandidates(User::query(), $admin)
            ->whereKey([$admin->id, $processor->id, $elsewhere->id, $disabled->id, $employee->id])
            ->pluck('id')
            ->all();

        $this->assertSame([$processor->id], $candidates);
    }

    public function test_attached_pic_who_lost_the_permission_stays_selectable_so_they_can_be_removed(): void
    {
        $admin = $this->scopedAdmin();
        $former = User::factory()->create(['business_entity_id' => $this->own->id]);
        $location = ProblemReportCategory::create(['name' => 'HO-uji-pic']);
        $location->pics()->attach($former);

        $forThisLocation = ProblemReportCategory::constrainPicCandidates(User::query(), $admin, $location)->whereKey($former->id)->exists();
        $forNewLocation = ProblemReportCategory::constrainPicCandidates(User::query(), $admin)->whereKey($former->id)->exists();

        $this->assertTrue($forThisLocation);
        $this->assertFalse($forNewLocation);
    }

    public function test_admin_assigns_pics_when_creating_a_location(): void
    {
        $this->actingAs($this->scopedAdmin());
        $processor = $this->processor($this->own);

        Livewire::test(ManageProblemReportCategories::class)
            ->callAction('create', data: ['name' => 'TOKO-uji-pic', 'pics' => [$processor->id]])
            ->assertHasNoActionErrors();

        $location = ProblemReportCategory::query()->where('name', 'TOKO-uji-pic')->sole();
        $this->assertSame([$processor->id], $location->pics()->pluck('users.id')->all());
    }

    public function test_saving_the_form_keeps_pics_outside_the_admins_business_entities(): void
    {
        $this->actingAs($this->scopedAdmin());
        $hidden = $this->processor($this->other);
        $replaced = $this->processor($this->own);
        $replacement = $this->processor($this->own);
        $location = ProblemReportCategory::create(['name' => 'HO-uji-pic']);
        $location->pics()->attach([$hidden->id, $replaced->id]);

        Livewire::test(ManageProblemReportCategories::class)
            ->callTableAction('edit', $location, data: ['pics' => [$replacement->id]])
            ->assertHasNoTableActionErrors();

        $this->assertEqualsCanonicalizing([$hidden->id, $replacement->id], $location->pics()->pluck('users.id')->all());
    }

    public function test_form_rejects_a_pic_the_admin_may_not_see(): void
    {
        $this->actingAs($this->scopedAdmin());
        $elsewhere = $this->processor($this->other);
        $location = ProblemReportCategory::create(['name' => 'HO-uji-pic']);

        Livewire::test(ManageProblemReportCategories::class)
            ->callTableAction('edit', $location, data: ['pics' => [$elsewhere->id]])
            ->assertHasTableActionErrors(['pics.0']);

        $this->assertSame([], $location->pics()->pluck('users.id')->all());
    }

    public function test_table_names_visible_pics_and_only_counts_the_others(): void
    {
        $this->actingAs($this->scopedAdmin());
        $visible = $this->processor($this->own, ['name' => 'PIC Terlihat']);
        $hidden = $this->processor($this->other, ['name' => 'PIC Tersembunyi']);
        $location = ProblemReportCategory::create(['name' => 'HO-uji-pic']);
        $location->pics()->attach([$visible->id, $hidden->id]);
        $elsewhere = ProblemReportCategory::create(['name' => 'TOKO-LAIN-uji-pic']);
        $elsewhere->pics()->attach($hidden);
        $empty = ProblemReportCategory::create(['name' => 'MESS-uji-pic']);

        Livewire::test(ManageProblemReportCategories::class)
            ->assertTableColumnStateSet('pic_names', ['PIC Terlihat', '+1 di luar akses Anda'], $location)
            ->assertTableColumnStateSet('pic_names', ['+1 di luar akses Anda'], $elsewhere)
            ->assertTableColumnStateSet('pic_names', null, $empty);
    }

    public function test_edit_form_tells_the_admin_about_pics_it_does_not_show(): void
    {
        $this->actingAs($this->scopedAdmin());
        $hidden = $this->processor($this->other, ['name' => 'PIC Tersembunyi']);
        $elsewhere = ProblemReportCategory::create(['name' => 'TOKO-LAIN-uji-pic']);
        $elsewhere->pics()->attach($hidden);
        $own = ProblemReportCategory::create(['name' => 'HO-uji-pic']);
        $own->pics()->attach($this->processor($this->own));

        Livewire::test(ManageProblemReportCategories::class)
            ->mountTableAction('edit', $elsewhere)
            ->assertMountedActionModalSee('1 PIC di luar akses Anda tetap terpasang')
            ->assertMountedActionModalDontSee('PIC Tersembunyi');

        Livewire::test(ManageProblemReportCategories::class)
            ->mountTableAction('edit', $own)
            ->assertMountedActionModalDontSee('di luar akses Anda');
    }

    /**
     * Admin master yang hanya berakses ke badan usahanya sendiri, seperti staf
     * GA sebuah badan usaha.
     */
    private function scopedAdmin(): User
    {
        $this->own = BusinessEntity::factory()->create();
        $this->other = BusinessEntity::factory()->create();

        $admin = User::factory()->create(['business_entity_id' => $this->own->id, 'access_all_business_entities' => false]);
        $admin->givePermissionTo(array_map(
            fn (string $ability): Permission => Permission::findOrCreate("{$ability}:ProblemReportCategory", 'web'),
            ['ViewAny', 'View', 'Create', 'Update'],
        ));

        return $admin;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function processor(BusinessEntity $entity, array $attributes = []): User
    {
        $user = User::factory()->create(['business_entity_id' => $entity->id, ...$attributes]);
        $user->givePermissionTo(Permission::findOrCreate('Process:ProblemReport', 'web'));

        return $user;
    }
}
