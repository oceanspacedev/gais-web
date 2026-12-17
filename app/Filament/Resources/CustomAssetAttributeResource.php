<?php

namespace App\Filament\Resources;

use App\Access\ScopesVisibleRecords;
use App\Filament\Resources\CustomAssetAttributeResource\Pages;
use App\Models\Category;
use App\Models\CustomAssetAttribute;
use App\Models\User;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;

class CustomAssetAttributeResource extends Resource
{
    use ScopesVisibleRecords;

    protected static ?string $model = CustomAssetAttribute::class;

    public static function getModelLabel(): string
    {
        return __('Custom Asset Attribute');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Custom Asset Attributes');
    }

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static string|\UnitEnum|null $navigationGroup = 'Master Aset';

    protected static ?int $navigationSort = 4;

    public static function getCategoryOptions()
    {
        $categories = Category::with('children')->get();

        $options = [];
        foreach ($categories as $category) {
            if ($category->children->isNotEmpty()) {
                $subcategories = $category->children->pluck('name', 'id')->toArray();
                $options[$category->name] = $subcategories;
            }
        }

        return $options;
    }

    public static function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Grid::make([
                    'default' => 1,
                    'lg' => 3,
                ])
                    ->schema([
                        Group::make()
                            ->schema([
                                Section::make('Informasi Dasar')
                                    ->schema([
                                        Forms\Components\TextInput::make('name')
                                            ->label('Nama Atribut')
                                            ->placeholder('Masukkan nama atribut')
                                            ->required()
                                            ->maxLength(255),

                                        Forms\Components\Select::make('type')
                                            ->label('Tipe Input')
                                            ->required()
                                            ->options(CustomAssetAttribute::typeOptions())
                                            ->searchable()
                                            ->placeholder('Pilih tipe input')
                                            ->live(),
                                    ])
                                    ->columns(2),

                                Section::make('Pengaturan Notifikasi')
                                    ->schema([
                                        Forms\Components\Toggle::make('is_notifiable')
                                            ->label('Aktifkan Pengingat')
                                            ->inline(false)
                                            ->default(false)
                                            ->helperText('Kirim pengingat harian saat dokumen atau tanggal atribut masuk masa pembaruan.')
                                            ->live(),

                                        Forms\Components\Select::make('notification_type')
                                            ->label('Pola Pengingat')
                                            ->options([
                                                'relative_date' => 'Harian sebelum tanggal berlaku habis',
                                                'fixed_date' => 'Tanggal tetap',
                                            ])
                                            ->default('relative_date')
                                            ->placeholder('Pilih pola pengingat')
                                            ->helperText('Untuk dokumen masa berlaku, gunakan pola harian sebelum tanggal berlaku habis.')
                                            ->required()
                                            ->live()
                                            ->visible(fn (callable $get) => $get('is_notifiable')), // Pastikan ini live agar perubahan langsung mempengaruhi elemen lainnya

                                        // Pengaturan yang akan tampil jika 'relative_date' dipilih
                                        Forms\Components\TextInput::make('notification_offset')
                                            ->label('Mulai Pengingat H-')
                                            ->placeholder('Contoh: 30, 14, 7')
                                            ->numeric()
                                            ->minValue(0)
                                            ->helperText('Notifikasi muncul setiap hari mulai H-ini sampai tanggal/lampiran diperbarui.')
                                            ->visible(fn (callable $get) => $get('notification_type') === 'relative_date'),

                                        // Pengaturan yang akan tampil jika 'fixed_date' dipilih
                                        Forms\Components\DatePicker::make('fixed_notification_date')
                                            ->label('Tanggal Notifikasi Tetap')
                                            ->placeholder('Pilih tanggal tetap untuk notifikasi')
                                            ->visible(fn (callable $get) => $get('notification_type') === 'fixed_date'),

                                        Forms\Components\CheckboxList::make('notification_channels')
                                            ->label('Kirim Lewat')
                                            ->options(CustomAssetAttribute::notificationChannelOptions())
                                            ->default([CustomAssetAttribute::CHANNEL_WHATSAPP])
                                            ->columns(2)
                                            ->helperText('Pilih satu atau lebih channel. Email dan WhatsApp memakai kontak dari user penerima.')
                                            ->visible(fn (callable $get) => $get('is_notifiable')),

                                        Forms\Components\Select::make('notification_recipient_user_ids')
                                            ->label('Penerima Internal')
                                            ->options(fn () => User::orderBy('name')->pluck('name', 'id'))
                                            ->multiple()
                                            ->searchable()
                                            ->preload()
                                            ->placeholder('Pilih orang penerima pengingat')
                                            ->helperText('Email dikirim ke email user. WhatsApp dikirim ke Nomor WhatsApp pada data user.')
                                            ->visible(fn (callable $get) => $get('is_notifiable'))
                                            ->columnSpanFull(),
                                    ])
                                    ->visible(fn (callable $get) => in_array($get('type'), [
                                        CustomAssetAttribute::TYPE_DATE,
                                        CustomAssetAttribute::TYPE_DOCUMENT_EXPIRY,
                                    ], true))
                                    ->columns([
                                        'default' => 1,
                                        'md' => 2,
                                    ])
                                    ->collapsed(false), // Section ini tetap terbuka
                            ])
                            ->columnSpan([
                                'default' => 1,
                                'lg' => 2,
                            ]),

                        Section::make('Status Atribut')
                            ->schema([
                                Forms\Components\Toggle::make('required')
                                    ->label('Wajib Diisi')
                                    ->inline(false)
                                    ->default(false),

                                Forms\Components\Toggle::make('is_active')
                                    ->label('Aktif')
                                    ->inline(false)
                                    ->default(true),

                                Forms\Components\Select::make('category_id')
                                    ->label('Kategori')
                                    ->options(self::getCategoryOptions())
                                    ->multiple()
                                    ->searchable()
                                    ->placeholder('Pilih kategori yang relevan')
                                    ->afterStateHydrated(function ($state, callable $set) {
                                        if ($state) {
                                            $set('category_id', array_map('intval', $state)); // Konversi ke integer saat dihydrate
                                        }
                                    }),

                            ])
                            ->columns(1)
                            ->columnSpan([
                                'default' => 1,
                                'lg' => 1,
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->description(fn (CustomAssetAttribute $record): ?string => $record->isIdentity() ? 'Identitas aset (dipakai pencarian, export, rekonsiliasi; tidak bisa dihapus)' : null)
                    ->searchable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('type')
                    ->searchable()
                    ->toggleable(),
                Tables\Columns\IconColumn::make('required')
                    ->boolean()
                    ->toggleable(),
                Tables\Columns\IconColumn::make('is_active')
                    ->boolean()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('category_id')
                    ->label('Kategori')
                    ->badge()
                    ->color('primary')
                    ->formatStateUsing(function ($state) {
                        $categories = Category::whereIn('id', is_array($state) ? $state : [$state])->pluck('name')->toArray();

                        return implode(', ', $categories);
                    })
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\IconColumn::make('is_notifiable')
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('notification_type')
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('notification_channels')
                    ->label('Channel')
                    ->formatStateUsing(fn (CustomAssetAttribute $record): string => collect($record->notificationChannels())
                        ->map(fn (string $channel): string => CustomAssetAttribute::notificationChannelOptions()[$channel] ?? $channel)
                        ->implode(', '))
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('notification_offset')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('fixed_notification_date')
                    ->date()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\TrashedFilter::make(),
                Tables\Filters\SelectFilter::make('type')
                    ->label('Tipe Input')
                    ->options(CustomAssetAttribute::typeOptions()),
                Tables\Filters\TernaryFilter::make('required')
                    ->label('Wajib Diisi'),
                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('Aktif'),
                Tables\Filters\TernaryFilter::make('is_notifiable')
                    ->label('Notifikasi'),
            ])
            ->persistFiltersInSession()
            ->persistSearchInSession()
            ->persistSortInSession()
            ->columnToggleFormColumns(2)
            ->recordActions([
                RestoreAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    RestoreBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCustomAssetAttributes::route('/'),
            'create' => Pages\CreateCustomAssetAttribute::route('/create'),
            'edit' => Pages\EditCustomAssetAttribute::route('/{record}/edit'),
        ];
    }
}
