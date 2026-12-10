<?php

namespace Tests\Feature;

use App\Models\BusinessEntity;
use App\Models\Division;
use App\Models\ProblemReport;
use App\Models\ProblemReportCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\AssertsVisibilityContract;
use Tests\TestCase;

class ProblemReportVisibilityTest extends TestCase
{
    use AssertsVisibilityContract, DatabaseTransactions;

    public function test_policy_check_agrees_with_the_visibility_query(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $office = ProblemReportCategory::create(['name' => 'HO-test']);
        $store = ProblemReportCategory::create(['name' => 'TOKO-test']);
        $retired = ProblemReportCategory::create(['name' => 'UMUM-test', 'is_active' => false]);
        $gaDivision = Division::create(['name' => 'GA-test']);
        $shop = Division::create(['name' => 'SHOP-test']);

        $reporter = User::factory()->create();
        $shopReporter = User::factory()->create(['division_id' => $shop->id]);
        $viewAll = Permission::findOrCreate('ViewAll:ProblemReport', 'web');

        // GA dikenali dari izinnya, bukan dari divisi tempat akunnya tercatat.
        $viewers = [
            'reporter' => $reporter,
            'stranger' => User::factory()->create(),
            'ga without division' => User::factory()->create()->givePermissionTo($viewAll),
            'ga in a division' => User::factory()->create(['division_id' => $gaDivision->id])->givePermissionTo($viewAll),
            'colleague in ga division without permission' => User::factory()->create(['division_id' => $gaDivision->id]),
            'colleague in reporter division' => User::factory()->create(['division_id' => $shop->id]),
        ];

        $otherEntity = BusinessEntity::create(['name' => '__prv_other__']);
        $restrictedReporter = User::factory()->create(['business_entity_id' => BusinessEntity::create(['name' => '__prv_home__'])->id]);
        $viewers['restricted reporter'] = $restrictedReporter;

        $reports = [
            $this->report($reporter, $office),
            $this->report($reporter, $store),
            $this->report($reporter, null),
            $this->report($shopReporter, $office),
            $this->report(User::factory()->create(), $retired),
        ];
        $outside = $this->report($restrictedReporter, $office);
        $outside->forceFill(['business_entity_id' => $otherEntity->id])->save();
        $reports[] = $outside;
        $trashed = $this->report($reporter, $office);
        $trashed->delete();
        $retired->delete();

        $ids = [...array_map(fn (ProblemReport $report): int => $report->id, $reports), $trashed->id];
        $insideEntity = array_map(fn (ProblemReport $report): int => $report->id, array_slice($reports, 0, 5));

        // Lokasi apa pun, termasuk tanpa lokasi dan jenis lama yang sudah dihapus.
        $this->assertSame($insideEntity, $this->visibleIds($viewers['ga without division'], $ids), 'Lihat semua tetap dibatasi badan usaha.');
        $this->assertSame($insideEntity, $this->visibleIds($viewers['ga in a division'], $ids), 'Divisi GA sendiri tidak mempersempit laporan yang dilihatnya.');
        $this->assertSame([], $this->visibleIds($viewers['colleague in ga division without permission'], $ids));
        $this->assertSame([$reports[3]->id], $this->visibleIds($viewers['colleague in reporter division'], $ids));
        $this->assertSame([], $this->visibleIds($restrictedReporter, $ids), 'Laporan sendiri di badan usaha lain tetap tersembunyi.');
        $this->assertSame([$reports[0]->id, $reports[1]->id, $reports[2]->id], $this->visibleIds($viewers['reporter'], $ids));

        $this->assertQueryAndPolicyAgree(ProblemReport::class, $viewers, $ids, [
            'eager' => ['category'],
            'lazy' => [],
        ]);
    }

    private function report(User $user, ?ProblemReportCategory $category): ProblemReport
    {
        return ProblemReport::create([
            'user_id' => $user->id,
            'problem_report_category_id' => $category?->id,
            'reported_at' => now(),
        ]);
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function visibleIds(User $viewer, array $ids): array
    {
        return ProblemReport::query()->whereKey($ids)->visibleTo($viewer)->orderBy('id')->pluck('id')->all();
    }
}
