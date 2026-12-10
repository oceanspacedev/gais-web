<?php

namespace App\Support;

use App\Models\ProblemReport;
use App\Models\User;

/**
 * Teks WhatsApp notifikasi laporan gangguan, dengan susunan yang sama seperti
 * pesan Helpdesk: kepala, judul, lokasi, isi, pengirim, tautan, penutup.
 */
final class ProblemReportWhatsAppMessage
{
    private const EXCERPT_LENGTH = 240;

    /**
     * Untuk PIC lokasi/cakupan: laporan baru yang perlu ditindaklanjuti.
     */
    public static function forPic(ProblemReport $report, string $url, ?User $recordedBy = null): string
    {
        $reporter = $report->user;
        $sender = implode(' · ', array_filter([
            trim((string) $reporter?->name),
            trim((string) $report->division?->name),
            trim((string) $report->businessEntity?->name),
        ]));
        $contact = self::waMe($reporter, (string) $report->code);

        return self::compose(
            '🎫 Laporan baru',
            $report,
            body: self::excerpt($report),
            meta: array_filter([
                $sender !== '' ? '👤 '.$sender : null,
                $contact !== null ? '💬 '.$contact : null,
                self::recordedBy($recordedBy),
            ]),
            url: $url,
        );
    }

    /**
     * Tanda terima untuk pelapor, berisi siapa PIC yang menanganinya.
     *
     * @param  list<string>  $picNames
     */
    public static function forReporter(ProblemReport $report, string $url, array $picNames, ?User $recordedBy = null): string
    {
        return self::compose(
            '✅ Laporan diterima',
            $report,
            meta: array_filter([
                $picNames !== [] ? '👥 PIC GA: '.implode(', ', $picNames) : null,
                self::recordedBy($recordedBy),
            ]),
            url: $url,
            footer: 'Tim GA akan menindaklanjuti. Status laporan bisa dipantau lewat tautan di atas.',
        );
    }

    /**
     * @param  array<int, string>  $meta
     */
    private static function compose(string $heading, ProblemReport $report, ?string $body = null, array $meta = [], ?string $url = null, ?string $footer = null): string
    {
        $location = trim((string) $report->category?->name);

        $blocks = [
            implode("\n", [
                '🛠️ *'.config('app.name').' · Lapor Gangguan*',
                $heading.' · *'.$report->code.'*',
            ]),
            implode("\n", array_filter([
                self::boldTitle($report->title),
                $location !== '' ? '📍 '.$location : null,
            ])),
            $body,
            implode("\n", $meta),
            filled($url) ? '🔗 '.$url : null,
            $footer,
        ];

        return implode("\n\n", array_filter($blocks, fn (?string $block): bool => filled($block)));
    }

    /**
     * Tanda bintang dibuang supaya judul tidak merusak cetak tebal WhatsApp.
     */
    private static function boldTitle(?string $title): ?string
    {
        $title = trim(str_replace('*', '', (string) $title));

        return $title === '' ? null : '*'.$title.'*';
    }

    /**
     * Keterangan satu baris; dilewati bila hanya mengulang judul.
     */
    private static function excerpt(ProblemReport $report): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $report->description));

        if ($text === '' || mb_strtolower($text) === mb_strtolower(trim((string) $report->title))) {
            return null;
        }

        return mb_strlen($text) <= self::EXCERPT_LENGTH
            ? $text
            : rtrim(mb_substr($text, 0, self::EXCERPT_LENGTH - 1)).'…';
    }

    private static function recordedBy(?User $recordedBy): ?string
    {
        return $recordedBy === null ? null : '📝 Dicatat oleh '.trim((string) $recordedBy->name);
    }

    /**
     * Tautan chat ke pelapor supaya PIC bisa langsung menghubunginya.
     */
    private static function waMe(?User $user, string $code): ?string
    {
        $phone = PhoneNumber::canonical($user?->whatsapp_number);

        return $phone === null ? null : 'https://wa.me/'.$phone.'?text='.rawurlencode('Terkait laporan '.$code);
    }
}
