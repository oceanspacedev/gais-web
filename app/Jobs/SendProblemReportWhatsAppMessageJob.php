<?php

namespace App\Jobs;

use App\Enums\WaNotificationType;
use App\Models\WaNotificationLog;
use App\Services\WhatsAppGateway;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

/**
 * Satu pesan WhatsApp notifikasi laporan gangguan. Hasil akhirnya (terkirim,
 * atau gagal setelah semua percobaan) dicatat di wa_notification_logs supaya
 * terlihat di Pengaturan > Notifikasi WA.
 */
class SendProblemReportWhatsAppMessageJob implements ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(
        public int $problemReportId,
        public string $phoneNumber,
        public string $message,
    ) {
        $this->onQueue('notifications');
    }

    public function handle(WhatsAppGateway $gateway): void
    {
        if (! $gateway->send($this->phoneNumber, $this->message)) {
            throw new RuntimeException('WhatsApp gateway rejected the problem report notification.');
        }

        // Pesan sudah terkirim: gagal mencatat log tidak boleh memicu kirim ulang.
        rescue(fn () => $this->log(WaNotificationLog::STATUS_SUCCESS));
    }

    public function failed(?Throwable $exception): void
    {
        rescue(fn () => $this->log(WaNotificationLog::STATUS_FAILED));
    }

    private function log(string $status): void
    {
        WaNotificationLog::create([
            'notif_type' => WaNotificationType::ProblemReport,
            'reference_id' => $this->problemReportId,
            'phone' => $this->phoneNumber,
            'sent_date' => today(),
            'status' => $status,
            'message_preview' => mb_substr($this->message, 0, 500),
        ]);
    }
}
