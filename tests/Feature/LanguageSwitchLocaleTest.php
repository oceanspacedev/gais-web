<?php

namespace Tests\Feature;

use BezhanSalleh\LanguageSwitch\LanguageSwitch;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * filament-language-switch v5 mendahulukan bahasa browser daripada cookie dan APP_LOCALE.
 * GAIS tetap memakai pilihan terakhir pengguna, lalu bahasa aplikasi (lihat AppServiceProvider).
 */
class LanguageSwitchLocaleTest extends TestCase
{
    public function test_browser_language_does_not_override_the_app_locale(): void
    {
        config(['app.locale' => 'id']);
        $this->app->instance('request', Request::create('/admin', server: [
            'HTTP_ACCEPT_LANGUAGE' => 'en-US,en;q=0.9',
        ]));

        $this->assertSame('id', LanguageSwitch::make()->getPreferredLocale());
    }

    public function test_saved_language_choice_wins_over_the_browser_language(): void
    {
        config(['app.locale' => 'id']);
        $this->app->instance('request', Request::create('/admin', cookies: [
            LanguageSwitch::make()->getCookieName() => 'en',
        ], server: [
            'HTTP_ACCEPT_LANGUAGE' => 'id-ID,id;q=0.9',
        ]));

        $this->assertSame('en', LanguageSwitch::make()->getPreferredLocale());
    }
}
