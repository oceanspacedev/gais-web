<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Concerns\SyncsWhatsappLogin;
use App\Models\User;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use STS\FilamentImpersonate\Actions\Impersonate;

class EditUser extends EditRecord
{
    use SyncsWhatsappLogin;

    protected static string $resource = UserResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return $this->syncWhatsappLoginCredential($data);
    }

    protected function getHeaderActions(): array
    {
        return [
            Impersonate::make()
                ->record($this->getRecord())
                ->requiresConfirmation()
                ->modalHeading(fn (User $record): string => __('filament-impersonate::action.modal_heading', ['name' => filament()->getUserName($record)]))
                ->modalDescription(__('filament-impersonate::action.modal_description'))
                ->modalSubmitActionLabel(__('filament-impersonate::action.modal_submit'))
                ->redirectTo(fn (): string => filament()->getUrl())
                ->backTo(fn (): string => UserResource::getUrl('index')),
            Actions\DeleteAction::make(),
        ];
    }
}
