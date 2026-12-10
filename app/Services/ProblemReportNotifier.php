<?php

namespace App\Services;

use App\Filament\Resources\ProblemReportResource;
use App\Jobs\SendProblemReportWhatsAppMessageJob;
use App\Models\ProblemReport;
use App\Models\User;
use App\Models\WaNotificationSetting;
use App\Support\PhoneNumber;
use App\Support\ProblemReportWhatsAppMessage;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Notifikasi laporan gangguan baru, dengan pola yang sama seperti Helpdesk: PIC
 * lokasi/cakupan dikabari ada laporan masuk, dan pelapor menerima tanda terima
 * berisi siapa PIC-nya. Dikirim lewat lonceng panel dan, bila diaktifkan di
 * Notifikasi WA dan penerima punya nomor, lewat WhatsApp.
 *
 * Isolasi badan usaha: PIC hanya dikabari bila ia memang boleh membuka laporan
 * itu (ProblemReport::visibility(), termasuk pembatas badan usaha) dan masih
 * boleh memprosesnya. Lokasi tanpa PIC yang memenuhi syarat dialihkan ke PIC
 * lokasi lain yang memenuhi syarat supaya laporan tidak lolos tanpa kabar;
 * tidak pernah ke semua pemegang role GA.
 */
class ProblemReportNotifier
{
    /**
     * Dimuat sekaligus supaya cek izin dan badan usaha tiap kandidat tidak
     * menjalankan query sendiri-sendiri.
     */
    private const ACCESS_RELATIONS = ['roles', 'permissions', 'accessibleBusinessEntities'];

