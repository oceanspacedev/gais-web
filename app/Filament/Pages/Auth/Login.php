<?php

namespace App\Filament\Pages\Auth;

use App\Filament\Auth\Pages\EmailLogin;
use Apriansyahrs\MekayaTheme\Auth\MekayaLogin;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Login kata sandi panel (username atau email). "Ingat saya" dicentang default seperti login WhatsApp dan email, agar
 * pengguna tidak diminta masuk lagi setelah laptop dimatikan (sesi hanya berlaku SESSION_LIFETIME).
 */
class Login extends MekayaLogin
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('login')
                    ->label(__('Username or Email'))
                    ->required()
                    ->autocomplete(),
                $this->getPasswordFormComponent(),
                $this->getRememberFormComponent(),
            ]);
    }

    protected function getRememberFormComponent(): Component
    {
        return EmailLogin::rememberFormComponent();
    }

    protected function getCredentialsFromFormData(array $data): array
    {
        return [
            filter_var($data['login'], FILTER_VALIDATE_EMAIL) ? 'email' : 'username' => $data['login'],
            'password' => $data['password'],
        ];
    }

    protected function throwFailureValidationException(): never
    {
        throw ValidationException::withMessages([
            'data.login' => __('filament-panels::auth/pages/login.messages.failed'),
        ]);
    }
}
