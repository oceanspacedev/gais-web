<?php

namespace Tests\Feature;

use App\Enums\ItemRequestApprovalType as ApprovalType;
use App\Enums\ItemRequestExecutorDecision;
use App\Filament\Resources\ItemRequestResource;
use App\Filament\Resources\ItemRequestResource\Pages\CreateItemRequest;
use App\Filament\Resources\ItemRequestResource\Pages\ListItemRequests;
use App\Filament\Resources\ItemRequestResource\Pages\ViewItemRequest;
use App\Models\Area;
use App\Models\Division;
use App\Models\ItemRequest;
use App\Models\ItemRequestScope;
use App\Models\ItemRequestType;
use App\Models\Product;
use App\Models\User;
use App\Services\ItemRequestWorkflow;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ItemRequestResourceTest extends TestCase
{
    use DatabaseTransactions;

    private ItemRequestType $atk;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->atk = ItemRequestType::create(['name' => 'ATK-ui', 'requires_products' => true]);
        $this->product = Product::create(['name' => 'Kertas-ui', 'price' => 50000]);
    }

    public function test_requester_creates_a_request_from_the_panel_and_sees_only_their_own(): void
    {
        // Pemohon tanpa divisi diminta memilih divisi dulu; beri divisi berbeda.
        $requester = $this->userWithRole('requester', ['division_id' => Division::create(['name' => 'TOKO-ui-a'])->id]);
        $stranger = $this->userWithRole('requester', ['division_id' => Division::create(['name' => 'TOKO-ui-b'])->id]);
        $foreign = $this->request($stranger);

        $this->actingAs($requester);

        Livewire::test(CreateItemRequest::class)
            ->fillForm([
                'item_request_type_id' => $this->atk->id,
                'items' => [
                    ['product_id' => $this->product->id, 'qty_request' => 2, 'description' => 'A4'],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $created = ItemRequest::query()->where('user_id', $requester->id)->firstOrFail();
        $this->assertSame(2.0, (float) $created->details()->first()->qty_request);
        $this->assertSame($this->atk->id, $created->item_request_type_id);

        Livewire::test(ListItemRequests::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$created])
            ->assertCanNotSeeTableRecords([$foreign]);

        $this->assertSame([$created->id], ItemRequestResource::getEloquentQuery()->pluck('id')->all());
    }

    public function test_approval_file_offers_the_docx_template_and_accepts_only_signed_pdf(): void
    {
        $withAttachment = ItemRequestType::create(['name' => 'Infra-ui', 'requires_attachment' => true]);
        $this->actingAs($this->userWithRole('requester', ['division_id' => Division::create(['name' => 'TOKO-ui-lampiran'])->id]));

        Livewire::test(CreateItemRequest::class)
            ->fillForm(['item_request_type_id' => $withAttachment->id])
            ->assertSee('Unduh Template (DOCX)')
            ->assertSee(asset('templates/form-persetujuan-atasan.docx'), false)
            ->assertFormFieldExists('request_file', fn ($field): bool => $field->getAcceptedFileTypes() === ['application/pdf']);

        $this->assertFileExists(public_path('templates/form-persetujuan-atasan.docx'));
    }

    public function test_executor_in_scope_can_process_and_requester_can_then_confirm(): void
    {
        $division = Division::create(['name' => 'HCM-ui']);
        ItemRequestScope::create(['division_id' => $division->id]);
        $executor = $this->userWithRole('executor', ['division_id' => $division->id]);
        $requester = $this->userWithRole('requester');
        $request = $this->request($requester);

        $this->actingAs($executor);
        Livewire::test(ListItemRequests::class)->assertCanSeeTableRecords([$request]);
        Livewire::test(ViewItemRequest::class, ['record' => $request->getRouteKey()])
            ->assertOk()
            ->assertActionVisible('process')
            ->assertActionHidden('confirm')
            ->callAction('process', ['decision' => ItemRequestExecutorDecision::Closed->value, 'notes' => 'beres'])
            ->assertNotified();

        $this->assertSame(4, $request->refresh()->client_status->value);

        $this->actingAs($requester);
        Livewire::test(ViewItemRequest::class, ['record' => $request->getRouteKey()])
            ->assertOk()
            ->assertActionHidden('process')
            ->assertActionVisible('confirm')
            ->callAction('confirm', ['accepted' => '1', 'user_notes' => 'ok'])
            ->assertNotified();

        $this->assertSame(1, $request->refresh()->client_status->value);
    }

    public function test_division_member_can_confirm_a_finished_request_of_a_retired_division_account(): void
    {
        $division = Division::create(['name' => 'FINANCE-ui']);
        $other = Division::create(['name' => 'TOKO-ui-lain']);
        ItemRequestScope::create(['division_id' => Division::create(['name' => 'HCM-ui'])->id]);
        $oldAccount = $this->userWithRole('requester', ['division_id' => $division->id]);
        $member = $this->userWithRole('requester', ['division_id' => $division->id]);
        $outsider = $this->userWithRole('requester', ['division_id' => $other->id]);
        $request = $this->request($oldAccount);
        $request->forceFill(['client_status' => 4])->save();
        $request->approvals()->where('approval_type', 'EXECUTOR')->firstOrFail()->markApproved($oldAccount);

        $this->actingAs($outsider);
        $this->assertFalse($request->refresh()->canBeConfirmedBy($outsider));

        $this->actingAs($member);
        Livewire::test(ViewItemRequest::class, ['record' => $request->getRouteKey()])
            ->assertOk()
            ->assertActionVisible('confirm')
            ->callAction('confirm', ['accepted' => '1', 'user_notes' => 'diterima divisi'])
            ->assertNotified();

        $this->assertSame(1, $request->refresh()->client_status->value);
        $this->assertSame(0, app(ItemRequestWorkflow::class)->openCountByType($member, $request->item_request_type_id));
    }

    public function test_process_action_waits_for_the_division_that_approves_quantities(): void
    {
        $top = Area::create(['name' => 'TOP-ui']);
        $hcm = Division::create(['name' => 'HCM-ui']);
        $warehouse = Division::create(['name' => 'WHM-ui']);
        $store = Division::create(['name' => 'TOKO-ui', 'area_id' => $top->id]);
        ItemRequestScope::create(['division_id' => $hcm->id]);
        ItemRequestScope::create(['division_id' => $warehouse->id, 'item_request_type_id' => $this->atk->id, 'area_id' => $top->id, 'approves_quantity' => true]);

        $executor = $this->userWithRole('executor', ['division_id' => $hcm->id]);
        $warehouseStaff = $this->userWithRole('executor', ['division_id' => $warehouse->id]);
        $request = $this->request($this->userWithRole('requester', ['division_id' => $store->id]));

        $this->actingAs($executor);
        Livewire::test(ViewItemRequest::class, ['record' => $request->getRouteKey()])
            ->assertOk()
            ->assertActionHidden('process')
            ->assertActionHidden('approveManager');

        $this->actingAs($warehouseStaff);
        Livewire::test(ViewItemRequest::class, ['record' => $request->getRouteKey()])
            ->assertOk()
            ->assertActionVisible('approveManager')
            ->callAction('approveManager')
            ->assertNotified();

        $this->actingAs($executor);
        Livewire::test(ViewItemRequest::class, ['record' => $request->getRouteKey()])
            ->assertOk()
            ->assertActionVisible('process');
    }

    public function test_general_affair_fills_po_while_processing_instead_of_waiting_for_accounting(): void
    {
        $asset = ItemRequestType::create(['name' => 'ASSET-ui', 'requires_attachment' => true, 'requires_accounting_approval' => true]);
        $requester = $this->userWithRole('requester', ['division_id' => Division::create(['name' => 'TOKO-ui-aset'])->id]);
        $request = app(ItemRequestWorkflow::class)->create($requester, ['item_request_type_id' => $asset->id, 'request_file' => 'item-requests/form.pdf']);
        $staff = $this->userWithRole('general_affair', ['business_entity_id' => $requester->business_entity_id]);
        $accounting = $this->userWithRole('accounting', ['business_entity_id' => $requester->business_entity_id]);

        // Accounting murni tetap memakai tombol Status PO sendiri.
        $this->actingAs($accounting);
        Livewire::test(ViewItemRequest::class, ['record' => $request->getRouteKey()])
            ->assertOk()
            ->assertActionVisible('statusPo')
            ->assertActionHidden('process');

        // Staf GA: pengajuan belum ber-PO sudah masuk antreannya dan PO diisi di form Proses.
        $this->actingAs($staff);
        $this->assertSame(1, app(ItemRequestWorkflow::class)->scopeAwaitingExecutor(ItemRequest::query()->whereKey($request->id), $staff)->count());
        $this->assertSame(0, app(ItemRequestWorkflow::class)->scopeAwaitingExecutor(ItemRequest::query()->whereKey($request->id))->count());

        Livewire::test(ViewItemRequest::class, ['record' => $request->getRouteKey()])
            ->assertOk()
            ->assertActionHidden('statusPo')
            ->assertActionVisible('process')
            ->callAction('process', [
                'decision' => ItemRequestExecutorDecision::Processed->value,
                'po_status' => true,
                'po_number' => 'PO-GA-1',
                'notes' => 'dipesan',
            ])
            ->assertNotified();

        $request->refresh()->load('approvals');
        $this->assertTrue($request->po_status);
        $this->assertSame('PO-GA-1', $request->po_number);
        $this->assertTrue($request->isApproved(ApprovalType::Accounting));
        $this->assertSame($staff->id, $request->approvals->firstWhere('approval_type', ApprovalType::Accounting)->approved_by_user_id);
        $this->assertTrue($request->isApproved(ApprovalType::Executor));
    }

    private function userWithRole(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole(Role::findByName($role, 'web'));

        return $user;
    }

    private function request(User $requester): ItemRequest
    {
        return app(ItemRequestWorkflow::class)->create($requester, [
            'item_request_type_id' => $this->atk->id,
            'items' => [['product_id' => $this->product->id, 'qty_request' => 1]],
        ]);
    }
}
