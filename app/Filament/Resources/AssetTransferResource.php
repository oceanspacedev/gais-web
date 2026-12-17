<?php

namespace App\Filament\Resources;

use App\Access\ScopesVisibleRecords;
use App\Enums\AssetCondition;
use App\Enums\AssetTransferDocumentType;
use App\Filament\Resources\AssetTransferResource\Pages;
use App\Models\Asset;
use App\Models\AssetTransfer;
use App\Models\BusinessEntity;
use App\Models\JobTitle;
use App\Models\User;
use App\Support\RelationSearch;
use App\Support\StoredFile;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class AssetTransferResource extends Resource
{
    use ScopesVisibleRecords;

    protected static ?string $model = AssetTransfer::class;

    /**
     * Opsi select pemberi/penerima/aset yang dikirim ke browser per render.
     * Browser juga hanya menggambar 50 opsi; sisanya lewat pencarian server.
     */
    protected const OPTIONS_LIMIT = 50;

    public static function getModelLabel(): string
    {
        return __('Asset Transfer');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Asset Transfers');
    }

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static string|\UnitEnum|null $navigationGroup = 'Aset';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $form): Schema
    {
        $viewer = Auth::user();
        $mayUpdateCore = $viewer instanceof User && $viewer->can('updateCore', AssetTransfer::class);
        $viewerIsGeneralAffair = $viewer instanceof User && $viewer->isGeneralAffair();
        $viewerId = $viewerIsGeneralAffair ? $viewer->getKey() : null;
        $lockedOnEdit = fn (string $operation): bool => $operation === 'edit' && ! $mayUpdateCore;
        // BA yang menyentuh stok (Serah Terima, Pengembalian) hanya untuk staf GA
        // dan pemegang izin "Kelola BA Stok". Pihak GA pada BA staf GA adalah
        // akunnya sendiri; hanya pemegang izin itu yang boleh memilih staf GA lain. Dipaksa lagi di server oleh
        // CreateAssetTransfer::mutateFormDataBeforeCreate dan AssetTransfer.
        $mayHandleStock = $viewer instanceof User && $viewer->canCreateStockTransfers();
        $generalAffairSideLocked = $viewerIsGeneralAffair && ! $viewer->canManageStockTransfers();

        return $form
            ->schema([
                Grid::make()
                    ->schema([
                        Section::make('Informasi Transfer')
                            ->schema([
                                Select::make('document_type')
                                    ->label('Jenis Berita Acara')
                                    ->options(fn (string $operation): array => static::documentTypeOptions($operation !== 'create' || $mayHandleStock))
                                    ->required()
                                    ->live()
                                    ->native(false)
                                    ->default(match (true) {
                                        $viewerIsGeneralAffair => AssetTransferDocumentType::SerahTerima->value,
                                        ! $mayHandleStock => AssetTransferDocumentType::PengalihanBarang->value,
                                        default => null,
                                    })
                                    ->disabled($lockedOnEdit)
                                    ->helperText(fn (Get $get): ?string => static::documentType($get)?->description())
                                    ->afterStateUpdated(function ($state, Set $set) use ($viewerId): void {
                                        $type = AssetTransferDocumentType::tryFrom((string) $state);

                                        // Staf GA yang login otomatis menjadi pihak GA pada BA-nya.
                                        $set('from_user_id', $type?->dispatchesFromStock() ? $viewerId : null);
                                        $set('to_user_id', $type?->returnsToStock() ? $viewerId : null);
                                        $set('details', static::defaultDetails($type, $type?->dispatchesFromStock() ? $viewerId : null));
                                    }),
                                TextInput::make('letter_number')
                                    ->translateLabel()
                                    ->disabled($lockedOnEdit)
                                    ->extraInputAttributes(['readonly' => true]),
                                Select::make('business_entity_id')
                                    ->translateLabel()
                                    ->options(fn (?AssetTransfer $record): array => BusinessEntity::optionsFor($viewer, $record?->business_entity_id))
                                    ->in(fn (?AssetTransfer $record): array => array_keys(BusinessEntity::optionsFor($viewer, $record?->business_entity_id)))
                                    ->searchable()
                                    ->required()
                                    ->live()
                                    ->disabled($lockedOnEdit)
                                    ->afterStateUpdated(fn ($state, Set $set) => $set(
                                        'letter_number',
                                        AssetTransfer::generateLetterNumber(BusinessEntity::find($state), null)
                                    )),
                                Select::make('from_user_id')
                                    ->label(fn (Get $get): string => static::documentType($get)?->dispatchesFromStock()
                                        ? 'Staf GA yang Menyerahkan'
                                        : 'Dari Pemegang')
                                    ->required()
                                    ->live()
                                    ->searchable()
                                    ->disabled(fn (string $operation, Get $get): bool => $lockedOnEdit($operation)
                                        || ($generalAffairSideLocked && (bool) static::documentType($get)?->requiresGeneralAffairFrom()))
                                    ->default($viewerId)
                                    ->options(fn (Get $get): array => static::partyOptions(static::documentType($get), 'from', $get('to_user_id')))
                                    ->getSearchResultsUsing(fn (string $search, Get $get): array => static::partyOptions(static::documentType($get), 'from', $get('to_user_id'), $search))
                                    ->getOptionLabelUsing(fn ($value): ?string => static::userLabel($value))
                                    ->helperText(fn (Get $get): ?string => match (true) {
                                        ! static::documentType($get)?->dispatchesFromStock() => null,
                                        $generalAffairSideLocked => 'Terkunci ke akun Anda yang sedang login. Hanya pemegang izin Kelola BA Stok yang bisa memilih staf GA lain.',
                                        default => 'Hanya staf dengan role general_affair yang bisa mengeluarkan aset dari stok.',
                                    })
                                    ->afterStateUpdated(function ($state, Set $set, Get $get): void {
                                        if ($state && (int) $state === (int) $get('to_user_id')) {
                                            $set('to_user_id', null);
                                        }

                                        $set('details', static::defaultDetails(static::documentType($get), $state));
                                    }),
                                Select::make('to_user_id')
                                    ->label(fn (Get $get): string => static::documentType($get)?->returnsToStock()
                                        ? 'Staf GA yang Menerima'
                                        : 'Ke Penerima')
                                    ->required()
                                    ->live()
                                    ->searchable()
                                    ->disabled(fn (string $operation, Get $get): bool => $lockedOnEdit($operation)
                                        || ($generalAffairSideLocked && (bool) static::documentType($get)?->requiresGeneralAffairTo()))
                                    ->options(fn (Get $get): array => static::partyOptions(static::documentType($get), 'to', $get('from_user_id')))
                                    ->getSearchResultsUsing(fn (string $search, Get $get): array => static::partyOptions(static::documentType($get), 'to', $get('from_user_id'), $search))
                                    ->getOptionLabelUsing(fn ($value): ?string => static::userLabel($value))
                                    ->helperText(fn (Get $get): ?string => match (true) {
                                        ! static::documentType($get)?->returnsToStock() => null,
                                        $generalAffairSideLocked => 'Terkunci ke akun Anda yang sedang login. Hanya pemegang izin Kelola BA Stok yang bisa memilih staf GA lain.',
                                        default => 'Hanya staf dengan role general_affair yang bisa menerima aset kembali ke stok.',
                                    })
                                    ->createOptionForm([
                                        TextInput::make('name')
                                            ->translateLabel()
                                            ->required()
                                            ->maxLength(255),
                                        Select::make('business_entity_id')
                                            ->options(fn (): array => BusinessEntity::optionsFor($viewer))
                                            ->in(fn (): array => array_keys(BusinessEntity::optionsFor($viewer)))
                                            ->translateLabel()
                                            ->searchable(),
                                        Select::make('job_title_id')
                                            ->options(fn () => Cache::remember('job_title_options', 300, fn () => JobTitle::orderBy('title')->pluck('title', 'id')->toArray()))
                                            ->translateLabel()
                                            ->searchable(),
                                    ])
                                    ->createOptionUsing(function (array $data) {
                                        $user = User::create([
                                            'name' => $data['name'],
                                            'business_entity_id' => $data['business_entity_id'],
                                            'job_title_id' => $data['job_title_id'],
                                        ]);
                                        Cache::forget('user_options');

                                        return $user->id;
                                    }),
                                DatePicker::make('transfer_date')
                                    ->native(false)
                                    ->disabled($lockedOnEdit)
                                    ->required(),
                            ])
                            ->columnSpan(1),
                        FileUpload::make('document')
                            ->preserveFilenames()
                            ->directory('document')
                            ->getUploadedFileNameForStorageUsing(
                                fn (TemporaryUploadedFile $file): string => (string) Str::of($file->getClientOriginalName())
                                    ->prepend(mt_rand(100, 999).'-')
                            )
                            ->columnSpan(1)
                            ->hidden(fn (string $operation): bool => $operation === 'create'),
                    ])
                    ->columns(1)
                    ->columnSpan(1),
                Repeater::make('details')
                    ->relationship('details')
                    ->disabled($lockedOnEdit)
                    ->schema([
                        Select::make('asset_id')
                            ->live()
                            ->required()
                            ->translateLabel()
                            ->searchable()
                            ->disabled($lockedOnEdit)
                            // Opsi sama untuk setiap baris (semua aset terpilih dikecualikan), jadi dihitung sekali.
                            ->options(fn (Get $get): array => static::memoizedAssetOptions(
                                static::documentType($get, '../../document_type'),
                                $get('../../from_user_id'),
                                collect($get('../../details'))->pluck('asset_id')->filter()->values()->all(),
                            ))
                            ->getSearchResultsUsing(fn (string $search, Get $get): array => static::assetOptions(
                                static::documentType($get, '../../document_type'),
                                $get('../../from_user_id'),
                                collect($get('../../details'))->pluck('asset_id')->filter()->all(),
                                $search,
                            ))
                            ->getOptionLabelUsing(fn ($value, Get $get): ?string => static::assetNames(
                                collect($get('../../details'))->pluck('asset_id')->filter()->values()->all(),
                            )[$value] ?? Asset::find($value)?->optionLabel()),
                        TextInput::make('equipment')
                            ->translateLabel()
                            ->disabled($lockedOnEdit),
                    ])
                    ->translateLabel()
                    ->required()
                    ->hidden(fn (Get $get): bool => ! static::documentType($get) || ! $get('from_user_id'))
                    ->columns(2)
                    ->columnSpan(2),
            ])->columns(3);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('businessEntity.name')
                    ->translateLabel()
                    ->badge()
                    ->color(fn ($record) => $record->businessEntity?->color)
                    ->getStateUsing(fn ($record) => $record->businessEntity?->name)
                    ->toggleable(),
                TextColumn::make('document_type')
                    ->label('Jenis BA')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state instanceof AssetTransferDocumentType ? $state->label() : 'Status Transfer Tidak Valid')
                    ->color(fn ($state): string => $state instanceof AssetTransferDocumentType ? $state->color() : 'gray')
                    ->placeholder('Status Transfer Tidak Valid')
                    ->toggleable(),
                TextColumn::make('letter_number')
                    ->translateLabel()
                    ->badge()
                    ->toggleable(),
                TextColumn::make('fromUser.name')
                    ->translateLabel()
                    ->badge()
                    ->color('danger')
                    ->searchable(query: RelationSearch::on('fromUser', 'name'))
                    ->toggleable(),
                TextColumn::make('toUser.name')
                    ->translateLabel()
                    ->badge()
                    ->color('success')
                    ->searchable(query: RelationSearch::on('toUser', 'name'))
                    ->toggleable(),
                TextColumn::make('transfer_date')->translateLabel()->date()->toggleable(),
                TextColumn::make('document')
                    ->url(fn ($record) => $record && $record->document ? StoredFile::url($record->document) : null, true)
                    ->openUrlInNewTab()
                    ->translateLabel()
                    ->getStateUsing(fn ($record) => $record && $record->document ? 'Dokumen' : '-')
                    ->icon('heroicon-o-document-text')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                TrashedFilter::make(),
                SelectFilter::make('businessEntity')
                    ->relationship('businessEntity', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->withoutTrashed())
                    ->translateLabel()
                    ->multiple()
                    ->searchable()
                    ->preload(),
                Filter::make('transfer_date')
                    ->label('Periode Transfer')
                    ->form([
                        DatePicker::make('from')
                            ->label('Dari Tanggal')
                            ->native(false),
                        DatePicker::make('until')
                            ->label('Sampai Tanggal')
                            ->native(false),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['from'] ?? null,
                                fn (Builder $query, $date): Builder => $query->whereDate('transfer_date', '>=', $date),
                            )
                            ->when(
                                $data['until'] ?? null,
                                fn (Builder $query, $date): Builder => $query->whereDate('transfer_date', '<=', $date),
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if ($data['from'] ?? null) {
                            $indicators[] = Indicator::make('Dari: '.Carbon::parse($data['from'])->format('d M Y'))
                                ->removeField('from');
                        }

                        if ($data['until'] ?? null) {
                            $indicators[] = Indicator::make('Sampai: '.Carbon::parse($data['until'])->format('d M Y'))
                                ->removeField('until');
                        }

                        return $indicators;
                    }),
                SelectFilter::make('document_type')
                    ->label('Jenis BA')
                    ->options(AssetTransferDocumentType::options()),
                SelectFilter::make('fromUser')
                    ->relationship('fromUser', 'name')
                    ->label('Dari Pengguna')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('toUser')
                    ->relationship('toUser', 'name')
                    ->label('Ke Pengguna')
                    ->searchable()
                    ->preload(),
            ])
            ->persistFiltersInSession()
            ->persistSearchInSession()
            ->persistSortInSession()
            ->columnToggleFormColumns(2)
            ->recordActions([
                RestoreAction::make(),
                Action::make('download')
                    ->label('Template')
                    ->url(fn (AssetTransfer $record): string => route('asset-transfer.download', $record))
                    ->visible(fn (AssetTransfer $record): bool => $record->document === null)
                    ->color('success'),
                Action::make('clear_document')
                    ->label('Kosongkan Dokumen')
                    ->icon('heroicon-o-trash')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Kosongkan Dokumen')
                    ->modalDescription('Apakah Anda yakin ingin mengosongkan dokumen ini?')
                    ->modalSubmitActionLabel('Ya, kosongkan')
                    ->visible(fn (AssetTransfer $record): bool => $record->document !== null)
                    ->action(function (AssetTransfer $record) {
                        if ($record->document) {
                            Storage::disk('public')->delete($record->document);
                            $record->update(['document' => null]);
                            Notification::make()
                                ->title('Dokumen berhasil dikosongkan')
                                ->success()
                                ->send();
                        }
                    }),
                ViewAction::make(),
                EditAction::make(),
                DeleteAction::make(),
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
            'index' => Pages\ListAssetTransfers::route('/'),
            'create' => Pages\CreateAssetTransfer::route('/create'),
            'edit' => Pages\EditAssetTransfer::route('/{record}/edit'),
            'view' => Pages\ViewAssetTransfer::route('/{record}'),
        ];
    }

    public static function infolist(Schema $infolist): Schema
    {
        // Satu kolom selebar layar: isinya sedikit, jadi kolom samping hanya menyisakan ruang kosong.
        return $infolist
            ->columns(1)
            ->schema([
                Section::make('Informasi Berita Acara')
                    ->icon('heroicon-o-document-text')
                    ->schema([
                        Grid::make(['default' => 2, 'lg' => 3])->schema([
                            TextEntry::make('status')
                                ->label('Jenis Berita Acara')
                                ->badge()
                                ->colors(AssetTransferDocumentType::colors())
                                ->columnSpan(['default' => 2, 'lg' => 1]),
                            TextEntry::make('transfer_date')
                                ->label('Tanggal Transfer')
                                ->date('d M Y')
                                ->weight(FontWeight::SemiBold),
                            TextEntry::make('businessEntity.name')
                                ->label('Entitas Bisnis')
                                ->placeholder('-'),
                            TextEntry::make('fromUser.name')
                                ->label('Dari')
                                ->icon('heroicon-o-arrow-up-right')
                                ->weight(FontWeight::SemiBold)
                                ->helperText(fn (AssetTransfer $record): ?string => $record->fromUser?->jobTitle?->name)
                                ->placeholder('-'),
                            TextEntry::make('toUser.name')
                                ->label('Kepada')
                                ->icon('heroicon-o-arrow-down-left')
                                ->iconColor('success')
                                ->weight(FontWeight::SemiBold)
                                ->helperText(fn (AssetTransfer $record): ?string => $record->toUser?->jobTitle?->name)
                                ->placeholder('-'),
                            TextEntry::make('document')
                                ->label('BA Bertanda Tangan')
                                ->state(fn (AssetTransfer $record): string => $record->document ? 'Unduh Dokumen' : 'Belum diunggah')
                                ->url(fn (AssetTransfer $record): ?string => $record->document ? StoredFile::url($record->document) : null, true)
                                ->icon(fn (AssetTransfer $record): ?string => $record->document ? 'heroicon-o-arrow-down-tray' : null)
                                ->color(fn (AssetTransfer $record): string => $record->document ? 'primary' : 'gray'),
                        ]),
                    ]),

                Section::make('Aset yang Ditransfer')
                    ->icon('heroicon-o-cube')
                    ->description(fn (AssetTransfer $record): string => $record->details->count().' aset')
                    ->schema([
                        RepeatableEntry::make('details')
                            ->hiddenLabel()
                            ->table([
                                TableColumn::make('Nama Aset'),
                                TableColumn::make('Keterangan Peralatan'),
                            ])
                            ->schema([
                                // Label dipakai saat tabel jadi kartu di layar sempit.
                                TextEntry::make('asset.name')
                                    ->label('Nama Aset')
                                    ->weight(FontWeight::SemiBold)
                                    ->placeholder('(aset dihapus)')
                                    ->url(fn ($record): ?string => $record->asset ? AssetResource::getUrl('view', ['record' => $record->asset]) : null),
                                TextEntry::make('equipment')
                                    ->label('Keterangan Peralatan')
                                    ->placeholder('-'),
                            ]),
                    ]),
            ]);
    }

    /**
     * Staf GA dan pemegang izin "Kelola BA Stok" boleh membuat BA
     * yang menyentuh stok (Serah Terima, Pengembalian); yang lain hanya
     * Pengalihan antar pemegang.
     */
    public static function viewerMayHandleStock(): bool
    {
        $viewer = Auth::user();

        return $viewer instanceof User && $viewer->canCreateStockTransfers();
    }

    /**
     * @return array<string, string>
     */
    protected static function documentTypeOptions(bool $mayHandleStock): array
    {
        $options = AssetTransferDocumentType::options();

        if ($mayHandleStock) {
            return $options;
        }

        $pengalihan = AssetTransferDocumentType::PengalihanBarang->value;

        return [$pengalihan => $options[$pengalihan]];
    }

    protected static function documentType(Get $get, string $path = 'document_type'): ?AssetTransferDocumentType
    {
        $state = $get($path);

        if ($state instanceof AssetTransferDocumentType) {
            return $state;
        }

        return AssetTransferDocumentType::tryFrom((string) $state);
    }

    /**
     * Calon pemberi atau penerima untuk jenis BA yang dipilih. Sisi yang
     * mewakili stok dibatasi ke staf general_affair. Opsi ini dievaluasi ulang
     * setiap render form, jadi dibatasi; user lain dicari lewat pencarian.
     *
     * @return array<int, string>
     */
    protected static function partyOptions(?AssetTransferDocumentType $type, string $side, mixed $excludeUserId = null, ?string $search = null): array
    {
        if (! $type) {
            return [];
        }

        $requiresGeneralAffair = $side === 'from'
            ? $type->requiresGeneralAffairFrom()
            : $type->requiresGeneralAffairTo();

        return User::query()
            ->whereDoesntHave('roles', fn (Builder $roles) => $roles->where('name', User::superAdminRoleName()))
            ->when($requiresGeneralAffair, fn (Builder $query) => $query->generalAffair())
            ->when(filled($excludeUserId), fn (Builder $query) => $query->whereKeyNot($excludeUserId))
            ->when(filled($search), fn (Builder $query) => $query->where('name', 'like', "%{$search}%"))
            ->with('jobTitle')
            ->orderBy('name')
            ->limit(static::OPTIONS_LIMIT)
            ->get()
            ->mapWithKeys(fn (User $user): array => [$user->id => static::formatUserLabel($user)])
            ->all();
    }

    protected static function userLabel(mixed $userId): ?string
    {
        $user = User::with('jobTitle')->find($userId);

        return $user ? static::formatUserLabel($user) : null;
    }

    protected static function formatUserLabel(User $user): string
    {
        return $user->name.' - '.($user->jobTitle?->title ?? 'N/A');
    }

    /**
     * Baris detail awal: BA Serah Terima mulai dari satu baris kosong (aset
     * dipilih dari stok), BA lain memuat semua aset yang dipegang pemberi.
     *
     * @return list<array{asset_id: int|null, equipment: null}>
     */
    protected static function defaultDetails(?AssetTransferDocumentType $type, mixed $fromUserId): array
    {
        if (! $type) {
            return [];
        }

        if ($type->dispatchesFromStock()) {
            return [['asset_id' => null, 'equipment' => null]];
        }

        if (! $fromUserId) {
            return [];
        }

        return static::assetQuery($type, $fromUserId)
            ->orderBy('name')
            ->get()
            ->map(fn (Asset $asset): array => ['asset_id' => $asset->id, 'equipment' => null])
            ->all();
    }

    /**
     * Aset yang boleh masuk BA: stok (Tersedia, tanpa pemegang) untuk Serah
     * Terima, aset yang dipegang pemberi untuk BA lainnya; selalu dibatasi ke
     * aset yang bisa diakses pengguna yang login.
     */
    protected static function assetQuery(AssetTransferDocumentType $type, mixed $fromUserId): Builder
    {
        $viewer = Auth::user();
        $query = AssetResource::scopeToViewer(Asset::query(), $viewer);

        if ($type->dispatchesFromStock()) {
            return $query
                ->where('condition_status', AssetCondition::Available->value)
                ->whereNull('recipient_id');
        }

        return $query
            ->where('recipient_id', $fromUserId)
            ->whereIn('condition_status', AssetCondition::transferableValues());
    }

    /**
     * Opsi aset per baris detail, dievaluasi ulang setiap render form; hasilnya
     * sama untuk semua baris, jadi diingat selama request.
     *
     * @param  list<int|string>  $selectedAssetIds
     * @return array<int, string>
     */
    protected static function memoizedAssetOptions(?AssetTransferDocumentType $type, mixed $fromUserId, array $selectedAssetIds): array
    {
        return once(fn (): array => static::assetOptions($type, $fromUserId, $selectedAssetIds));
    }

    /**
     * Label aset yang sudah dipilih di repeater, sekali query untuk semua baris.
     *
     * @param  list<int|string>  $assetIds
     * @return array<int, string>
     */
    protected static function assetNames(array $assetIds): array
    {
        return once(fn (): array => Asset::query()
            ->with(['attributes.customAttribute', 'businessEntity:id,name'])
            ->whereKey($assetIds)
            ->get()
            ->mapWithKeys(fn (Asset $asset): array => [$asset->getKey() => $asset->optionLabel()])
            ->all());
    }

    /**
     * Dibatasi supaya stok yang besar tidak dikirim utuh ke browser; aset lain
     * dicari lewat nama, merek, lokasi, atau atribut kustom (Asset::scopeWhereSearch).
     *
     * @param  list<int|string>  $selectedAssetIds
     * @return array<int, string>
     */
    protected static function assetOptions(?AssetTransferDocumentType $type, mixed $fromUserId, array $selectedAssetIds, ?string $search = null): array
    {
        if (! $type || (! $type->dispatchesFromStock() && ! $fromUserId)) {
            return [];
        }

        return Asset::searchOptions(
            static::assetQuery($type, $fromUserId)
                ->when($selectedAssetIds !== [], fn (Builder $query) => $query->whereNotIn('assets.id', $selectedAssetIds)),
            $search,
            static::OPTIONS_LIMIT,
        );
    }
}
