<?php

namespace Tests\Feature;

use App\Enums\ItemRequestApprovalType;
use App\Enums\ItemRequestExecutorDecision;
use App\Exceptions\ItemRequestException;
use App\Models\Area;
use App\Models\BusinessEntity;
use App\Models\Division;
use App\Models\ItemRequest;
use App\Models\ItemRequestScope;
use App\Models\ItemRequestType;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\ItemRequestWorkflow;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class WarehouseBackupApproverTest extends TestCase
{
    use DatabaseTransactions;

    private const MIGRATION = 'migrations/2026_11_30_100001_make_ari_saputra_a_backup_warehouse_request_approver.php';

    public function test_ari_saputra_approves_warehouse_atk_like_bu_dian(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Data master yang dipakai migrasi; di database dev sudah ada, selain itu dibuat.
        $ho = Area::query()->firstOrCreate(['name' => 'HO']);
        $top = Area::query()->firstOrCreate(['name' => 'TOP']);
        $whm = Division::query()->firstOrCreate(['name' => 'WHM'], ['area_id' => $ho->id]);
        $depo = Division::query()->firstOrCreate(['name' => 'DEPO-CRB-HO'], ['area_id' => $top->id]);
        $atk = ItemRequestType::query()->firstOrCreate(['name' => 'ATK'], ['requires_products' => true]);
        $asset = ItemRequestType::query()->firstOrCreate(['name' => 'ASSET/NONASSET'], ['requires_attachment' => true, 'requires_accounting_approval' => true]);
        ItemRequestScope::query()->updateOrCreate(
            ['division_id' => $whm->id, 'item_request_type_id' => $atk->id, 'area_id' => $top->id],
            ['approves_quantity' => true],
        );

        $executor = Role::findByName('executor', 'web');
        $dian = User::factory()->create(['division_id' => $whm->id]);
        $dian->assignRole($executor);

        // Seperti di production setelah pemetaan user gudang: pemohon di DEPO-CRB-HO.
        $ari = User::query()->where('employee_id', '2018.10.06.02')->first()
            ?? User::factory()->create(['employee_id' => '2018.10.06.02']);
        $ari->forceFill(['division_id' => $depo->id])->save();
        $ari->syncRoles([Role::findOrCreate('requester', 'web')]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        (require database_path(self::MIGRATION))->up();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $ari->refresh();
        $this->assertSame($whm->id, $ari->division_id, 'Sedivisi dengan Bu Dian.');
        $this->assertTrue($ari->hasRole('executor'), 'Role yang sama dengan Bu Dian.');
        $this->assertTrue($ari->can('ApproveManager:ItemRequest'));
        $this->assertSame([], $ari->getDirectPermissions()->pluck('name')->all(), 'Akses hanya lewat role.');

        $store = Division::create(['name' => 'TOKO-top-uji', 'area_id' => $top->id]);
        $requester = User::factory()->create(['division_id' => $store->id]);
        $staff = User::factory()->create();
        $staff->assignRole(Role::findByName('general_affair', 'web'));

        $atkCategory = ProductCategory::query()->firstOrCreate(['name' => 'ATK']);
        $workflow = app(ItemRequestWorkflow::class);
        $request = $workflow->create($requester, [
            'item_request_type_id' => $atk->id,
            'items' => [['product_id' => Product::create(['name' => 'Kertas-gudang-uji', 'price' => 1000, 'product_category_id' => $atkCategory->id])->id, 'qty_request' => 1]],
        ]);

        $this->assertTrue($workflow->requiresManagerApproval($request));
        $this->assertTrue($workflow->canApproveQuantity($ari, $request), 'Ari bisa menyetujui.');
        $this->assertTrue($workflow->canApproveQuantity($dian, $request), 'Bu Dian tetap bisa menyetujui.');
        $this->assertTrue($ari->can('view', $request->refresh()), 'Ari melihat ATK toko TOP.');

        // Di luar cakupan WHM (aset toko lain) tidak terlihat.
        $otherStore = Division::create(['name' => 'TOKO-lain-uji', 'area_id' => Area::create(['name' => 'AREA-lain-uji'])->id]);
        $otherRequest = $workflow->create(User::factory()->create(['division_id' => $otherStore->id]), ['item_request_type_id' => $asset->id, 'request_file' => 'item-requests/form.pdf']);
        $this->assertFalse($ari->can('view', $otherRequest->refresh()));

        try {
            $workflow->process($request, $staff, ItemRequestExecutorDecision::Closed, 'belum disetujui');
            $this->fail('GA seharusnya menunggu persetujuan gudang.');
        } catch (ItemRequestException $exception) {
            $this->assertStringContainsString('Manager', $exception->getMessage());
        }

        $workflow->approveManager($request, $ari);
        $workflow->process($request->refresh(), $staff, ItemRequestExecutorDecision::Closed, 'beres');

        $this->assertTrue($request->refresh()->load('approvals')->isApproved(ItemRequestApprovalType::Manager));

        (require database_path(self::MIGRATION))->down();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $ari->refresh();
        $this->assertSame($depo->id, $ari->division_id, 'Kembali ke divisi gudang semula.');
        $this->assertFalse($ari->hasRole('executor'));
        $this->assertTrue($ari->hasRole('requester'));
    }

    public function test_ari_sees_warehouse_requests_of_every_business_entity_like_bu_dian(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $ho = Area::query()->firstOrCreate(['name' => 'HO']);
        $top = Area::query()->firstOrCreate(['name' => 'TOP']);
        $whm = Division::query()->firstOrCreate(['name' => 'WHM'], ['area_id' => $ho->id]);
        $atk = ItemRequestType::query()->firstOrCreate(['name' => 'ATK'], ['requires_products' => true]);
        ItemRequestScope::query()->updateOrCreate(
            ['division_id' => $whm->id, 'item_request_type_id' => $atk->id, 'area_id' => $top->id],
            ['approves_quantity' => true],
        );

        $executor = Role::findByName('executor', 'web');
        $ownEntity = BusinessEntity::create(['name' => 'BU-ari-uji']);
        $otherEntity = BusinessEntity::create(['name' => 'BU-lain-uji']);

        $dian = User::factory()->create(['division_id' => $whm->id, 'access_all_business_entities' => true]);
        $dian->assignRole($executor);

        // Seperti setelah migrasi pertama: sedivisi dan serole dengan Bu Dian, tapi
        // baru melihat badan usahanya sendiri.
        $ari = User::query()->where('employee_id', '2018.10.06.02')->first()
            ?? User::factory()->create(['employee_id' => '2018.10.06.02']);
        $ari->forceFill(['division_id' => $whm->id, 'business_entity_id' => $ownEntity->id, 'access_all_business_entities' => false])->save();
        $ari->syncRoles([$executor]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // ATK dari gudang TOP milik badan usaha lain.
        $atkCategory = ProductCategory::query()->firstOrCreate(['name' => 'ATK']);
        $store = Division::create(['name' => 'GUDANG-top-uji', 'area_id' => $top->id]);
        $requester = User::factory()->create(['division_id' => $store->id, 'business_entity_id' => $otherEntity->id]);
        $request = app(ItemRequestWorkflow::class)->create($requester, [
            'item_request_type_id' => $atk->id,
            'items' => [['product_id' => Product::create(['name' => 'Map-gudang-uji', 'price' => 1000, 'product_category_id' => $atkCategory->id])->id, 'qty_request' => 1]],
        ]);

        $this->assertTrue($dian->can('view', $request->refresh()));
        $this->assertFalse($ari->can('view', $request->refresh()), 'Sebelum migrasi: badan usaha lain belum terlihat.');

        (require database_path('migrations/2026_11_30_100002_give_ari_saputra_access_to_all_business_entities.php'))->up();

        $ari = $ari->fresh();
        $this->assertTrue($ari->access_all_business_entities);
        $this->assertTrue($ari->can('view', $request->refresh()), 'Sama seperti Bu Dian.');
        $this->assertSame(
            ItemRequest::query()->visibleTo($dian)->whereKey($request->id)->count(),
            ItemRequest::query()->visibleTo($ari)->whereKey($request->id)->count(),
        );

        (require database_path('migrations/2026_11_30_100002_give_ari_saputra_access_to_all_business_entities.php'))->down();
        $this->assertFalse($ari->fresh()->access_all_business_entities);
    }
}
