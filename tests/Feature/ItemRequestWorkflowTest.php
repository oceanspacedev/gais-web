<?php

namespace Tests\Feature;

use App\Enums\ItemRequestApprovalType;
use App\Enums\ItemRequestClientStatus;
use App\Enums\ItemRequestExecutorDecision;
use App\Exceptions\ItemRequestException;
use App\Models\Area;
use App\Models\Division;
use App\Models\ItemRequest;
use App\Models\ItemRequestScope;
use App\Models\ItemRequestType;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\ItemRequestWorkflow;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ItemRequestWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private ItemRequestWorkflow $workflow;

    private ItemRequestType $atk;

    private ItemRequestType $asset;

    private Product $product;

    private User $requester;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        config(['item-request.max_open_per_type' => 2]);

        $this->workflow = app(ItemRequestWorkflow::class);
        $this->atk = ItemRequestType::create(['name' => 'ATK-wf', 'requires_products' => true]);
        $this->asset = ItemRequestType::create(['name' => 'ASSET-wf', 'requires_attachment' => true, 'requires_accounting_approval' => true]);
        $this->product = Product::create(['name' => 'Pulpen-wf', 'price' => 2500]);
        $this->requester = User::factory()->create();
        $this->staff = User::factory()->create();
    }

    public function test_type_rules_are_enforced_on_create(): void
    {
        try {
            $this->workflow->create($this->requester, ['item_request_type_id' => $this->atk->id, 'items' => []]);
            $this->fail('ATK tanpa barang seharusnya ditolak.');
        } catch (ItemRequestException $exception) {
            $this->assertStringContainsString('pilih barang', $exception->getMessage());
        }

        try {
            $this->workflow->create($this->requester, ['item_request_type_id' => $this->asset->id]);
            $this->fail('ASSET tanpa lampiran seharusnya ditolak.');
        } catch (ItemRequestException $exception) {
            $this->assertStringContainsString('persetujuan atasan', $exception->getMessage());
        }

        $request = $this->workflow->create($this->requester, [
            'item_request_type_id' => $this->atk->id,
            'items' => [['product_id' => $this->product->id, 'qty_request' => 3, 'description' => 'biru']],
        ]);

        $this->assertSame('REQ'.$request->id, $request->request_code);
        $this->assertSame($this->requester->id, $request->user_id);
        $this->assertCount(1, $request->details);
        $this->assertCount(4, $request->approvals);
        $this->assertSame(ItemRequestClientStatus::Waiting, $request->client_status);
    }

    public function test_nota_type_is_retired_but_old_nota_requests_can_still_finish(): void
    {
        $nota = ItemRequestType::create(['name' => 'NOTA', 'requires_attachment' => true]);
        $old = $this->workflow->create($this->requester, ['item_request_type_id' => $nota->id, 'request_file' => 'item-requests/nota-lama.jpg']);

        (require database_path('migrations/2026_11_16_000002_deactivate_nota_item_request_type.php'))->up();

        $this->assertFalse($nota->fresh()->is_active);
        $this->assertTrue($this->atk->fresh()->is_active);
        $this->assertNotContains($nota->id, $this->workflow->availableTypes($this->requester)->pluck('id')->all());

        try {
            $this->workflow->create($this->requester, ['item_request_type_id' => $nota->id, 'request_file' => 'item-requests/nota-baru.jpg']);
            $this->fail('Pengajuan NOTA baru seharusnya ditolak.');
        } catch (ItemRequestException $exception) {
            $this->assertStringContainsString('tidak aktif', $exception->getMessage());
        }

        $this->workflow->process($old, $this->staff, ItemRequestExecutorDecision::Closed, 'selesai');
        $this->workflow->confirm($old, $this->requester, true, 'terima kasih');

        $this->assertSame(0, $this->workflow->openCountByType($this->requester, $nota->id));
    }

    public function test_at_most_two_open_requests_per_type(): void
    {
        $first = $this->createAtk();
        $this->createAtk();

        $available = $this->workflow->availableTypes($this->requester)->pluck('id')->all();
        $this->assertContains($this->asset->id, $available);
        $this->assertNotContains($this->atk->id, $available);

        try {
            $this->createAtk();
            $this->fail('Pengajuan ketiga seharusnya ditolak.');
        } catch (ItemRequestException $exception) {
            $this->assertStringContainsString('maksimal 2', $exception->getMessage());
        }

        $this->workflow->process($first, $this->staff, ItemRequestExecutorDecision::Closed, 'selesai');
        $this->workflow->confirm($first, $this->requester, true, 'terima kasih');

        $this->assertSame(1, $this->workflow->openCountByType($this->requester, $this->atk->id));
        $this->assertInstanceOf(ItemRequest::class, $this->createAtk());
    }

    public function test_stages_accounting_manager_executor_and_confirmation(): void
    {
        $request = $this->workflow->create($this->requester, [
            'item_request_type_id' => $this->asset->id,
            'request_file' => 'Request_File/x.pdf',
            'items' => [['product_id' => $this->product->id, 'qty_request' => 4]],
        ]);

        $this->assertSame(0, $this->workflow->scopeAwaitingExecutor(ItemRequest::query()->whereKey($request->id))->count(), 'Tipe dengan tahap Accounting belum siap diproses.');

        $this->workflow->approveAccounting($request, $this->staff, true, 'PO-77');
        $request->refresh();
        $this->assertTrue($request->po_status);
        $this->assertSame('PO-77', $request->po_number);
        $this->assertTrue($request->isApproved(ItemRequestApprovalType::Accounting));
        $this->assertSame(1, $this->workflow->scopeAwaitingExecutor(ItemRequest::query()->whereKey($request->id))->count());

        $this->workflow->approveManager($request, $this->staff);
        $this->assertEquals(4, $request->details()->first()->qty_approved);
        $this->assertTrue($request->refresh()->isApproved(ItemRequestApprovalType::Manager));

        $this->workflow->process($request, $this->staff, ItemRequestExecutorDecision::Processed, 'sedang dibeli');
        $this->assertSame(ItemRequestClientStatus::Processed, $request->refresh()->client_status);
        $this->assertNull($request->closed_at);

        $this->workflow->process($request, $this->staff, ItemRequestExecutorDecision::Closed, 'sudah diserahkan');
        $request->refresh();
        $this->assertSame(ItemRequestClientStatus::Closed, $request->client_status);
        $this->assertSame($this->staff->id, $request->closed_by_user_id);
        $this->assertNotNull($request->closed_at);

        $this->workflow->confirm($request, $this->requester, false, 'belum sampai');
        $this->assertSame(ItemRequestClientStatus::Closed, $request->refresh()->client_status);

        $this->workflow->confirm($request, $this->requester, true, 'diterima');
        $request->refresh();
        $this->assertSame(ItemRequestClientStatus::Accepted, $request->client_status);
        $this->assertTrue($request->isApproved(ItemRequestApprovalType::EndUser));
        $this->assertEquals(10000, $request->grandTotal());

        $this->expectException(ItemRequestException::class);
        $this->workflow->process($request, $this->staff, ItemRequestExecutorDecision::Pending);
    }

    public function test_executor_with_accounting_permission_fills_po_while_processing(): void
    {
        $request = $this->workflow->create($this->requester, ['item_request_type_id' => $this->asset->id, 'request_file' => 'item-requests/form.pdf']);

        try {
            $this->workflow->process($request, $this->staff, ItemRequestExecutorDecision::Closed, 'tanpa izin PO');
            $this->fail('Executor tanpa izin Accounting seharusnya menunggu tahap Accounting.');
        } catch (ItemRequestException $exception) {
            $this->assertStringContainsString('Accounting', $exception->getMessage());
        }

        $this->staff->givePermissionTo(Permission::findOrCreate('ApproveAccounting:ItemRequest', 'web'));
        $this->staff->refresh();

        $this->assertTrue($this->workflow->executorMayProcess($request, $this->staff));
        $this->assertFalse($this->workflow->executorMayProcess($request), 'Tanpa pelaku, tahap Accounting tetap ditunggu.');

        $this->workflow->process($request, $this->staff, ItemRequestExecutorDecision::Closed, 'beres', true, 'PO-1');

        $request->refresh()->load('approvals');
        $this->assertTrue($request->po_status);
        $this->assertSame('PO-1', $request->po_number);
        $this->assertTrue($request->isApproved(ItemRequestApprovalType::Accounting));
        $this->assertTrue($request->isApproved(ItemRequestApprovalType::Executor));
        $this->assertSame(ItemRequestClientStatus::Closed, $request->client_status);
    }

    public function test_cancel_and_change_applicant_are_logged(): void
    {
        $request = $this->createAtk();
        $other = User::factory()->create();

        $this->workflow->changeApplicant($request, $this->staff, $other);
        $this->assertSame($other->id, $request->refresh()->user_id);

        $this->workflow->cancel($request, $other, 'salah input');
        $this->assertSame(ItemRequestClientStatus::Cancelled, $request->refresh()->client_status);

        $activities = $request->logs()->pluck('activity')->all();
        $this->assertCount(2, $activities);
        $this->assertStringContainsString('merubah pemohon', implode(' ', $activities));
        $this->assertStringContainsString('membatalkan', implode(' ', $activities));

        $this->expectException(ItemRequestException::class);
        $this->workflow->approveManager($request, $this->staff);
    }

    public function test_executor_waits_for_the_division_that_approves_quantities(): void
    {
        $top = Area::create(['name' => 'TOP-wf']);
        $ho = Area::create(['name' => 'HO-wf']);
        $warehouse = Division::create(['name' => 'WHM-wf', 'area_id' => $ho->id]);
        $store = Division::create(['name' => 'TOKO-wf', 'area_id' => $top->id]);
        ItemRequestScope::create(['division_id' => $warehouse->id, 'item_request_type_id' => $this->atk->id, 'area_id' => $top->id, 'approves_quantity' => true]);

        $manager = User::factory()->create(['division_id' => $warehouse->id]);
        $storeRequester = User::factory()->create(['division_id' => $store->id]);

        $gated = $this->workflow->create($storeRequester, [
            'item_request_type_id' => $this->atk->id,
            'items' => [['product_id' => $this->product->id, 'qty_request' => 5]],
        ]);
        $free = $this->createAtk();

        $this->assertTrue($this->workflow->requiresManagerApproval($gated));
        $this->assertFalse($this->workflow->requiresManagerApproval($free));
        $this->assertSame(ItemRequestApprovalType::Manager, $this->workflow->pendingStageBeforeExecutor($gated));
        $this->assertNull($this->workflow->pendingStageBeforeExecutor($free));
        $this->assertFalse($this->workflow->executorMayProcess($gated));
        $this->assertTrue($this->workflow->executorMayProcess($free));
        $awaiting = fn (): array => $this->workflow->scopeAwaitingExecutor(ItemRequest::query()->whereKey([$gated->id, $free->id]))->orderBy('id')->pluck('id')->all();
        $this->assertSame([$free->id], $awaiting());

        try {
            $this->workflow->process($gated, $this->staff, ItemRequestExecutorDecision::Processed);
            $this->fail('Executor seharusnya menunggu tahap Manager.');
        } catch (ItemRequestException $exception) {
            $this->assertStringContainsString('Manager', $exception->getMessage());
        }

        // Jumlah pengajuan di cakupan itu hanya disetujui divisi WHM; pengajuan lain bebas.
        $this->assertFalse($this->workflow->canApproveQuantity($this->staff, $gated));
        $this->assertTrue($this->workflow->canApproveQuantity($manager, $gated));
        $this->assertTrue($this->workflow->canApproveQuantity($this->staff, $free));

        try {
            $this->workflow->approveManager($gated, $this->staff);
            $this->fail('Staf di luar divisi WHM tidak boleh menyetujui jumlah.');
        } catch (ItemRequestException $exception) {
            $this->assertStringContainsString('divisi', $exception->getMessage());
        }

        $this->workflow->approveManager($gated, $manager);
        $gated->refresh();
        $this->assertTrue($gated->isApproved(ItemRequestApprovalType::Manager));
        $this->assertTrue($this->workflow->executorMayProcess($gated));
        $this->assertSame([$gated->id, $free->id], $awaiting());

        $this->workflow->process($gated, $this->staff, ItemRequestExecutorDecision::Processed, 'dibeli');
        $this->assertSame(ItemRequestClientStatus::Processed, $gated->refresh()->client_status);
        $this->assertSame([$free->id], $awaiting());
    }

    public function test_rejects_mismatched_product_category_for_request_type(): void
    {
        $atkCategory = ProductCategory::create(['name' => 'ATK-wf']);
        $assetCategory = ProductCategory::create(['name' => 'Kategori-Aset-wf']);

        $assetWithProducts = ItemRequestType::create([
            'name' => 'ASSET/NONASSET-wf',
            'product_category_id' => $assetCategory->id,
            'requires_products' => true,
        ]);

        $atkPaper = Product::create(['name' => 'Kertas-A4-wf', 'price' => 45000, 'product_category_id' => $atkCategory->id]);
        $atkPen = Product::create(['name' => 'Spidol-wf', 'price' => 5000, 'product_category_id' => $atkCategory->id]);
        $assetLaptop = Product::create(['name' => 'Laptop-wf', 'price' => 12000000, 'product_category_id' => $assetCategory->id]);
        $uncategorized = Product::create(['name' => 'Tanpa-Kategori-wf', 'price' => 1000]);

        // Tipe ATK-wf cocok otomatis dengan kategori ATK-wf (by name): tolak ASSET dan barang tanpa kategori.
        foreach ([$assetLaptop, $uncategorized] as $wrongProduct) {
            try {
                $this->workflow->create($this->requester, [
                    'item_request_type_id' => $this->atk->id,
                    'items' => [['product_id' => $wrongProduct->id, 'qty_request' => 1]],
                ]);
                $this->fail('Barang di luar kategori ATK-wf seharusnya ditolak.');
            } catch (ItemRequestException $exception) {
                $this->assertStringContainsString('tidak termasuk kategori ATK-wf', $exception->getMessage());
            }
        }

        // Tipe ASSET/NONASSET-wf terikat lewat product_category_id: tolak barang ATK.
        try {
            $this->workflow->create($this->requester, [
                'item_request_type_id' => $assetWithProducts->id,
                'items' => [['product_id' => $atkPaper->id, 'qty_request' => 1]],
            ]);
            $this->fail('Barang ATK di pengajuan ASSET/NONASSET seharusnya ditolak.');
        } catch (ItemRequestException $exception) {
            $this->assertStringContainsString('tidak termasuk kategori Kategori-Aset-wf', $exception->getMessage());
        }

        // Banyak barang dari kategori yang sama tetap diterima.
        $created = $this->workflow->create($this->requester, [
            'item_request_type_id' => $this->atk->id,
            'items' => [
                ['product_id' => $atkPaper->id, 'qty_request' => 2],
                ['product_id' => $atkPen->id, 'qty_request' => 3],
            ],
        ]);
        $this->assertCount(2, $created->details);
    }

    public function test_rejects_mixing_product_categories_in_one_request(): void
    {
        $atkCategory = ProductCategory::create(['name' => 'ATK-mix-wf']);
        $assetCategory = ProductCategory::create(['name' => 'ASSET-mix-wf']);
        $atkProduct = Product::create(['name' => 'Binder-mix-wf', 'price' => 3000, 'product_category_id' => $atkCategory->id]);
        $assetProduct = Product::create(['name' => 'Printer-mix-wf', 'price' => 2500000, 'product_category_id' => $assetCategory->id]);

        // Tipe terkait kategori: campuran ATK + ASSET dalam satu pengajuan ditolak.
        try {
            $this->workflow->create($this->requester, [
                'item_request_type_id' => $this->atk->id,
                'items' => [
                    ['product_id' => $atkProduct->id, 'qty_request' => 1],
                    ['product_id' => $assetProduct->id, 'qty_request' => 1],
                ],
            ]);
            $this->fail('Pengajuan campuran kategori berbeda seharusnya ditolak.');
        } catch (ItemRequestException $exception) {
            $this->assertStringContainsString('kategori berbeda tidak boleh dicampur', $exception->getMessage());
        }

        // Tipe kustom tanpa ikatan kategori juga menolak campuran ATK dan ASSET dalam satu pengajuan.
        $customType = ItemRequestType::create(['name' => 'KUSTOM-mix-wf', 'requires_products' => true]);

        try {
            $this->workflow->create($this->requester, [
                'item_request_type_id' => $customType->id,
                'items' => [
                    ['product_id' => $atkProduct->id, 'qty_request' => 1],
                    ['product_id' => $assetProduct->id, 'qty_request' => 1],
                ],
            ]);
            $this->fail('Tipe kustom tidak boleh mencampur kategori berbeda.');
        } catch (ItemRequestException $exception) {
            $this->assertStringContainsString('kategori berbeda tidak boleh dicampur', $exception->getMessage());
        }

        $existing = $this->workflow->create($this->requester, [
            'item_request_type_id' => $customType->id,
            'items' => [['product_id' => $atkProduct->id, 'qty_request' => 1]],
        ]);

        try {
            $this->workflow->assertProductsAllowedForType($customType, [$assetProduct->id], existingRequest: $existing);
            $this->fail('Penambahan barang kategori lain ke pengajuan yang sudah ada seharusnya ditolak.');
        } catch (ItemRequestException $exception) {
            $this->assertStringContainsString('kategori berbeda tidak boleh dicampur', $exception->getMessage());
        }
    }

    private function createAtk(): ItemRequest
    {
        return $this->workflow->create($this->requester, [
            'item_request_type_id' => $this->atk->id,
            'items' => [['product_id' => $this->product->id, 'qty_request' => 1]],
        ]);
    }
}
