<?php

namespace App\Filament\Pages;

use App\Support\UserGuide;
use Filament\Pages\Page;

/**
 * Panduan cara pakai GAIS per menu: video tiap menu (dicari lewat kotak cari), langkah yang bisa diklik untuk lompat
 * ke bagian video, aturan penting, tips, dan masalah umum. Isinya dari App\Support\UserGuide.
 * Terbuka untuk semua user yang sudah login ke panel, tanpa permission khusus.
 */
class Guide extends Page
{
    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-book-open';

    protected static ?int $navigationSort = 100;

    protected static ?string $navigationLabel = 'Panduan';

    protected static ?string $title = 'Panduan GAIS';

    protected static ?string $slug = 'panduan';

    protected string $view = 'filament.pages.guide';

    public static function canAccess(): bool
    {
        return auth()->check();
    }

    public function getSubheading(): ?string
    {
        return 'Pilih menu di kotak cari untuk melihat video cara pakainya.';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'groups' => UserGuide::GROUPS,
            'menus' => UserGuide::menus(),
            'faq' => UserGuide::faq(),
            'defaultMenu' => UserGuide::DEFAULT_MENU,
            'technicalDocsUrl' => TechnicalDocs::canAccess() ? TechnicalDocs::getUrl() : null,
        ];
    }
}