    /**
     * Umumkan laporan yang baru dibuat $actor. Laporan sudah tersimpan, jadi
     * kegagalan notifikasi hanya dilaporkan dan tidak membatalkannya.
     */
    public function reported(ProblemReport $report, User $actor): void
    {
        DB::afterCommit(function () use ($report, $actor): void {
            try {
                $this->announce($report, $actor);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    private function announce(ProblemReport $report, User $actor): void
    {
        $report->loadMissing(['user', 'division', 'businessEntity', 'category']);

        $reporter = $report->user;
        $pics = $this->picsFor($report);
        // Lonceng memakai tautan relatif supaya tetap benar di host mana pun; WhatsApp butuh alamat lengkap.
        $path = ProblemReportResource::getUrl('view', ['record' => $report], isAbsolute: false, panel: 'admin');
        $url = ProblemReportResource::getUrl('view', ['record' => $report], panel: 'admin');
        $whatsapp = $this->whatsappEnabled();
        $recordedBy = $reporter !== null && ! $actor->is($reporter) ? $actor : null;

        // Pembuat laporan tidak dikabari tentang laporan yang baru ia buat sendiri.
        $recipients = $pics->reject(fn (User $pic): bool => $pic->is($actor))->values();

        foreach ($recipients as $pic) {
            $this->deliver(
                $pic,
                $report,
                $this->picNotification($report, $path),
                $whatsapp ? ProblemReportWhatsAppMessage::forPic($report, $url, $recordedBy) : null,
            );
        }

        // PIC yang melapor sendiri sudah menerima kabar sebagai PIC.
        if ($reporter === null || $recipients->contains(fn (User $pic): bool => $pic->is($reporter))) {
            return;
        }

        $picNames = $pics->pluck('name')->all();

        $this->deliver(
            $reporter,
            $report,
            $this->receiptNotification($report, $path, $picNames, $recordedBy),
            $whatsapp ? ProblemReportWhatsAppMessage::forReporter($report, $url, $picNames, $recordedBy) : null,
        );
    }

    /**
     * Satu penerima gagal tidak menggugurkan penerima berikutnya.
     */
    private function deliver(User $recipient, ProblemReport $report, Notification $notification, ?string $whatsappMessage): void
    {
        try {
            $notification->sendToDatabase($recipient);

            $phone = $whatsappMessage === null ? null : PhoneNumber::canonical($recipient->whatsapp_number);

            if ($phone !== null) {
                SendProblemReportWhatsAppMessageJob::dispatch($report->getKey(), $phone, $whatsappMessage);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * PIC yang menangani $report: PIC lokasi/cakupannya yang memenuhi syarat;
     * bila tidak ada (atau laporan tanpa lokasi), PIC lokasi/cakupan aktif lain
     * yang memenuhi syarat.
     *
     * @return Collection<int, User>
     */
    private function picsFor(ProblemReport $report): Collection
    {
        $assigned = $report->category === null
            ? new Collection
            : $this->eligible($report->category->pics()->with(self::ACCESS_RELATIONS)->get(), $report);

        if ($assigned->isNotEmpty()) {
            return $assigned;
        }

        return $this->eligible(
            User::query()
                ->whereHas('picProblemReportCategories', fn (Builder $locations): Builder => $locations->active())
                ->with(self::ACCESS_RELATIONS)
                ->get(),
            $report,
        );
    }

    /**
     * Memenuhi syarat: login aktif, masih boleh memproses laporan gangguan, dan
     * boleh membuka laporan ini (termasuk pembatas badan usaha).
     *
     * @param  Collection<int, User>  $candidates
     * @return Collection<int, User>
     */
    private function eligible(Collection $candidates, ProblemReport $report): Collection
    {
        return $candidates
            ->filter(fn (User $candidate): bool => ! $candidate->isLoginDisabled()
                && $candidate->can('process', ProblemReport::class)
                && $report->isVisibleTo($candidate))
            ->sortBy('name')
            ->values();
    }

    /**
     * WhatsApp mengikuti saklar utama dan saklar laporan gangguan di Notifikasi
     * WA; gateway yang belum dikonfigurasi dilewati tanpa memenuhi log.
     */
    private function whatsappEnabled(): bool
    {
        if (blank(config('services.whatsapp_gateway.url')) || blank(config('services.whatsapp_gateway.token'))) {
            return false;
        }

        $setting = WaNotificationSetting::current();

        return $setting->is_enabled && $setting->notify_problem_report;
    }

    private function picNotification(ProblemReport $report, string $url): Notification
    {
        $reporter = $report->user;
        $from = $reporter === null ? null : 'Pelapor: '.$reporter->name.($report->division ? " ({$report->division->name})" : '');

        return $this->notification(
            "Laporan gangguan baru {$report->code}",
            [$this->headline($report), $report->category?->name, $from],
            $url,
        )->warning();
    }

    /**
     * @param  list<string>  $picNames
     */
    private function receiptNotification(ProblemReport $report, string $url, array $picNames, ?User $recordedBy): Notification
    {
        return $this->notification(
            "Laporan gangguan {$report->code} diterima",
            [
                $report->category?->name,
                $picNames !== [] ? 'PIC GA: '.implode(', ', $picNames) : 'Masuk antrean GA',
                $recordedBy !== null ? 'Dicatat oleh '.$recordedBy->name : null,
            ],
            $url,
        )->success();
    }

    /**
     * Isi notifikasi dirender sebagai HTML, jadi teks dari pengguna di-escape.
     *
     * @param  array<int, string|null>  $lines
     */
    private function notification(string $title, array $lines, string $url): Notification
    {
        return Notification::make()
            ->title(e($title))
            ->body(implode(' · ', array_map(e(...), array_filter($lines, filled(...)))))
            ->icon('heroicon-o-chat-bubble-left-ellipsis')
            ->actions([
                Action::make('view')->label('Buka laporan')->url($url)->markAsRead(),
            ]);
    }

    /**
     * Judul laporan, atau awal keterangannya bila judul dikosongkan.
     */
    private function headline(ProblemReport $report): ?string
    {
        return filled($report->title)
            ? trim((string) $report->title)
            : Str::limit(trim((string) preg_replace('/\s+/u', ' ', (string) $report->description)), 80);
    }
}
