<?php

namespace Tests\Feature;

use App\Enums\WaNotificationType;
use App\Filament\Pages\WaNotificationSettings;
use App\Jobs\SendProblemReportWhatsAppMessageJob;
use App\Models\BusinessEntity;
use App\Models\ProblemReport;
use App\Models\ProblemReportCategory;
use App\Models\User;
use App\Models\WaNotificationLog;
use App\Models\WaNotificationSetting;
use App\Services\ProblemReportWorkflow;
use App\Services\WhatsAppGateway;
use App\Support\ProblemReportWhatsAppMessage;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Laporan gangguan baru hanya dikabarkan ke PIC lokasi/cakupannya (bukan ke
 * semua staf GA) dan ke pelapor, tanpa menembus batas badan usaha.
 */
class ProblemReportNotifierTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // PIC yang sudah diatur di database developer tidak ikut menjadi penerima.
        DB::table('problem_report_category_user')->delete();
    }

    public function test_new_report_notifies_only_the_pics_of_its_location_and_sends_the_reporter_a_receipt(): void
    {
        $this->enableWhatsApp();
        Queue::fake([SendProblemReportWhatsAppMessageJob::class]);
        $viki = $this->processor(['name' => 'Viki Uji', 'whatsapp_number' => '081200000001']);
        $meka = $this->processor(['name' => 'Meka Uji']);
        $otherStaff = $this->processor(['name' => 'Staf GA Lain', 'whatsapp_number' => '081200000003']);
        $warehousePic = $this->processor(['name' => 'PIC Gudang', 'whatsapp_number' => '081200000004']);
        $headOffice = $this->location('HO-uji-notif', $viki, $meka);
        $this->location('GUDANG-uji-notif', $warehousePic);
        $reporter = User::factory()->create(['name' => 'Budi Uji', 'whatsapp_number' => '0812-0000-0009']);

        $report = $this->report($reporter, $headOffice, ['title' => 'Lampu kanopi mati', 'description' => 'Tiga titik mati sejak Senin malam.']);

        $this->assertSame(["Laporan gangguan baru {$report->code}"], $this->titles($viki));
        $this->assertSame("/admin/problem-reports/{$report->id}", $viki->notifications()->sole()->data['actions'][0]['url']);
        $this->assertSame(["Laporan gangguan baru {$report->code}"], $this->titles($meka));
        $this->assertSame([], $this->titles($otherStaff));
        $this->assertSame([], $this->titles($warehousePic));
        $this->assertSame(["Laporan gangguan {$report->code} diterima"], $this->titles($reporter));
        $this->assertSame('HO-uji-notif · PIC GA: Meka Uji, Viki Uji', $reporter->notifications()->sole()->data['body']);

        // Meka tidak punya nomor WhatsApp: cukup lonceng.
        Queue::assertPushed(SendProblemReportWhatsAppMessageJob::class, 2);
        Queue::assertPushed(SendProblemReportWhatsAppMessageJob::class, fn (SendProblemReportWhatsAppMessageJob $job): bool => $job->phoneNumber === '6281200000001'
            && $job->problemReportId === $report->id
            && str_contains($job->message, "Laporan baru · *{$report->code}*")
            && str_contains($job->message, '*Lampu kanopi mati*')
            && str_contains($job->message, 'HO-uji-notif')
            && str_contains($job->message, 'Tiga titik mati sejak Senin malam.')
            && str_contains($job->message, 'Budi Uji')
            && str_contains($job->message, 'https://wa.me/6281200000009'));
        Queue::assertPushed(SendProblemReportWhatsAppMessageJob::class, fn (SendProblemReportWhatsAppMessageJob $job): bool => $job->phoneNumber === '6281200000009'
            && str_contains($job->message, "Laporan diterima · *{$report->code}*")
            && str_contains($job->message, 'PIC GA: Meka Uji, Viki Uji'));
    }

    public function test_pic_is_not_notified_about_a_report_from_a_business_entity_they_cannot_access(): void
    {
        $msg = BusinessEntity::factory()->create();
        $complete = BusinessEntity::factory()->create();
        $central = $this->processor(['name' => 'PIC Pusat']);
        $msgPic = $this->processor(['name' => 'PIC MSG', 'business_entity_id' => $msg->id, 'access_all_business_entities' => false]);
        $shared = $this->location('HO-bersama-uji-notif', $central, $msgPic);

        $fromComplete = $this->report(User::factory()->create(['business_entity_id' => $complete->id]), $shared);
        $fromMsg = $this->report(User::factory()->create(['business_entity_id' => $msg->id]), $shared);

        $this->assertSame(["Laporan gangguan baru {$fromMsg->code}"], $this->titles($msgPic));
        $this->assertEqualsCanonicalizing(
            ["Laporan gangguan baru {$fromComplete->code}", "Laporan gangguan baru {$fromMsg->code}"],
            $this->titles($central),
        );
    }

    public function test_location_without_an_eligible_pic_falls_back_to_pics_of_other_locations_who_may_open_the_report(): void
    {
        $entity = BusinessEntity::factory()->create();
        $elsewhere = BusinessEntity::factory()->create();
        $central = $this->processor(['name' => 'PIC Pusat']);
        $outsider = $this->processor(['name' => 'PIC Cabang', 'business_entity_id' => $elsewhere->id, 'access_all_business_entities' => false]);
        $this->location('HO-uji-notif', $central);
        $unassigned = $this->location('MESS-uji-notif');
        $foreign = $this->location('CABANG-uji-notif', $outsider);
        $reporter = User::factory()->create(['business_entity_id' => $entity->id]);

        $withoutPic = $this->report($reporter, $unassigned);
        $picCannotSeeIt = $this->report(User::factory()->create(['business_entity_id' => $entity->id]), $foreign);

        $this->assertEqualsCanonicalizing(
            ["Laporan gangguan baru {$withoutPic->code}", "Laporan gangguan baru {$picCannotSeeIt->code}"],
            $this->titles($central),
        );
        $this->assertSame([], $this->titles($outsider));
        $this->assertSame('MESS-uji-notif · PIC GA: PIC Pusat', $reporter->notifications()->sole()->data['body']);
    }

    public function test_pics_of_inactive_locations_are_not_used_as_fallback(): void
    {
        $retired = $this->processor(['name' => 'PIC Lokasi Nonaktif']);
        $current = $this->processor(['name' => 'PIC Lokasi Aktif']);
        $this->location('TOKO-TUTUP-uji-notif', $retired)->update(['is_active' => false]);
        $this->location('HO-uji-notif', $current);
        $unassigned = $this->location('MESS-uji-notif');

        $report = $this->report(User::factory()->create(), $unassigned);

        $this->assertSame(["Laporan gangguan baru {$report->code}"], $this->titles($current));
        $this->assertSame([], $this->titles($retired));
    }

    public function test_report_without_location_still_sends_the_reporter_a_receipt(): void
    {
        ProblemReportCategory::query()->update(['is_active' => false]);
        $reporter = User::factory()->create();

        $report = app(ProblemReportWorkflow::class)->create($reporter, [
            'description' => 'AC bocor',
            'photo_before' => 'Problem_Report_File/before.jpg',
        ]);

        $this->assertSame(["Laporan gangguan {$report->code} diterima"], $this->titles($reporter));
        $this->assertSame('Masuk antrean GA', $reporter->notifications()->sole()->data['body']);
    }

    public function test_staff_who_may_process_reports_but_are_not_pics_are_never_notified(): void
    {
        $staff = [$this->processor(), $this->processor(), $this->processor()];
        $location = $this->location('TOKO-uji-notif');
        $reporter = User::factory()->create();

        $report = $this->report($reporter, $location);

        foreach ($staff as $member) {
            $this->assertSame([], $this->titles($member));
        }
        $this->assertSame(["Laporan gangguan {$report->code} diterima"], $this->titles($reporter));
        $this->assertSame('TOKO-uji-notif · Masuk antrean GA', $reporter->notifications()->sole()->data['body']);
    }

    public function test_pic_who_can_no_longer_process_reports_or_log_in_is_skipped(): void
    {
        $active = $this->processor(['name' => 'PIC Aktif']);
        $disabled = $this->processor(['name' => 'PIC Nonaktif', 'login_disabled' => true]);
        $demoted = User::factory()->create(['name' => 'Bekas PIC', 'access_all_business_entities' => true]);
        $demoted->givePermissionTo(Permission::findOrCreate('ViewAll:ProblemReport', 'web'));
        $location = $this->location('HO-uji-notif', $active, $disabled, $demoted);

        $report = $this->report(User::factory()->create(), $location);

        $this->assertSame(["Laporan gangguan baru {$report->code}"], $this->titles($active));
        $this->assertSame([], $this->titles($disabled));
        $this->assertSame([], $this->titles($demoted));
    }

    public function test_report_filed_on_behalf_names_who_recorded_it_and_skips_the_pic_who_filed_it(): void
    {
        $viki = $this->processor(['name' => 'Viki Uji']);
        $meka = $this->processor(['name' => 'Meka Uji']);
        $location = $this->location('HO-uji-notif', $viki, $meka);
        $reporter = User::factory()->create();

        $report = app(ProblemReportWorkflow::class)->create($viki, [
            'user_id' => $reporter->id,
            'problem_report_category_id' => $location->id,
            'description' => 'AC bocor',
            'photo_before' => 'Problem_Report_File/before.jpg',
        ]);

        $this->assertSame([], $this->titles($viki));
        $this->assertSame(["Laporan gangguan baru {$report->code}"], $this->titles($meka));
        $this->assertSame(
            'HO-uji-notif · PIC GA: Meka Uji, Viki Uji · Dicatat oleh Viki Uji',
            $reporter->notifications()->sole()->data['body'],
        );
    }

    public function test_notification_escapes_markup_typed_by_the_reporter(): void
    {
        $pic = $this->processor();
        $location = $this->location('HO-uji-notif', $pic);

        $this->report(User::factory()->create(), $location, ['title' => '<a href="https://evil.test">klik</a>']);

        $body = $pic->notifications()->sole()->data['body'];
        $this->assertStringContainsString('&lt;a href=', $body);
        $this->assertStringNotContainsString('<a href=', $body);
    }

    public function test_whatsapp_message_keeps_bold_markup_intact_and_does_not_repeat_the_title(): void
    {
        $report = new ProblemReport(['code' => 'PR-uji', 'title' => 'AC *bocor*', 'description' => 'ac *BOCOR*']);

        $message = ProblemReportWhatsAppMessage::forPic($report, 'https://gais.test/admin/problem-reports/1');

        $this->assertStringContainsString("\n\n*AC bocor*\n\n", $message);
        $this->assertSame(1, substr_count(mb_strtolower($message), 'bocor'));
    }

    public function test_whatsapp_follows_the_notification_setting_while_the_bell_is_always_sent(): void
    {
        $this->enableWhatsApp();
        WaNotificationSetting::current()->update(['notify_problem_report' => false]);
        Queue::fake([SendProblemReportWhatsAppMessageJob::class]);
        $pic = $this->processor(['whatsapp_number' => '081200000001']);
        $location = $this->location('HO-uji-notif', $pic);

        $report = $this->report(User::factory()->create(['whatsapp_number' => '081200000009']), $location);

        Queue::assertNotPushed(SendProblemReportWhatsAppMessageJob::class);
        $this->assertSame(["Laporan gangguan baru {$report->code}"], $this->titles($pic));
    }

    public function test_settings_page_loads_and_saves_the_problem_report_whatsapp_switch(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        WaNotificationSetting::current()->update(['notify_problem_report' => true]);
        $admin = User::factory()->create();
        $admin->givePermissionTo(Permission::findOrCreate('View:WaNotificationSettings', 'web'));
        $this->actingAs($admin);

        Livewire::test(WaNotificationSettings::class)
            ->assertFormSet(['notify_problem_report' => true])
            ->fillForm(['notify_problem_report' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse(WaNotificationSetting::current()->notify_problem_report);
    }

    public function test_report_is_still_created_when_the_whatsapp_gateway_rejects_the_message(): void
    {
        $this->enableWhatsApp();
        Exceptions::fake();
        $this->app->instance(WhatsAppGateway::class, $this->gateway(accepts: false));
        $pic = $this->processor(['whatsapp_number' => '081200000001']);
        $location = $this->location('HO-uji-notif', $pic);

        $report = $this->report(User::factory()->create(), $location);

        $this->assertModelExists($report);
        $this->assertSame(["Laporan gangguan baru {$report->code}"], $this->titles($pic));
        $this->assertSame(
            [WaNotificationLog::STATUS_FAILED],
            WaNotificationLog::query()->where('notif_type', WaNotificationType::ProblemReport->value)->where('reference_id', $report->id)->pluck('status')->all(),
        );
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_whatsapp_job_records_a_delivered_message_in_the_whatsapp_log(): void
    {
        $gateway = $this->gateway(accepts: true);

        (new SendProblemReportWhatsAppMessageJob(990001, '6281200000001', 'Laporan baru PR990001'))->handle($gateway);

        $this->assertSame([['6281200000001', 'Laporan baru PR990001']], $gateway->sent);
        $log = WaNotificationLog::query()->where('reference_id', 990001)->sole();
        $this->assertSame(WaNotificationType::ProblemReport, $log->notif_type);
        $this->assertSame(WaNotificationLog::STATUS_SUCCESS, $log->status);
        $this->assertSame('6281200000001', $log->phone);
    }

    /**
     * Staf yang boleh memproses dan melihat semua laporan (seperti role GA),
     * berakses semua badan usaha kecuali ditentukan lain.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function processor(array $attributes = []): User
    {
        $user = User::factory()->create(['access_all_business_entities' => true, ...$attributes]);
        $user->givePermissionTo([
            Permission::findOrCreate('Process:ProblemReport', 'web'),
            Permission::findOrCreate('ViewAll:ProblemReport', 'web'),
        ]);

        return $user;
    }

    private function location(string $name, User ...$pics): ProblemReportCategory
    {
        $location = ProblemReportCategory::create(['name' => $name]);
        $location->pics()->attach(array_map(fn (User $pic): int => $pic->id, $pics));

        return $location;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function report(User $reporter, ProblemReportCategory $location, array $data = []): ProblemReport
    {
        return app(ProblemReportWorkflow::class)->create($reporter, [
            'problem_report_category_id' => $location->id,
            'description' => 'Rusak',
            'photo_before' => 'Problem_Report_File/before.jpg',
            ...$data,
        ]);
    }

    /**
     * Judul notifikasi lonceng yang diterima user.
     *
     * @return list<string>
     */
    private function titles(User $user): array
    {
        return $user->notifications()->get()->map(fn ($notification): string => $notification->data['title'])->values()->all();
    }

    private function enableWhatsApp(): void
    {
        config()->set('services.whatsapp_gateway.url', 'https://wag.test');
        config()->set('services.whatsapp_gateway.token', 'wag-secret');

        WaNotificationSetting::current()->update(['is_enabled' => true, 'notify_problem_report' => true]);
    }

    /**
     * Gateway tiruan: mencatat pesan tanpa menyentuh jaringan.
     */
    private function gateway(bool $accepts): WhatsAppGateway
    {
        return new class($accepts) extends WhatsAppGateway
        {
            /** @var list<array{0: string, 1: string}> */
            public array $sent = [];

            public function __construct(private readonly bool $accepts)
            {
                parent::__construct();
            }

            public function send($phoneNumber, string $message): bool
            {
                $this->sent[] = [(string) $phoneNumber, $message];

                return $this->accepts;
            }
        };
    }
}
