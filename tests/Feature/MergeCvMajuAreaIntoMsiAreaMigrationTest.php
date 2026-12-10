<?php

namespace Tests\Feature;

use App\Models\Area;
use App\Models\Division;
use App\Models\ItemRequest;
use App\Models\ItemRequestScope;
use App\Models\ItemRequestType;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\ItemRequestRecapExport;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * CV MAJU TECNOLOGI sudah bubar: areanya dilebur ke area PT MEDIA SELULAR
 * INDONESIA. Divisi dan cakupan pengajuannya pindah, lalu area lama dihapus,
 * supaya Rekap per Divisi hanya punya satu area yang memuat semua gudang.
 */
class MergeCvMajuAreaIntoMsiAreaMigrationTest extends TestCase
{
    use DatabaseTransactions;

    private const MIGRATION = 'migrations/2026_12_10_100006_merge_cv_maju_tecnologi_area_into_msi_area.php';

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_cv_maju_area_divisions_move_to_the_msi_area_and_appear_in_its_recap(): void
    {
        $msi = $this->area('PT MEDIA SELULAR INDONESIA');
        $padang = Division::create(['name' => 'GUDANG PADANG - uji-area', 'area_id' => $this->area('CV MAJU TECNOLOGI')->id]);
        $type = ItemRequestType::create(['name' => 'ATK-uji-area', 'requires_products' => true]);
        $paper = Product::create(['name' => 'Kertas-uji-area', 'price' => 50000, 'product_category_id' => ProductCategory::create(['name' => 'ATK-uji-area'])->id]);
        $request = ItemRequest::create(['user_id' => User::factory()->create(['division_id' => $padang->id])->id, 'item_request_type_id' => $type->id, 'requested_at' => now()]);
        $request->details()->create(['product_id' => $paper->id, 'qty_request' => 47, 'qty_approved' => 43]);
        $viewer = User::factory()->create();
        $viewer->assignRole(Role::findByName('general_affair', 'web'));

        $this->migration()->up();

        $this->assertSame($msi->id, $padang->refresh()->area_id);

        $recap = new ItemRequestRecapExport($viewer, $msi, $type, now()->startOfMonth(), now()->endOfMonth());
        $column = array_search($padang->name, $recap->headings(), true);
        $this->assertIsInt($column, 'Divisi yang dipindah menjadi kolom rekap PT MEDIA SELULAR INDONESIA.');
        $this->assertSame(43, $recap->array()[0][$column]);
    }

    public function test_divisions_of_other_areas_stay_where_they_are(): void
    {
        $this->area('CV MAJU TECNOLOGI');
        $this->area('PT MEDIA SELULAR INDONESIA');
        $retail = Area::create(['name' => 'RETAIL-uji-area']);
        $store = Division::create(['name' => 'TOKO-uji-area', 'area_id' => $retail->id]);

        $this->migration()->up();

        $this->assertSame($retail->id, $store->refresh()->area_id);
        $this->assertNotSoftDeleted($retail);
    }

    public function test_request_scopes_of_the_cv_maju_area_follow_its_divisions_so_the_same_executor_still_sees_them(): void
    {
        $maju = $this->area('CV MAJU TECNOLOGI');
        $msi = $this->area('PT MEDIA SELULAR INDONESIA');
        $top = Area::create(['name' => 'TOP-uji-area']);
        $padang = Division::create(['name' => 'GUDANG PADANG - uji-area', 'area_id' => $maju->id]);
        $store = Division::create(['name' => 'TOKO-uji-area', 'area_id' => Area::create(['name' => 'RETAIL-uji-area'])->id]);
        $warehouseTeam = Division::create(['name' => 'WHM-uji-area']);
        $majuScope = ItemRequestScope::create(['division_id' => $warehouseTeam->id, 'area_id' => $maju->id]);
        $topScope = ItemRequestScope::create(['division_id' => $warehouseTeam->id, 'area_id' => $top->id]);
        $executor = User::factory()->create(['division_id' => $warehouseTeam->id]);
        $executor->givePermissionTo(Permission::findOrCreate('Process:ItemRequest', 'web'));
        $type = ItemRequestType::create(['name' => 'ATK-uji-area', 'requires_products' => true]);
        $padangRequest = ItemRequest::create(['user_id' => User::factory()->create(['division_id' => $padang->id])->id, 'item_request_type_id' => $type->id, 'requested_at' => now()]);
        ItemRequest::create(['user_id' => User::factory()->create(['division_id' => $store->id])->id, 'item_request_type_id' => $type->id, 'requested_at' => now()]);

        $this->migration()->up();

        $this->assertSame($msi->id, $majuScope->refresh()->area_id);
        $this->assertSame($top->id, $topScope->refresh()->area_id);
        $this->assertSame(
            [$padangRequest->id],
            ItemRequest::query()->where('item_request_type_id', $type->id)->visibleTo($executor)->pluck('id')->all(),
        );
    }

