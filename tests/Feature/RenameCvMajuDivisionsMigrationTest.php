<?php

namespace Tests\Feature;

use App\Models\Division;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * CV MAJU TECNOLOGI sudah bubar: dua divisi yang namanya masih memuat nama
 * perusahaan itu ikut memakai nama PT MSI, seperti divisi MSI lainnya.
 */
class RenameCvMajuDivisionsMigrationTest extends TestCase
{
    use DatabaseTransactions;

    private const MIGRATION = 'migrations/2026_12_10_100008_rename_cv_maju_divisions_to_msi.php';

    private const OLD_WAREHOUSE = 'GUDANG PRIMA CENTER - CV MAJU TECNOLOGI';

    private const NEW_WAREHOUSE = 'GUDANG PRIMA CENTER - PT MSI';

    private const OLD_HEAD_OFFICE = 'CV MAJU HO JAKARTA';

    private const NEW_HEAD_OFFICE = 'PT MSI HO JAKARTA';

    public function test_divisions_named_after_cv_maju_take_the_msi_name(): void
    {
        $this->freeName(self::NEW_WAREHOUSE);
        $this->freeName(self::NEW_HEAD_OFFICE);
        $warehouse = $this->division(self::OLD_WAREHOUSE);
        $headOffice = $this->division(self::OLD_HEAD_OFFICE);

        $this->migration()->up();

        $this->assertSame(self::NEW_WAREHOUSE, $warehouse->refresh()->name);
        $this->assertSame(self::NEW_HEAD_OFFICE, $headOffice->refresh()->name);
    }

    public function test_a_division_of_another_company_with_maju_in_its_name_keeps_its_name(): void
    {
        $batam = $this->division('GUDANG BATAM - TOP SELULAR MAJU');

        $this->migration()->up();

        $this->assertSame('GUDANG BATAM - TOP SELULAR MAJU', $batam->refresh()->name);
    }

    public function test_a_division_keeps_its_name_while_the_new_name_belongs_to_another_division_even_a_deleted_one(): void
    {
        $warehouse = $this->division(self::OLD_WAREHOUSE);
        $taken = $this->division(self::NEW_WAREHOUSE);
        $taken->delete();

        $this->migration()->up();

        $this->assertSame(self::OLD_WAREHOUSE, $warehouse->refresh()->name);
        $this->assertSame(self::NEW_WAREHOUSE, $taken->refresh()->name);
    }

    public function test_rolling_back_restores_the_old_names(): void
    {
        $this->freeName(self::NEW_WAREHOUSE);
        $this->freeName(self::NEW_HEAD_OFFICE);
        $warehouse = $this->division(self::OLD_WAREHOUSE);
        $headOffice = $this->division(self::OLD_HEAD_OFFICE);
        $migration = $this->migration();
        $migration->up();

        $migration->down();

        $this->assertSame(self::OLD_WAREHOUSE, $warehouse->refresh()->name);
        $this->assertSame(self::OLD_HEAD_OFFICE, $headOffice->refresh()->name);
    }

    /**
     * Divisi aktif bernama persis seperti di production; dibuat bila belum ada.
     */
    private function division(string $name): Division
    {
        $division = Division::withTrashed()->firstOrCreate(['name' => $name]);
        $division->forceFill(['deleted_at' => null])->save();

        return $division;
    }

    /**
     * Di database yang sudah dimigrasi nama baru sudah terpakai; lepaskan dulu
     * supaya tes mulai dari keadaan sebelum migrasi.
     */
    private function freeName(string $name): void
    {
        Division::withTrashed()->where('name', $name)->update(['name' => "{$name} (uji-ganti-nama)"]);
    }

    private function migration(): object
    {
        return require database_path(self::MIGRATION);
    }
}
