<?php

namespace Tests\Feature;

use App\Models\Area;
use App\Models\Division;
use App\Models\ItemRequest;
use App\Models\ItemRequestType;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Divisi lama GUDANG MEDAN dan GUDANG ACEH hanya dihapus selama memang tidak
 * terpakai; divisi yang masih punya akun atau riwayat pengajuan dibiarkan.
 */
class DeleteUnusedWarehouseDivisionsMigrationTest extends TestCase
{
    use DatabaseTransactions;

    private const MIGRATION = 'migrations/2026_12_10_100007_delete_unused_medan_and_aceh_warehouse_divisions.php';

    public function test_unused_medan_and_aceh_divisions_are_soft_deleted_and_other_divisions_are_kept(): void
    {
        $msi = $this->msiArea();
        $medan = $this->division('GUDANG MEDAN', $msi);
        $aceh = $this->division('GUDANG ACEH', $msi);
        $newMedan = Division::create(['name' => 'GUDANG MEDAN - uji-hapus', 'area_id' => $msi->id]);

        $this->migration()->up();

        $this->assertSoftDeleted($medan);
        $this->assertSoftDeleted($aceh);
        $this->assertNotSoftDeleted($newMedan);
    }

    public function test_a_listed_division_that_still_has_an_account_is_kept(): void
    {
        $medan = $this->division('GUDANG MEDAN', $this->msiArea());
        User::factory()->create(['division_id' => $medan->id]);

        $this->migration()->up();

        $this->assertNotSoftDeleted($medan);
    }

    public function test_a_listed_division_with_past_requests_is_kept(): void
    {
        $medan = $this->division('GUDANG MEDAN', $this->msiArea());
        ItemRequest::create([
            'user_id' => User::factory()->create()->id,
            'division_id' => $medan->id,
            'item_request_type_id' => ItemRequestType::create(['name' => 'ATK-uji-hapus'])->id,
            'requested_at' => now(),
        ]);

        $this->migration()->up();

        $this->assertNotSoftDeleted($medan);
    }

    public function test_a_listed_division_outside_the_msi_area_is_kept(): void
    {
        $this->msiArea();
        $medan = $this->division('GUDANG MEDAN', Area::create(['name' => 'LAIN-uji-hapus']));

        $this->migration()->up();

        $this->assertNotSoftDeleted($medan);
    }

    public function test_rolling_back_restores_the_deleted_divisions(): void
    {
        $medan = $this->division('GUDANG MEDAN', $this->msiArea());
        $migration = $this->migration();
        $migration->up();

        $migration->down();

        $this->assertNotSoftDeleted($medan);
    }

    /**
     * Area yang dipakai migrasi; di database dev sudah ada, selain itu dibuat.
     */
    private function msiArea(): Area
    {
        return Area::query()->firstOrCreate(['name' => 'PT MEDIA SELULAR INDONESIA']);
    }

    /**
     * Divisi bernama persis seperti di production, belum dihapus, di $area.
     */
    private function division(string $name, Area $area): Division
    {
        $division = Division::withTrashed()->firstOrCreate(['name' => $name]);
        $division->forceFill(['area_id' => $area->id, 'deleted_at' => null])->save();

        return $division;
    }

    private function migration(): object
    {
        return require database_path(self::MIGRATION);
    }
}
