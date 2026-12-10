<?php

namespace Tests\Feature;

use App\Enums\ProblemReportStatus;
use App\Exceptions\ItemRequestException;
use App\Filament\Resources\ProblemReportResource\Pages\CreateProblemReport;
use App\Filament\Resources\ProblemReportResource\Pages\ListProblemReports;
use App\Filament\Resources\ProblemReportResource\Pages\ViewProblemReport;
use App\Models\Division;
use App\Models\ProblemReport;
use App\Models\ProblemReportCategory;
use App\Models\User;
use App\Services\ProblemReportWorkflow;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ProblemReportWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private ProblemReportWorkflow $workflow;

    private ProblemReportCategory $umum;

    private ProblemReportCategory $komputer;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->workflow = app(ProblemReportWorkflow::class);
        $this->umum = ProblemReportCategory::create(['name' => 'UMUM']);
        $this->komputer = ProblemReportCategory::create(['name' => 'KOMPUTER-test']);
    }

    public function test_reporter_may_only_have_one_open_report_and_confirms_after_closing(): void
    {
        $reporter = User::factory()->create();
        $ga = User::factory()->create();

        $report = $this->report($reporter, $this->komputer);
        $this->assertSame('PR'.$report->id, $report->code);

        try {
            $this->report($reporter, $this->komputer);
            $this->fail('Laporan kedua seharusnya ditolak.');
        } catch (ItemRequestException $exception) {
            $this->assertStringContainsString('menunggu', $exception->getMessage());
        }

        try {
            $this->workflow->confirm($report, $reporter);
            $this->fail('Konfirmasi sebelum ditutup seharusnya ditolak.');
        } catch (ItemRequestException) {
            $this->assertTrue(true);
        }

        $this->workflow->process($report, $ga, ProblemReportStatus::Closed, now(), 'Problem_Report_File/after.jpg', 'diganti kabel');
        $report->refresh();
        $this->assertSame(ProblemReportStatus::Closed, $report->status);
        $this->assertSame($ga->id, $report->closed_by_user_id);
        $this->assertFalse($report->isConfirmed());

        $this->workflow->confirm($report, $reporter, 'mantap');
        $this->assertTrue($report->refresh()->isConfirmed());
        $this->assertInstanceOf(ProblemReport::class, $this->report($reporter, $this->komputer));
    }

    public function test_cancelling_confirms_immediately_and_closed_reports_auto_confirm_after_a_day(): void
    {
        $ga = User::factory()->create();
        $cancelled = $this->report(User::factory()->create(), $this->komputer);
        $this->workflow->process($cancelled, $ga, ProblemReportStatus::Cancelled, null, null, 'duplikat');
        $this->assertTrue($cancelled->refresh()->isConfirmed());

        $old = $this->report(User::factory()->create(), $this->komputer);
        $this->workflow->process($old, $ga, ProblemReportStatus::Closed);
        $old->forceFill(['closed_at' => now()->subDays(2)])->save();

        $fresh = $this->report(User::factory()->create(), $this->komputer);
        $this->workflow->process($fresh, $ga, ProblemReportStatus::Closed);

        $this->artisan('problem-reports:auto-confirm')->assertSuccessful();

        $this->assertTrue($old->refresh()->isConfirmed());
        $this->assertFalse($fresh->refresh()->isConfirmed());
    }

    public function test_ga_handles_every_report_whatever_their_division_and_reporter_sees_own(): void
    {
        // Laporan ditangani GA; divisi tempat akun GA tercatat tidak membagi laporan yang ia lihat.
        $ga = User::factory()->create(['division_id' => Division::firstOrCreate(['name' => 'DIVISI-uji-ga'])->id]);
        $ga->assignRole(Role::findByName('general_affair', 'web'));
        $reporter = User::factory()->create();
        $reporter->assignRole(Role::findByName('requester', 'web'));

        $general = $this->report($reporter, $this->umum);
        $it = $this->report(User::factory()->create(), $this->komputer);

        $this->actingAs($ga);
        Livewire::test(ListProblemReports::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$general, $it]);
        Livewire::test(ViewProblemReport::class, ['record' => $it->getRouteKey()])
            ->assertOk()
            ->assertActionVisible('process')
            ->assertActionHasLabel('process', 'Proses (GA)')
            ->assertActionHidden('confirm');

        $this->actingAs($reporter);
        Livewire::test(ListProblemReports::class)
            ->assertCanSeeTableRecords([$general])
            ->assertCanNotSeeTableRecords([$it]);
    }

    public function test_submitting_the_form_saves_the_location_and_notifies_its_pic(): void
    {
        Storage::fake('public');
        $pic = User::factory()->create(['access_all_business_entities' => true]);
        $pic->givePermissionTo([
            Permission::findOrCreate('Process:ProblemReport', 'web'),
            Permission::findOrCreate('ViewAll:ProblemReport', 'web'),
        ]);
        $location = ProblemReportCategory::create(['name' => 'HO-uji-form-gangguan']);
        $location->pics()->attach($pic);
        $reporter = $this->storeEmployee();
        $this->actingAs($reporter);

        Livewire::test(CreateProblemReport::class)
            ->assertFormFieldExists('problem_report_category_id', fn (Select $field): bool => $field->getLabel() === 'Lokasi / Cakupan')
            ->assertFormFieldExists('description', fn (Textarea $field): bool => str_starts_with((string) $field->getPlaceholder(), 'Contoh:'))
            ->fillForm([
                'problem_report_category_id' => $location->id,
                'title' => 'Lampu kanopi mati',
                'description' => 'Tiga titik mati sejak Senin malam.',
                'photo_before' => UploadedFile::fake()->image('kanopi.jpg'),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $report = ProblemReport::query()->where('user_id', $reporter->id)->sole();
        $this->assertSame($location->id, $report->problem_report_category_id);
        $this->assertSame('Lampu kanopi mati', $report->title);
        $this->assertSame("Laporan gangguan baru {$report->code}", $pic->notifications()->sole()->data['title']);
    }

    public function test_inactive_location_cannot_be_used_for_a_new_report(): void
    {
        $legacy = ProblemReportCategory::create(['name' => 'UMUM-uji-nonaktif', 'is_active' => false]);
        $reporter = User::factory()->create();

        try {
            $this->report($reporter, $legacy);
            $this->fail('Lokasi nonaktif seharusnya ditolak.');
        } catch (ItemRequestException $exception) {
            $this->assertSame('Lokasi / cakupan UMUM-uji-nonaktif sudah tidak aktif.', $exception->getMessage());
        }

        $this->assertSame(0, ProblemReport::query()->where('user_id', $reporter->id)->count());
    }

    public function test_location_is_required_only_once_an_active_location_exists(): void
    {
        $data = ['description' => 'Rusak', 'photo_before' => 'Problem_Report_File/before.jpg'];
        ProblemReportCategory::query()->update(['is_active' => false]);

        $withoutLocation = $this->workflow->create(User::factory()->create(), $data);

        $this->assertNull($withoutLocation->problem_report_category_id);

        ProblemReportCategory::create(['name' => 'HO-uji-wajib']);

        try {
            $this->workflow->create(User::factory()->create(), $data);
            $this->fail('Lokasi seharusnya wajib begitu ada yang aktif.');
        } catch (ItemRequestException $exception) {
            $this->assertSame('Harap pilih lokasi / cakupan gangguan.', $exception->getMessage());
        }
    }

    public function test_report_form_offers_only_active_locations(): void
    {
        $active = ProblemReportCategory::create(['name' => 'HO-uji-pilihan']);
        $legacy = ProblemReportCategory::create(['name' => 'UMUM-uji-pilihan', 'is_active' => false]);
        $this->actingAs($this->storeEmployee());

        Livewire::test(CreateProblemReport::class)
            ->assertFormFieldExists('problem_report_category_id', function (Select $field) use ($active, $legacy): bool {
                $options = $field->getOptions();

                return array_key_exists($active->id, $options) && ! array_key_exists($legacy->id, $options);
            });
    }

    public function test_report_form_skips_the_location_while_none_is_active(): void
    {
        Storage::fake('public');
        ProblemReportCategory::query()->update(['is_active' => false]);
        $reporter = $this->storeEmployee();
        $this->actingAs($reporter);

        Livewire::test(CreateProblemReport::class)
            ->assertFormFieldIsHidden('problem_report_category_id')
            ->fillForm([
                'description' => 'AC ruang rapat lantai 2 bocor sejak pagi.',
                'photo_before' => UploadedFile::fake()->image('ac.jpg'),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertNull(ProblemReport::query()->where('user_id', $reporter->id)->sole()->problem_report_category_id);
    }

    public function test_form_tells_ga_recording_for_someone_else_that_the_reporter_is_noted_not_ga(): void
    {
        ProblemReportCategory::create(['name' => 'HO-uji-sapaan']);

        $this->actingAs($this->storeEmployee());
        Livewire::test(CreateProblemReport::class)
            ->assertSee('Lokasi dan nama Anda sudah tercatat')
            ->assertDontSee('nama pelapor sudah tercatat');

        $ga = User::factory()->create();
        $ga->assignRole(Role::findByName('general_affair', 'web'));
        $this->actingAs($ga);
        Livewire::test(CreateProblemReport::class)
            ->assertFormFieldExists('user_id')
            ->assertSee('Lokasi dan nama pelapor sudah tercatat')
            ->assertDontSee('nama Anda sudah tercatat');
    }

    /**
     * Karyawan toko yang sudah punya divisi, jadi boleh langsung melapor.
     */
    private function storeEmployee(): User
    {
        return User::factory()->create(['division_id' => Division::firstOrCreate(['name' => 'TOKO-uji-form-gangguan'])->id]);
    }

    private function report(User $reporter, ProblemReportCategory $category): ProblemReport
    {
        return $this->workflow->create($reporter, [
            'problem_report_category_id' => $category->id,
            'description' => 'Rusak',
            'photo_before' => 'Problem_Report_File/before.jpg',
        ]);
    }
}
