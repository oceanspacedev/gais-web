<?php

namespace Tests\Feature;

use App\Enums\ItemRequestApprovalType;
use App\Enums\ItemRequestExecutorDecision;
use App\Exceptions\ItemRequestException;
use App\Models\Area;
use App\Models\Division;
use App\Models\ItemRequest;
use App\Models\ItemRequestType;
use App\Models\Product;
use App\Models\User;
use App\Services\ItemRequestWorkflow;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class RetailRequestApproverTest extends TestCase
{
    use DatabaseTransactions;

    public function test_retail_requests_of_every_type_wait_for_indah_before_general_affair_processes_them(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Data master yang dipakai migrasi; di database dev sudah ada, selain itu dibuat.
        $ho = Area::query()->firstOrCreate(['name' => 'HO']);
        $retailDivision = Division::query()->firstOrCreate(['name' => 'RETAIL'], ['area_id' => $ho->id]);
        $type = ItemRequestType::query()->firstOrCreate(['name' => 'ASSET/NONASSET'], ['requires_attachment' => true, 'requires_accounting_approval' => true]);
        $retailArea = Area::query()->firstOrCreate(['name' => 'RETAIL (2)']);
        Area::query()->firstOrCreate(['name' => 'RETAIL']);

        $indah = User::query()->where('employee_id', '2015.11.23.02')->first()
            ?? User::factory()->create(['employee_id' => '2015.11.23.02']);
        $indah->forceFill(['division_id' => null])->save();
        $sharedAccount = User::factory()->create(['division_id' => $retailDivision->id]);

        (require database_path('migrations/2026_11_28_100002_make_indah_the_retail_request_approver.php'))->up();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $indah->refresh();
        $this->assertSame($retailDivision->id, $indah->division_id);
        $this->assertTrue($indah->hasRole('executor'), 'Sama seperti Bu Dian di WHM.');
        $this->assertTrue($indah->can('ApproveManager:ItemRequest'));
        $this->assertSame([], $indah->getDirectPermissions()->pluck('name')->all(), 'Akses hanya lewat role.');
        $this->assertFalse($indah->can('ApproveAccounting:ItemRequest'), 'Izin PO milik role general_affair, bukan executor.');
        $this->assertFalse(Role::query()->where('name', 'approver')->exists(), 'Tidak ada role baru.');

        $store = Division::create(['name' => 'TOKO-retail-uji', 'area_id' => $retailArea->id]);
        $requester = User::factory()->create(['division_id' => $store->id]);
        $staff = User::factory()->create();
        $staff->assignRole(Role::findByName('general_affair', 'web'));

        $workflow = app(ItemRequestWorkflow::class);
        $request = $workflow->create($requester, ['item_request_type_id' => $type->id, 'request_file' => 'item-requests/form.pdf']);

        $this->assertTrue($workflow->requiresManagerApproval($request));

        // Semua tipe dari toko Retail, bukan hanya ASSET/NONASSET.
        $atk = ItemRequestType::create(['name' => 'ATK-retail-uji', 'requires_products' => true]);
        $atkRequest = $workflow->create($requester, [
            'item_request_type_id' => $atk->id,
            'items' => [['product_id' => Product::create(['name' => 'Kertas-retail-uji', 'price' => 1000])->id, 'qty_request' => 1]],
        ]);
        $this->assertTrue($workflow->requiresManagerApproval($atkRequest));
        $this->assertTrue($workflow->canApproveQuantity($indah, $atkRequest));

        // Toko di luar Retail tidak ikut.
        $otherStore = Division::create(['name' => 'TOKO-non-retail-uji', 'area_id' => Area::create(['name' => 'AREA-lain-uji'])->id]);
        $otherRequest = $workflow->create(User::factory()->create(['division_id' => $otherStore->id]), ['item_request_type_id' => $type->id, 'request_file' => 'item-requests/form.pdf']);
        $this->assertFalse($workflow->requiresManagerApproval($otherRequest));
        $this->assertTrue($workflow->canApproveQuantity($indah, $request));
        // Divisinya sama, tapi akun bersama RETAIL tidak memegang izin menyetujui (dicek policy).
        $this->assertFalse($sharedAccount->can('approveManager', ItemRequest::class));

        try {
            $workflow->process($request, $staff, ItemRequestExecutorDecision::Closed, 'belum disetujui', true, 'PO-R1');
            $this->fail('GA seharusnya menunggu persetujuan Indah.');
        } catch (ItemRequestException $exception) {
            $this->assertStringContainsString('Manager', $exception->getMessage());
        }

        $this->assertTrue($indah->can('view', $request->refresh()), 'Indah melihat pengajuan toko Retail.');
        $this->assertFalse($indah->can('view', $otherRequest->refresh()), 'Pengajuan aset toko lain tidak terlihat oleh Indah.');

        $workflow->approveManager($request, $indah);
        $workflow->process($request->refresh(), $staff, ItemRequestExecutorDecision::Closed, 'beres', true, 'PO-R1');

        $request->refresh()->load('approvals');
        $this->assertTrue($request->isApproved(ItemRequestApprovalType::Manager));
        $this->assertTrue($request->isApproved(ItemRequestApprovalType::Accounting));
        $this->assertSame('PO-R1', $request->po_number);
    }
}
