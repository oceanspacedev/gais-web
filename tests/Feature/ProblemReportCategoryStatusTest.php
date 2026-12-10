<?php

namespace Tests\Feature;

use App\Filament\Resources\ProblemReportCategoryResource\Pages\ManageProblemReportCategories;
use App\Models\ProblemReport;
use App\Models\ProblemReportCategory;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Jenis gangguan lama dinonaktifkan saat skema berganti ke lokasi/cakupan, dan
 * status nonaktif itu diikuti saringan dan master.
 */
class ProblemReportCategoryStatusTest extends TestCase
{
    use DatabaseTransactions;

    private const MIGRATION = 'migrations/2026_12_10_100004_deactivate_legacy_problem_report_categories.php';

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_migration_deactivates_categories_without_pic_and_keeps_configured_locations(): void
    {
        $general = ProblemReportCategory::create(['name' => 'UMUM-uji-status']);
        $software = ProblemReportCategory::create(['name' => 'SOFTWARE-uji-status']);
        $location = ProblemReportCategory::create(['name' => 'HO-uji-status']);
        $location->pics()->attach(User::factory()->create());
        $oldReport = ProblemReport::create(['user_id' => User::factory()->create()->id, 'problem_report_category_id' => $general->id, 'reported_at' => now()]);

        (require database_path(self::MIGRATION))->up();

        $this->assertFalse($general->refresh()->is_active);
        $this->assertFalse($software->refresh()->is_active);
        $this->assertTrue($location->refresh()->is_active);
        $this->assertSame('UMUM-uji-status', $oldReport->refresh()->category->name);
    }

    public function test_rolling_the_migration_back_reactivates_the_legacy_categories(): void
    {
        $general = ProblemReportCategory::create(['name' => 'UMUM-uji-status']);
        $migration = require database_path(self::MIGRATION);
        $migration->up();

        $migration->down();

        $this->assertTrue($general->refresh()->is_active);
    }

    public function test_filter_options_list_active_locations_first_and_mark_inactive_ones(): void
    {
        $inactive = ProblemReportCategory::create(['name' => 'AAA-UMUM-uji-status', 'is_active' => false]);
        $active = ProblemReportCategory::create(['name' => 'ZZZ-HO-uji-status']);

        $options = ProblemReportCategory::filterOptions();

        $this->assertSame('ZZZ-HO-uji-status', $options[$active->id]);
        $this->assertSame('AAA-UMUM-uji-status (nonaktif)', $options[$inactive->id]);
        $order = array_keys($options);
        $this->assertLessThan(array_search($inactive->id, $order, true), array_search($active->id, $order, true));
    }

    public function test_master_form_saves_the_active_switch_and_lists_inactive_locations_last(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = User::factory()->create(['access_all_business_entities' => true]);
        $admin->givePermissionTo(array_map(
            fn (string $ability): Permission => Permission::findOrCreate("{$ability}:ProblemReportCategory", 'web'),
            ['ViewAny', 'View', 'Create', 'Update'],
        ));
        $this->actingAs($admin);
        $active = ProblemReportCategory::create(['name' => 'ZZZ-uji-status-urut']);

        Livewire::test(ManageProblemReportCategories::class)
            ->callAction('create', data: ['name' => 'AAA-uji-status-urut', 'is_active' => false])
            ->assertHasNoActionErrors();

        $inactive = ProblemReportCategory::query()->where('name', 'AAA-uji-status-urut')->sole();
        $this->assertFalse($inactive->is_active);
        Livewire::test(ManageProblemReportCategories::class)
            ->searchTable('uji-status-urut')
            ->assertCanSeeTableRecords([$active, $inactive], inOrder: true);
    }
}
