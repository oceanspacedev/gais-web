<?php

namespace Tests\Feature;

use App\Filament\Resources\AssetResource\Pages\EditAsset;
use App\Models\Asset;
use App\Models\AssetAttribute;
use App\Models\AssetLocation;
use App\Models\Brand;
use App\Models\BusinessEntity;
use App\Models\Category;
use App\Models\CustomAssetAttribute;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Edit aset kendaraan (mis. ganti Lokasi) dulu gagal: lampiran atribut dokumen
 * jadi string → error 500, lampiran wajib untuk data lama tanpa berkas, atribut
 * nonaktif ditolak, dan semua atribut dihapus-buat ulang tiap simpan.
 */
class AssetEditDocumentAttributesTest extends TestCase
{
    use DatabaseTransactions;

    private Asset $asset;

    private CustomAssetAttribute $kir;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::disk('public')->put('asset-documents/stnk.pdf', 'pdf');

        $admin = User::factory()->create(['access_all_business_entities' => true]);
        $admin->assignRole('super_admin');
        $this->actingAs($admin);

        $entity = BusinessEntity::firstOrCreate(['name' => 'PT Armada Maju']);
        // Form hanya menawarkan sub-kategori.
        $parent = Category::create(['name' => 'Kendaraan Uji Edit']);
        $category = Category::create(['name' => 'Mobil Uji Edit', 'parent_id' => $parent->id]);
        $brand = Brand::create(['name' => 'Merek Uji Edit']);
        $location = AssetLocation::create(['name' => 'Lokasi Lama Uji']);

        $this->asset = Asset::create([
            'name' => 'Mobil Uji Edit',
            'business_entity_id' => $entity->id,
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'asset_location_id' => $location->id,
            'purchase_date' => '2024-01-01',
            'qty' => 1,
        ]);

        $document = fn (string $name, bool $active = true): CustomAssetAttribute => CustomAssetAttribute::create([
            'name' => $name,
            'type' => CustomAssetAttribute::TYPE_DOCUMENT_EXPIRY,
            'is_active' => $active,
            'category_id' => [$category->id],
        ]);

        $stnk = $document('STNK Uji');
        $this->kir = $document('KIR Uji');
        $pajak = $document('Pajak Uji');
        $asuransi = $document('Asuransi Uji', active: false);

        $value = fn (?string $path): string => AssetAttribute::documentValue([
            'expires_at' => '2027-01-01',
            'document_number' => 'E 1234 XY',
            'document_path' => $path,
            'notes' => null,
            'renewed_at' => '2026-08-05',
        ]);

        foreach ([
            [$stnk, 'asset-documents/stnk.pdf'],
            [$this->kir, null],
            [$pajak, 'asset-documents/berkas-tidak-ada.pdf'],
            [$asuransi, null],
        ] as [$attribute, $path]) {
            AssetAttribute::create([
                'asset_id' => $this->asset->id,
                'custom_attribute_id' => $attribute->id,
                'attribute_value' => $value($path),
            ]);
        }
    }

    public function test_changing_location_keeps_document_attributes_intact(): void
    {
        $before = $this->attributeRows();
        $newLocation = AssetLocation::create(['name' => 'Lokasi Baru Uji']);

        Livewire::test(EditAsset::class, ['record' => $this->asset->getKey()])
            ->set('data.asset_location_id', $newLocation->id)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($newLocation->id, $this->asset->fresh()->asset_location_id);
        $this->assertSame($before, $this->attributeRows());
    }

    public function test_new_document_attribute_still_requires_attachment(): void
    {
        $component = Livewire::test(EditAsset::class, ['record' => $this->asset->getKey()]);

        $attributes = collect($component->get('data.attributes'))
            ->reject(fn (array $row): bool => (int) $row['custom_attribute_id'] === $this->kir->id)
            ->all();
        $attributes['new-1'] = [
            'custom_attribute_id' => $this->kir->id,
            'document_expires_at' => '2027-06-01',
            'document_number' => null,
            'document_file_path' => [],
            'document_notes' => null,
        ];

        $component
            ->set('data.attributes', $attributes)
            ->call('save')
            ->assertHasFormErrors(['attributes.new-1.document_file_path' => 'required']);
    }

    private function attributeRows(): array
    {
        return $this->asset->attributes()
            ->orderBy('id')
            ->get(['id', 'custom_attribute_id', 'attribute_value'])
            ->toArray();
    }
}
