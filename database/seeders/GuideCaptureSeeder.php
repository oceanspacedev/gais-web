<?php

namespace Database\Seeders;

use App\Enums\AssetCondition;
use App\Enums\SecurityAnswerType;
use App\Models\Area;
use App\Models\Asset;
use App\Models\AssetAttribute;
use App\Models\AssetCatalogItem;
use App\Models\AssetLocation;
use App\Models\Brand;
use App\Models\BusinessEntity;
use App\Models\Category;
use App\Models\CustomAssetAttribute;
use App\Models\Division;
use App\Models\InsuranceCategory;
use App\Models\InsuranceProvider;
use App\Models\InsuranceScope;
use App\Models\ItemRequestScope;
use App\Models\ItemRequestType;
use App\Models\JobTitle;
use App\Models\ObRoom;
use App\Models\ObShift;
use App\Models\ProblemReportCategory;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\SecurityChecklistItem;
use App\Models\UnitType;
use App\Models\User;
use App\Models\Vendor;
use App\Support\AssetReconciliationNormalizer as Normalizer;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Data minimal untuk tools/guide-capture (screenshot panduan otomatis).
 * Jangan dijalankan di database asli.
 */
class GuideCaptureSeeder extends Seeder
{
    public function run(): void
    {
        $parent = Category::firstOrCreate(['name' => 'KENDARAAN']);
        Category::firstOrCreate(['name' => 'MOBIL', 'parent_id' => $parent->id]);

        // Pengajuan Barang dan Lapor Gangguan: tiga akun contoh dengan role berbeda.
        $area = Area::firstOrCreate(['name' => 'JAKARTA']);
        $ga = Division::firstOrCreate(['name' => 'GENERAL AFFAIR'], ['area_id' => $area->id]);
        $sales = Division::firstOrCreate(['name' => 'SALES'], ['area_id' => $area->id]);
        ItemRequestScope::firstOrCreate(['division_id' => $ga->id, 'item_request_type_id' => null, 'area_id' => null]);

        $entity = BusinessEntity::where('name', 'CV BERSAMA CS')->value('id');
        $user = fn (string $username, string $name, string $role, array $extra = []): User => tap(User::updateOrCreate(
            ['username' => $username],
            [
                'name' => $name,
                'email' => "{$username}@capture.test",
                'email_verified_at' => Carbon::now(),
                'password' => Hash::make('password'),
                'business_entity_id' => $entity,
                ...$extra,
            ],
        ))->syncRoles([$role]);

        $executor = $user('executor', 'Eko Executor', 'executor', ['division_id' => $ga->id]);
        $user('accounting', 'Ani Accounting', 'accounting');
        $user('pemohon', 'Putri Pemohon', 'requester', ['division_id' => $sales->id, 'approver_user_id' => $executor->id, 'whatsapp_number' => '081234567890', 'whatsapp_login_number' => '081234567890']);

        // Karyawan baru tanpa role dan divisi: memilih divisinya sendiri saat pertama membuka Pengajuan Barang.
        User::updateOrCreate(
            ['username' => 'karyawan'],
            [
                'name' => 'Kiki Karyawan',
                'email' => 'karyawan@capture.test',
                'email_verified_at' => Carbon::now(),
                'password' => Hash::make('password'),
                'business_entity_id' => $entity,
                'division_id' => null,
            ],
        )->syncRoles([]);

        // Sama dengan tipe di data asli: ATK berisi daftar barang; ASSET/NONASSET berisi
        // file persetujuan atasan (PDF) dan lewat tahap Accounting (status PO).
        ItemRequestType::updateOrCreate(['name' => 'ATK'], ['pic_division_id' => $ga->id, 'requires_products' => true, 'requires_attachment' => false, 'requires_accounting_approval' => false, 'is_active' => true]);
        ItemRequestType::updateOrCreate(['name' => 'ASSET/NONASSET'], ['pic_division_id' => $ga->id, 'requires_products' => false, 'requires_attachment' => true, 'requires_accounting_approval' => true, 'is_active' => true]);

        $rim = UnitType::firstOrCreate(['name' => 'RIM']);
        $pcs = UnitType::firstOrCreate(['name' => 'PCS']);
        $atk = ProductCategory::firstOrCreate(['name' => 'ATK']);
        $inventaris = ProductCategory::firstOrCreate(['name' => 'INVENTARIS']);
        Product::updateOrCreate(['name' => 'KERTAS A4 80GR'], ['unit_type_id' => $rim->id, 'product_category_id' => $atk->id, 'price' => 55000]);
        Product::updateOrCreate(['name' => 'PULPEN HITAM'], ['unit_type_id' => $pcs->id, 'product_category_id' => $atk->id, 'price' => 3500]);
        Product::updateOrCreate(['name' => 'KURSI KERJA'], ['unit_type_id' => $pcs->id, 'product_category_id' => $inventaris->id, 'price' => 850000]);

        // Master polis: Kategori dan Cakupan wajib diisi di form Asuransi Bangunan.
        InsuranceCategory::firstOrCreate(['name' => 'ASURANSI']);
        InsuranceScope::firstOrCreate(['name' => 'PAR']);
        InsuranceProvider::firstOrCreate(['name' => 'ACA']);

        // Aset dan BA: staf GA, staf penerima, dan aset stok yang selalu dikembalikan ke Tersedia.
        $job = fn (string $title): ?int => JobTitle::where('title', $title)->value('id');
        $gaStaff = $user('ga', 'Gita General Affair', 'general_affair', ['job_title_id' => $job('GENERAL AFFAIR OFFICER')]);
        $user('budi', 'Budi Santoso', 'requester', ['division_id' => $sales->id, 'job_title_id' => $job('MT WAREHOUSE STAFF')]);
        $user('ob', 'Oki Office Boy', 'office_boy', ['job_title_id' => $job('OFFICE BOY')]);

        // Lokasi/cakupan gangguan dengan staf GA contoh sebagai PIC, supaya laporan contoh memunculkan notifikasi.
        foreach (['HEAD OFFICE', 'TOKO', 'GUDANG'] as $name) {
            ProblemReportCategory::firstOrCreate(['name' => $name])->pics()->sync([$gaStaff->id]);
        }

        $asset = fn (string $name, string $category, string $brand): Asset => Asset::withoutGlobalScopes()->updateOrCreate(
            ['name' => $name],
            [
                'category_id' => Category::where('name', $category)->value('id'),
                'brand_id' => Brand::where('name', $brand)->value('id'),
                'business_entity_id' => $entity,
                // Penanda stok ikut dikembalikan (penjualan antar badan usaha memindahkannya ke pembeli).
                'recipient_business_entity_id' => $entity,
                'purchase_date' => '2026-01-15',
                'condition_status' => AssetCondition::Available,
                'recipient_id' => null,
            ],
        );
        $asset('Laptop Lenovo ThinkPad E14', 'LAPTOP', 'Lenovo');
        // Penjualan antar badan usaha (panduan bab 16): printer stok yang dijual ke CV COMPLETE SELULAR; seed mengembalikannya ke CV BERSAMA CS.
        $asset('Printer Epson L3210', 'PRINTER', 'Epson');

        // Kendaraan: pilihan "Plat Nomor" di checksheet diambil dari atribut aset bernama persis "Plat Nomor".
        $motor = Category::firstOrCreate(['name' => 'MOTOR', 'parent_id' => $parent->id]);
        $plate = CustomAssetAttribute::updateOrCreate(['name' => 'Plat Nomor'], ['type' => CustomAssetAttribute::TYPE_TEXT, 'category_id' => [$motor->id], 'is_active' => true, 'required' => false]);
        AssetAttribute::updateOrCreate(
            ['asset_id' => $asset('Honda Vario B 4321 KLM', 'MOTOR', 'Honda')->id, 'custom_attribute_id' => $plate->id],
            ['attribute_value' => 'B 4321 KLM'],
        );

        // Pekerjaan Vendor: vendor yang dipilih saat membuat tugas.
        Vendor::firstOrCreate(['name' => 'CV Sumber Teknik'], ['contact_person' => 'Pak Joko', 'last_price' => 1500000]);

        // Rekonsiliasi CSA: satu gudang dengan stok yang qty-nya selalu dikembalikan ke 10.
        $warehouse = AssetLocation::updateOrCreate(['external_code' => 'GDG-PST'], ['name' => 'GUDANG PUSAT']);
        $catalog = AssetCatalogItem::updateOrCreate(
            ['source_system' => 'CSA', 'external_code' => 'ATK-001'],
            ['name' => 'KERTAS THERMAL 80MM', 'normalized_name' => Normalizer::key('KERTAS THERMAL 80MM')],
        );
        Asset::withoutGlobalScopes()->updateOrCreate(
            ['name' => 'KERTAS THERMAL 80MM'],
            [
                'business_entity_id' => $entity,
                'asset_catalog_item_id' => $catalog->id,
                'asset_location_id' => $warehouse->id,
                'qty' => 10,
                'inventory_active' => true,
                'condition_status' => AssetCondition::Available,
                'recipient_id' => null,
            ],
        );

        // OB: ruangan dan shift untuk penugasan.
        $rooms = collect(['Ruang Meeting Finance', 'Toilet Lt. 1', 'Pantry'])
            ->map(fn (string $name): int => ObRoom::firstOrCreate(['name' => $name], ['is_active' => true])->id);
        $shift = ObShift::firstOrCreate(['name' => 'Shift Pagi'], ['start_time' => '07:00', 'end_time' => '15:00', 'is_active' => true]);
        $shift->rooms()->sync($rooms->mapWithKeys(fn (int $id, int $i): array => [$id => ['sort_order' => $i]])->all());

        // Security: petugas jaga dan pertanyaan checksheet dengan kunci jawaban.
        $user('satpam', 'Sigit Security', 'security');
        $questions = [
            ['Keamanan', 'Pintu gerbang depan', SecurityAnswerType::Choice, ['Terkunci', 'Terbuka', 'Rusak'], 'Terkunci'],
            ['Keamanan', 'Ada tamu menginap?', SecurityAnswerType::YesNo, null, SecurityAnswerType::NO],
            ['Kelistrikan', 'Lampu area parkir', SecurityAnswerType::Choice, ['Menyala semua', 'Ada yang mati'], 'Menyala semua'],
            ['Kelistrikan', 'AC ruangan sudah dimatikan?', SecurityAnswerType::YesNo, null, SecurityAnswerType::YES],
            ['Kebersihan', 'Halaman parkir', SecurityAnswerType::Choice, ['Bersih', 'Kotor'], 'Bersih'],
        ];
        foreach ($questions as $sort => [$section, $question, $type, $options, $key]) {
            SecurityChecklistItem::withTrashed()->updateOrCreate(
                ['question' => $question],
                ['section' => $section, 'answer_type' => $type, 'options' => $options, 'answer_key' => $key, 'sort' => $sort + 1, 'is_active' => true, 'deleted_at' => null],
            );
        }
    }
}
