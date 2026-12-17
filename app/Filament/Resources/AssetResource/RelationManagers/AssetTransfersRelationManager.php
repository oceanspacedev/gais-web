<?php

namespace App\Filament\Resources\AssetResource\RelationManagers;

use App\Enums\AssetTransferDocumentType;
use App\Models\AssetTransfer;
use App\Support\StoredFile;
use Asmit\ResizedColumn\HasResizableColumn;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class AssetTransfersRelationManager extends RelationManager
{
    use HasResizableColumn;

    protected static string $relationship = 'assetTransferDetails';

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('assetTransfer.letter_number'),
                TextInput::make('assetTransfer.fromUser.name'),
                TextInput::make('assetTransfer.toUser.name'),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('letter_number')
            ->modifyQueryUsing(fn ($query) => $query->whereHas('assetTransfer', fn ($transfer) => $transfer->withoutTrashed()))
            ->columns([
                TextColumn::make('assetTransfer.letter_number')
                    ->translateLabel()
                    ->badge(),
                TextColumn::make('assetTransfer.fromUser.name')
                    ->translateLabel()
                    ->badge()
                    ->color('danger'),
                TextColumn::make('assetTransfer.toUser.name')
                    ->translateLabel()
                    ->badge()
                    ->color('success'),
                TextColumn::make('status')
                    ->badge()
                    ->colors(AssetTransferDocumentType::colors())
                    ->getStateUsing(function ($record) {
                        return $record->assetTransfer->status;
                    }),
                TextColumn::make('assetTransfer.document')
                    ->url(fn ($record) => $record && $record->assetTransfer && $record->assetTransfer->document ? StoredFile::url($record->assetTransfer->document) : null, true) // Membuat kolom URL untuk unduh
                    ->openUrlInNewTab()
                    ->translateLabel()
                    ->getStateUsing(fn ($record) => $record->assetTransfer && $record->assetTransfer->document ? 'Dokumen' : '-')
                    ->icon('heroicon-o-document-text'),
                TextColumn::make('assetTransfer.created_at')
                    ->date()
                    ->label(__('Created at')),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                //
            ])
            ->headerActions([
                Action::make('createAssetTransfer')
                    ->label('Transfer Asset') // Label tombol yang akan tampil di header
                    ->url(route('filament.admin.resources.asset-transfers.create')) // URL ke halaman create
                    ->icon('heroicon-o-plus') // Ikon untuk tombol
                    ->color('success'),
            ])
            ->recordActions([
                Action::make('removeTransferDetail')
                    ->label('Hapus')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(fn (): bool => auth()->user()?->can('deleteDetail', AssetTransfer::class) ?? false)
                    ->requiresConfirmation()
                    ->modalHeading('Hapus Riwayat Transfer')
                    ->modalDescription('Apakah Anda yakin ingin menghapus riwayat transfer ini dari aset? Hanya link ke aset ini yang dihapus, data transfer utama tidak terpengaruh.')
                    ->modalSubmitActionLabel('Ya, Hapus')
                    ->action(fn ($record) => $record->delete()),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