    public function test_a_scope_the_division_already_has_for_the_msi_area_is_not_doubled(): void
    {
        $maju = $this->area('CV MAJU TECNOLOGI');
        $msi = $this->area('PT MEDIA SELULAR INDONESIA');
        $type = ItemRequestType::create(['name' => 'ATK-uji-area', 'requires_products' => true]);
        $warehouseTeam = Division::create(['name' => 'WHM-uji-area']);
        $generalAffair = Division::create(['name' => 'GA-uji-area']);
        ItemRequestScope::create(['division_id' => $warehouseTeam->id, 'item_request_type_id' => $type->id, 'area_id' => $maju->id]);
        $msiTypeScope = ItemRequestScope::create(['division_id' => $warehouseTeam->id, 'item_request_type_id' => $type->id, 'area_id' => $msi->id]);
        // Tanpa tipe: index unik database tidak menjaga baris ber-NULL, jadi migrasi yang harus mengenalinya.
        ItemRequestScope::create(['division_id' => $generalAffair->id, 'area_id' => $maju->id]);
        $msiAnyTypeScope = ItemRequestScope::create(['division_id' => $generalAffair->id, 'area_id' => $msi->id]);

        $this->migration()->up();

        $this->assertSame([$msiTypeScope->id], ItemRequestScope::query()->where('division_id', $warehouseTeam->id)->pluck('id')->all());
        $this->assertSame([$msiAnyTypeScope->id], ItemRequestScope::query()->where('division_id', $generalAffair->id)->pluck('id')->all());
    }

    public function test_the_emptied_cv_maju_area_is_deleted_and_the_msi_area_is_kept(): void
    {
        $maju = $this->area('CV MAJU TECNOLOGI');
        $msi = $this->area('PT MEDIA SELULAR INDONESIA');
        Division::create(['name' => 'GUDANG PADANG - uji-area', 'area_id' => $maju->id]);

        $this->migration()->up();

        $this->assertSoftDeleted($maju);
        $this->assertNotSoftDeleted($msi);
        $this->assertSame(0, Division::withTrashed()->where('area_id', $maju->id)->count());
    }

    public function test_divisions_still_move_when_the_cv_maju_area_was_already_deleted(): void
    {
        $maju = $this->area('CV MAJU TECNOLOGI');
        $msi = $this->area('PT MEDIA SELULAR INDONESIA');
        $padang = Division::create(['name' => 'GUDANG PADANG - uji-area', 'area_id' => $maju->id]);
        $maju->delete();

        $this->migration()->up();

        $this->assertSame($msi->id, $padang->refresh()->area_id);
        $this->assertSoftDeleted($maju);
    }

    public function test_nothing_changes_while_the_msi_area_is_deleted(): void
    {
        $maju = $this->area('CV MAJU TECNOLOGI');
        $msi = $this->area('PT MEDIA SELULAR INDONESIA');
        $padang = Division::create(['name' => 'GUDANG PADANG - uji-area', 'area_id' => $maju->id]);
        $scope = ItemRequestScope::create(['division_id' => Division::create(['name' => 'WHM-uji-area'])->id, 'area_id' => $maju->id]);
        $msi->delete();

        $this->migration()->up();

        $this->assertSame($maju->id, $padang->refresh()->area_id);
        $this->assertSame($maju->id, $scope->refresh()->area_id);
        $this->assertNotSoftDeleted($maju);
    }

    /**
     * Area yang dipakai migrasi, dalam keadaan aktif; dibuat bila belum ada.
     */
    private function area(string $name): Area
    {
        $area = Area::withTrashed()->firstOrCreate(['name' => $name]);

        if ($area->trashed()) {
            $area->restore();
        }

        return $area;
    }

    private function migration(): object
    {
        return require database_path(self::MIGRATION);
    }
}
