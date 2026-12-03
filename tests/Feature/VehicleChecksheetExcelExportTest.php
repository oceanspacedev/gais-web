<?php

namespace Tests\Feature;

use App\Filament\Resources\VehicleChecksheetResource\Pages\ListVehicleChecksheets;
use App\Models\Asset;
use App\Models\BusinessEntity;
use App\Models\Category;
use App\Models\User;
use App\Models\VehicleChecksheet;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class VehicleChecksheetExcelExportTest extends TestCase
{
    use DatabaseTransactions;

    public function test_list_and_bulk_export_work_when_filter_values_are_blank(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $user = User::factory()->create(['access_all_business_entities' => true]);
        foreach (['ViewAny:VehicleChecksheet', 'View:VehicleChecksheet', 'Export:VehicleChecksheet'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user->fresh());

        $entity = BusinessEntity::create(['name' => '__vc_export_pt__']);
        $category = Category::create(['name' => '__vc_export_cat__']);
        $sheets = collect(range(1, 3))->map(function (int $i) use ($entity, $category) {
            $asset = Asset::create([
                'name' => "Kendaraan {$i}",
                'business_entity_id' => $entity->id,
                'category_id' => $category->id,
                'serial_number' => "VC-EXPORT-{$i}",
            ]);

            return VehicleChecksheet::create([
                'asset_id' => $asset->id,
                'reference_number' => "VC-EXPORT-{$i}",
                'license_plate' => "B {$i} EXP",
                'departure_time' => Carbon::create(2026, 6, $i, 7, 5),
                'return_time' => Carbon::create(2026, 6, $i, 18, 5),
            ]);
        });

        $component = Livewire::test(ListVehicleChecksheets::class)
            ->callAction('export')
            ->assertHasNoErrors()
            ->callTableBulkAction('export', $sheets)
            ->assertHasNoErrors();

        $content = base64_decode((string) data_get($component->effects, 'download.content'));
        $this->assertNotFalse($content);
        $this->assertStringStartsWith('PK', $content);
        $this->assertStringEndsWith('.xlsx', (string) data_get($component->effects, 'download.name'));
    }
}
