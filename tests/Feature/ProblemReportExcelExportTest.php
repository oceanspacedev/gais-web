<?php

namespace Tests\Feature;

use App\Filament\Resources\ProblemReportResource\Pages\ListProblemReports;
use App\Models\ProblemReport;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Ekspor Excel (pxlrbt ExportBulkAction ->fromTable()) laporan gangguan: kolom
 * dateTime()/date() Filament 5 harus terformat, bukan 500
 * "Target [Illuminate\Database\Eloquent\Model] is not instantiable".
 */
class ProblemReportExcelExportTest extends TestCase
{
    use DatabaseTransactions;

    public function test_bulk_export_downloads_xlsx_with_formatted_date_columns(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $user = User::factory()->create(['access_all_business_entities' => true]);
        foreach (['ViewAny:ProblemReport', 'View:ProblemReport', 'ViewAll:ProblemReport', 'Export:ProblemReport'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user = $user->fresh());

        $reports = collect(range(1, 4))->map(fn (int $i): ProblemReport => ProblemReport::create([
            'user_id' => $user->id,
            'reported_at' => Carbon::create(2026, 3, $i, 8 + $i, 15),
            'scheduled_at' => Carbon::create(2026, 4, $i),
            'description' => "__pr_export_{$i}__",
        ])->refresh());

        $component = Livewire::test(ListProblemReports::class)
            ->callTableBulkAction('export', $reports)
            ->assertHasNoErrors();

        $content = base64_decode((string) data_get($component->effects, 'download.content'));
        $this->assertStringStartsWith('PK', $content, 'Unduhan harus berupa xlsx (zip).');
        $this->assertStringEndsWith('.xlsx', (string) data_get($component->effects, 'download.name'));

        $path = tempnam(sys_get_temp_dir(), 'pr-export').'.xlsx';
        file_put_contents($path, $content);
        $cells = collect(IOFactory::load($path)->getActiveSheet()->toArray())->flatten()->filter()->map(fn ($v): string => (string) $v);
        @unlink($path);

        foreach ($reports as $i => $report) {
            $n = $i + 1;
            $this->assertContains($report->code, $cells, "Kode {$report->code} harus ada di ekspor.");
            $this->assertContains(sprintf('%02d/03/2026 %02d:15', $n, 8 + $n), $cells, 'Kolom dateTime(d/m/Y H:i) harus terformat.');
            $this->assertContains(sprintf('%02d/04/2026', $n), $cells, 'Kolom date(d/m/Y) harus terformat.');
        }
    }
}
