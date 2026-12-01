<?php

namespace App\Filament\Resources;

use App\Access\ScopesVisibleRecords;
use App\Enums\AssetCondition;
use App\Enums\NbhStatus;
use App\Filament\Resources\AssetResource\Pages;
use App\Filament\Resources\AssetResource\RelationManagers\AssetServicesRelationManager;
use App\Filament\Resources\AssetResource\RelationManagers\AssetTransfersRelationManager;
use App\Filament\Resources\AssetResource\RelationManagers\QrScansRelationManager;
use App\Models\Asset;
use App\Models\AssetAttribute;
use App\Models\AssetLocation;
use App\Models\AssetQrLabelHistory;
use App\Models\Brand;
use App\Models\BusinessEntity;
use App\Models\Category;
use App\Models\CustomAssetAttribute;
use App\Models\User;
use App\Services\AssetQrLabelHistoryService;
use App\Services\AssetQrService;
use App\Support\RelationSearch;
use App\Support\StoredFile;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class AssetResource extends Resource
{
    use ScopesVisibleRecords;

    protected static ?string $model = Asset::class;

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-archive-box';

    protected static string|\UnitEnum|null $navigationGroup = 'Aset';

    protected static ?int $navigationSort = 1;

    public static function getCategoryOptions(): array
    {
        return Cache::remember('asset_category_options', 300, function () {
            $categories = Category::whereNull('parent_id')
                ->with('children:id,name,parent_id')
                ->get(['id', 'name']);

            $options = [];
            foreach ($categories as $category) {
                if ($category->children->isNotEmpty()) {
                    $options[$category->name] = $category->children->pluck('name', 'id')->toArray();
                }
            }

            return $options;
        });
    }

    // Fungsi helper untuk mendapatkan tipe atribut
    public function getCustomAttributeType($customAttributeId)
    {
        $customAttribute = CustomAssetAttribute::find($customAttributeId);

        return $customAttribute ? $customAttribute->type : null;
    }

    /**
     * Calon pemegang aset: user di badan usaha yang bisa diakses viewer, plus
     * pemegang saat ini supaya nilainya tetap tampil.
     *
     * @return array<int, string>
     */
    protected static function recipientOptions(?Asset $record): array
    {
        $viewer = auth()->user();

        if ($viewer instanceof User && $viewer->hasUnrestrictedBusinessEntityAccess()) {
            return Cache::remember('user_options', 300, fn () => User::orderBy('name')->pluck('name', 'id'))->all();
        }

        return User::query()
            ->where(fn (Builder $query): Builder => $viewer instanceof User
                ? $viewer->limitToAccessibleBusinessEntities($query, 'users.business_entity_id')
                : $query->whereRaw('1 = 0'))
            ->when($record?->recipient_id, fn (Builder $query, $recipientId): Builder => $query->orWhere('users.id', $recipientId))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    protected static function shouldShowSaleAuditFields(callable $get): bool
    {
        return $get('condition_status') === AssetCondition::Sold->value
            || filled($get('sold_at'))
            || filled($get('sold_to'))
            || filled($get('sold_price'))
            || filled($get('sale_document_path'))
            || filled($get('sale_notes'));
    }

    protected static function hasSaleAuditRecord(Asset $record): bool
    {
        return filled($record->sold_at)
            || filled($record->sold_to)
            || filled($record->sold_price)
            || filled($record->sale_document_path)
            || filled($record->sale_notes);
    }

    protected static function resolveDocumentUrl(?string $path): ?string
    {
        if (! filled($path)) {
            return null;
        }

        if (filter_var($path, FILTER_VALIDATE_URL)) {
            return $path;
        }

        return StoredFile::url($path);
    }

    /**
     * Definisi atribut kustom per id. Closure visible/required tiap item repeater
     * menanyakannya puluhan kali per render, jadi tabel kecil ini dimuat sekali per request.
     */
    protected static function findCustomAttribute($customAttributeId): ?CustomAssetAttribute
    {
        if (! filled($customAttributeId) || ! is_numeric($customAttributeId)) {
            return null;
        }

        // Definisi di Sampah tetap dikenali untuk nilai yang sudah tersimpan, supaya tidak tertimpa saat aset disimpan.
        return self::customAttributeDefinitions()->get((int) $customAttributeId)
            ?? CustomAssetAttribute::withTrashed()->find((int) $customAttributeId);
    }

    /**
     * Atribut aktif untuk kategori aset: yang memuat salah satu kategorinya atau
     * berlaku untuk semua kategori (category_id kosong).
     *
     * @param  list<int|string>  $categoryIds
     * @return array<int, string>
     */
    protected static function attributeOptionsForCategories(array $categoryIds): array
    {
        $categoryIds = array_map('intval', $categoryIds);

        return self::customAttributeDefinitions()
            ->filter(fn (CustomAssetAttribute $attribute): bool => $attribute->is_active
                && is_array($attribute->category_id)
                && ($attribute->category_id === [] || array_intersect(array_map('intval', $attribute->category_id), $categoryIds) !== []))
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @return Collection<int, CustomAssetAttribute>
     */
    private static function customAttributeDefinitions(): Collection
    {
        return once(fn (): Collection => CustomAssetAttribute::query()->get()->keyBy('id'));
    }

    protected static function customAttributeType($customAttributeId): ?string
    {
        return self::findCustomAttribute($customAttributeId)?->type;
    }

    protected static function attributeUsesType($customAttributeId, string $type): bool
    {
        return self::customAttributeType($customAttributeId) === $type;
    }

    protected static function customAttributeIsRequired($customAttributeId): bool
    {
        return (bool) self::findCustomAttribute($customAttributeId)?->required;
    }

    protected static function prepareAttributeRelationshipData(array $data, ?AssetAttribute $existing = null): array
    {
        $customAttribute = self::findCustomAttribute($data['custom_attribute_id'] ?? null);

        if ($customAttribute?->type === CustomAssetAttribute::TYPE_DOCUMENT_EXPIRY) {
            $documentPath = $data['document_file_path'] ?? null;

            if (is_array($documentPath)) {
                $documentPath = reset($documentPath) ?: null;
            }

            $previous = $existing && (int) $existing->custom_attribute_id === (int) $customAttribute->id
                ? $existing->documentPayload()
                : [];

            // FileUpload membuang path yang berkasnya tidak terbaca di disk saat form dibuka,
            // jadi lampiran kosong di sini belum tentu dihapus pengguna. Jangan sampai hilang.
            $documentPath = $documentPath ?: ($previous['document_path'] ?? null);

            $value = [
                'expires_at' => $data['document_expires_at'] ?? null,
                'document_number' => $data['document_number'] ?? null,
                'document_path' => $documentPath,
                'notes' => $data['document_notes'] ?? null,
            ];

            // Simpan aset biasa (mis. ganti lokasi) bukan pembaruan dokumen: tanggal
            // pembaruan hanya maju kalau isi dokumennya memang berubah.
            $unchanged = $previous !== []
                && ($previous['expires_at'] ?? null) === $value['expires_at']
                && ($previous['document_number'] ?? null) === $value['document_number']
                && ($previous['document_path'] ?? null) === $value['document_path'];

            if ($unchanged && filled($previous['renewed_at'] ?? null)) {
                $value['renewed_at'] = $previous['renewed_at'];
            }

            $data['attribute_value'] = AssetAttribute::documentValue($value);
        } else {
            $data['attribute_value'] = match ($customAttribute?->type) {
                CustomAssetAttribute::TYPE_TEXT => $data['value_text'] ?? null,
                CustomAssetAttribute::TYPE_NUMBER => $data['value_number'] ?? null,
                CustomAssetAttribute::TYPE_TEXTAREA => $data['value_textarea'] ?? null,
                CustomAssetAttribute::TYPE_DATE => $data['value_date'] ?? null,
                default => null,
            };
        }

        unset(
            $data['custom_attribute_label'],
            $data['value_text'],
            $data['value_number'],
            $data['value_textarea'],
            $data['value_date'],
            $data['document_expires_at'],
            $data['document_number'],
            $data['document_file_path'],
            $data['document_notes']
        );

        return $data;
    }

    protected static function attributeFormState(AssetAttribute $attribute): array
    {
        $customAttribute = $attribute->relationLoaded('customAttribute')
            ? $attribute->customAttribute
            : self::findCustomAttribute($attribute->custom_attribute_id);
        $attribute->setRelation('customAttribute', $customAttribute);
        $payload = $attribute->documentPayload();
        $type = $customAttribute?->type;

        return [
            'custom_attribute_id' => $attribute->custom_attribute_id,
            'custom_attribute_label' => $customAttribute?->name,
            'value_text' => $type === CustomAssetAttribute::TYPE_TEXT ? $attribute->attribute_value : null,
            'value_number' => $type === CustomAssetAttribute::TYPE_NUMBER ? $attribute->attribute_value : null,
            'value_textarea' => $type === CustomAssetAttribute::TYPE_TEXTAREA ? $attribute->attribute_value : null,
            'value_date' => $type === CustomAssetAttribute::TYPE_DATE ? $attribute->attribute_value : null,
            'document_expires_at' => $payload['expires_at'] ?? null,
            'document_number' => $payload['document_number'] ?? null,
            'document_file_path' => $payload['document_path'] ?? null,
            'document_notes' => $payload['notes'] ?? null,
        ];
    }

    protected static function documentStatusFromForm(callable $get): string
    {
        $customAttribute = self::findCustomAttribute($get('custom_attribute_id'));

        if (! $customAttribute) {
            return 'Pilih atribut dokumen terlebih dahulu.';
        }

        $attribute = new AssetAttribute([
            'attribute_value' => AssetAttribute::documentValue([
                'expires_at' => $get('document_expires_at'),
                'document_number' => $get('document_number'),
                'document_path' => $get('document_file_path'),
                'notes' => $get('document_notes'),
            ]),
        ]);
        $attribute->setRelation('customAttribute', $customAttribute);

        return $attribute->expiryReminderStatusLabelOn();
    }

    /**
     * @return array<int, Component>
     */
    public static function repairCompletionFormSchema(): array
    {
        return [
            Grid::make(2)
                ->schema([
                    DatePicker::make('nbh_reported_at')
                        ->label('Tanggal Insiden')
                        ->native(false)
                        ->helperText('Tanggal insiden NBH (terjaga, tidak diubah saat penyelesaian perbaikan).'),
                    Select::make('nbh_responsible_user_id')
                        ->label('Penanggung Jawab')
                        ->options(fn () => Cache::remember('user_options', 300, fn () => User::orderBy('name')->pluck('name', 'id')))
                        ->default(fn () => auth()->id())
                        ->searchable()
                        ->required(),
                    FileUpload::make('audit_document_path')
                        ->label('Bukti Perbaikan / Dokumen Audit')
                        ->directory('asset-audit')
                        ->preserveFilenames()
                        ->acceptedFileTypes(['application/pdf', 'image/*'])
                        ->maxSize(4096)
                        ->helperText('Upload bukti servis, BAP audit, foto, atau dokumen pendukung.')
                        ->columnSpanFull(),
                    FileUpload::make('nbh_document_path')
                        ->label('Dokumen NBH / Bukti Penutupan')
                        ->directory('asset-nbh')
                        ->preserveFilenames()
                        ->acceptedFileTypes(['application/pdf', 'image/*'])
                        ->maxSize(4096)
                        ->columnSpanFull(),
                    Textarea::make('nbh_notes')
                        ->label('Catatan Penyelesaian')
                        ->rows(3)
                        ->maxLength(65535)
                        ->columnSpanFull(),
                ]),
        ];
    }

    /**
     * Cek apakah aset memiliki atribut bertipe document_expiry (atau kategorinya mendukung).
     * Dipanggil per baris tabel, jadi memakai relasi attributes yang sudah dimuat dan
     * daftar atribut dokumen aktif yang diambil sekali per request.
     */
    public static function hasDocumentExpiryAttributes(Asset $record): bool
    {
        $documentAttributes = self::activeDocumentExpiryAttributes();

        if ($documentAttributes->isEmpty()) {
            return false;
        }

        $attributeIds = $record->relationLoaded('attributes')
            ? $record->getRelation('attributes')->pluck('custom_attribute_id')
            : $record->attributes()->pluck('custom_attribute_id');

        if ($attributeIds->intersect($documentAttributes->modelKeys())->isNotEmpty()) {
            return true;
        }

        $categoryIds = array_map('intval', is_array($record->category_id) ? $record->category_id : array_filter([$record->category_id]));

        return $documentAttributes->contains(fn (CustomAssetAttribute $attribute): bool => blank($attribute->category_id)
            || array_intersect(array_map('intval', $attribute->category_id), $categoryIds) !== []);
    }

    /**
     * @return Collection<int, CustomAssetAttribute>
     */
    private static function activeDocumentExpiryAttributes(): Collection
    {
        return once(fn (): Collection => CustomAssetAttribute::query()
            ->where('is_active', true)
            ->where('type', CustomAssetAttribute::TYPE_DOCUMENT_EXPIRY)
            ->get(['id', 'category_id']));
    }

    /**
     * Form schema untuk perbarui dokumen aset (hanya tipe document_expiry) secara individual.
     */
    public static function attributeDocumentUpdateFormSchema(Asset $record): array
    {
        $options = [];

        // 1. Atribut dokumen yang sudah ada pada aset ini (hanya document_expiry)
        $existing = $record->attributes()
            ->whereHas('customAttribute', fn ($q) => $q->withoutTrashed()->where('type', CustomAssetAttribute::TYPE_DOCUMENT_EXPIRY)->where('is_active', true))
            ->with('customAttribute')
            ->get();

        foreach ($existing as $attr) {
            if ($attr->customAttribute) {
                $options[$attr->custom_attribute_id] = $attr->customAttribute->name;
            }
        }

        // 2. Atribut dokumen aktif lainnya untuk kategori aset ini (hanya document_expiry)
        $categoryIds = is_array($record->category_id) ? $record->category_id : array_filter([$record->category_id]);
        $others = CustomAssetAttribute::where('is_active', true)
            ->where('type', CustomAssetAttribute::TYPE_DOCUMENT_EXPIRY)
            ->where(function ($query) use ($categoryIds) {
                if (! empty($categoryIds)) {
                    foreach ($categoryIds as $id) {
                        $query->orWhereJsonContains('category_id', (int) $id);
                    }
                }
                $query->orWhereJsonLength('category_id', 0)
                    ->orWhereNull('category_id');
            })
            ->get();

        foreach ($others as $other) {
            if (! isset($options[$other->id])) {
                $options[$other->id] = $other->name;
            }
        }

        return [
            Select::make('custom_attribute_id')
                ->label('Pilih Dokumen')
                ->placeholder('Pilih dokumen yang ingin diperbarui...')
                ->options($options)
                ->required()
                ->searchable()
                ->preload()
                ->live()
                ->afterStateUpdated(function ($state, callable $set) use ($record) {
                    if (! $state) {
                        $set('document_number', null);
                        $set('document_expires_at', null);
                        $set('document_notes', null);

                        return;
                    }
                    $attr = $record->attributes()->where('custom_attribute_id', $state)->first();
                    if ($attr && $attr->isDocumentExpiryAttribute()) {
                        $payload = $attr->documentPayload();
                        $set('document_number', $payload['document_number'] ?? null);
                        $set('document_expires_at', $payload['expires_at'] ?? null);
                        $set('document_notes', $payload['notes'] ?? null);
                    } else {
                        $set('document_number', null);
                        $set('document_expires_at', null);
                        $set('document_notes', null);
                    }
                }),

            TextInput::make('document_number')
                ->label('Nomor Dokumen')
                ->placeholder('Contoh: Nomor STNK / No. Uji KIR / No. Polis')
                ->visible(fn (callable $get) => filled($get('custom_attribute_id'))),

            DatePicker::make('document_expires_at')
                ->label('Masa Berlaku (Berlaku Sampai)')
                ->required()
                ->visible(fn (callable $get) => filled($get('custom_attribute_id'))),

            FileUpload::make('document_file_path')
                ->label('Foto / File Dokumen')
                ->directory('asset-documents')
                ->acceptedFileTypes(['application/pdf', 'image/*'])
                ->maxSize(10240)
                ->extraInputAttributes(['capture' => 'environment'])
                ->visible(fn (callable $get) => filled($get('custom_attribute_id'))),

            Textarea::make('document_notes')
                ->label('Catatan Pembaruan (Opsional)')
                ->rows(2)
                ->placeholder('Catatan perpanjangan / keterangan...')
                ->visible(fn (callable $get) => filled($get('custom_attribute_id'))),
        ];
    }

    /**
     * Handler simpan perbarui dokumen aset (hanya tipe document_expiry).
     */
    public static function handleAttributeDocumentUpdate(Asset $record, array $data): void
    {
        $customAttr = CustomAssetAttribute::where('type', CustomAssetAttribute::TYPE_DOCUMENT_EXPIRY)
            ->findOrFail($data['custom_attribute_id']);

        $filePath = $data['document_file_path'] ?? null;
        if (is_array($filePath)) {
            $filePath = reset($filePath) ?: null;
        }

        if (! $filePath) {
            $existing = $record->attributes()->where('custom_attribute_id', $customAttr->id)->first();
            if ($existing) {
                $existingPayload = $existing->documentPayload();
                $filePath = $existingPayload['document_path'] ?? null;
            }
        }

        $attributeValue = AssetAttribute::documentValue([
            'document_number' => $data['document_number'] ?? null,
            'expires_at' => $data['document_expires_at'] ?? null,
            'document_path' => $filePath,
            'notes' => $data['document_notes'] ?? null,
            'renewed_at' => now()->toDateString(),
        ]);

        AssetAttribute::updateOrCreate(
            [
                'asset_id' => $record->id,
                'custom_attribute_id' => $customAttr->id,
            ],
            [
                'attribute_value' => $attributeValue,
            ]
        );

        Notification::make()
            ->title('Dokumen Berhasil Diperbarui!')
            ->body("{$customAttr->name} untuk aset \"{$record->name}\" telah berhasil disimpan.")
            ->success()
            ->send();
    }

    public static function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Grid::make(2)
                    ->schema([
                        // Kolom kiri
                        Section::make('Informasi Aset')
                            ->schema([
                                // Dropdown untuk memilih kategori
                                Select::make('category_id')
                                    ->label(__('Kategori'))
                                    ->options(self::getCategoryOptions())
                                    ->searchable()
                                    ->required()
                                    ->live()
                                    ->afterStateUpdated(function ($state, callable $set) {
                                        if ($state) {
                                            $set('attributes', []);
                                            $categoryId = is_array($state) ? $state : [$state];
                                            $attributes = CustomAssetAttribute::where('is_active', true)
                                                ->where(function ($query) use ($categoryId) {
                                                    foreach ($categoryId as $id) {
                                                        $query->orWhereJsonContains('category_id', (int) $id); // Pastikan integer
                                                    }
                                                    $query->orWhereJsonLength('category_id', 0);
                                                })
                                                ->get()
                                                ->map(function ($attribute) {
                                                    return [
                                                        'custom_attribute_id' => $attribute->id,
                                                        'value_text' => '',
                                                        'value_number' => '',
                                                        'value_textarea' => '',
                                                        'value_date' => null,
                                                        'document_expires_at' => null,
                                                        'document_number' => null,
                                                        'document_file_path' => null,
                                                        'document_notes' => null,
                                                    ];
                                                })
                                                ->toArray();
                                            $set('attributes', $attributes);
                                        }
                                    }),

                                Select::make('brand_id')
                                    ->translateLabel()
                                    ->options(fn () => Cache::remember('brand_options', 300, fn () => Brand::orderBy('name')->pluck('name', 'id')))
                                    ->searchable()
                                    ->required()
                                    ->createOptionForm([
                                        TextInput::make('name')
                                            ->required(),
                                    ])
                                    ->createOptionUsing(function ($data) {
                                        $brand = Brand::create([
                                            'name' => $data['name'],
                                        ]);
                                        Cache::forget('brand_options');

                                        return $brand->id;
                                    }),

                                // Input untuk nama
                                TextInput::make('name')
                                    ->label(__('Nama'))
                                    ->required()
                                    ->maxLength(255)
                                    ->columnSpan(2),
                            ])
                            ->columns(2),

                        Repeater::make('attributes')
                            ->relationship('attributes', modifyQueryUsing: fn (Builder $query): Builder => $query->with('customAttribute'))
                            ->schema([
                                // Dropdown untuk memilih atribut
                                Select::make('custom_attribute_id')
                                    ->label(__('Atribut'))
                                    ->options(function (callable $get) {
                                        $categoryId = $get('../../category_id');
                                        $selectedId = $get('custom_attribute_id');
                                        $options = [];

                                        if ($categoryId) {
                                            $categoryId = is_array($categoryId) ? $categoryId : [$categoryId];
                                            // Ambil atribut yang sudah dipilih di semua entri repeater
                                            $selectedAttributes = collect($get('../attributes'))
                                                ->pluck('custom_attribute_id')
                                                ->filter()
                                                ->toArray();

                                            // Filter atribut yang sesuai dengan kategori dan belum dipilih
                                            $options = array_diff_key(
                                                self::attributeOptionsForCategories($categoryId),
                                                array_flip(array_map('intval', $selectedAttributes)),
                                            );
                                        }

                                        // Atribut yang sudah terpasang tetap jadi pilihan walau sudah nonaktif
                                        // atau beda kategori; kalau tidak, tampil sebagai angka dan simpan ditolak.
                                        if (filled($selectedId) && ($selected = self::findCustomAttribute($selectedId))) {
                                            $options[$selected->id] = $selected->name;
                                        }

                                        return $options;
                                    })
                                    ->live()
                                    ->searchable()
                                    ->required()
                                    ->afterStateUpdated(function (callable $set) {
                                        $set('value_text', null);
                                        $set('value_number', null);
                                        $set('value_textarea', null);
                                        $set('value_date', null);
                                        $set('document_expires_at', null);
                                        $set('document_number', null);
                                        $set('document_file_path', null);
                                        $set('document_notes', null);
                                    })
                                    ->afterStateHydrated(function ($state, callable $set) {
                                        if ($state) {
                                            // Ambil nama atribut berdasarkan ID
                                            $customAttribute = self::findCustomAttribute($state);

                                            if ($customAttribute) {
                                                // Tetapkan ID untuk backend dan nama untuk dropdown
                                                $set('custom_attribute_id', $customAttribute->id);
                                                $set('custom_attribute_label', $customAttribute->name);
                                            }
                                        }
                                    }),

                                // Input untuk nilai atribut
                                TextInput::make('value_text')
                                    ->label(__('Nilai Atribut'))
                                    ->required(fn (callable $get) => self::customAttributeIsRequired($get('custom_attribute_id')))
                                    ->live()
                                    ->visible(fn (callable $get) => self::attributeUsesType($get('custom_attribute_id'), CustomAssetAttribute::TYPE_TEXT))
                                    ->afterStateHydrated(function ($state, callable $set) {
                                        $set('value_text', $state ?? '');
                                    }),

                                // Input numerik
                                TextInput::make('value_number')
                                    ->label(__('Nilai Atribut'))
                                    ->required(fn (callable $get) => self::customAttributeIsRequired($get('custom_attribute_id')))
                                    ->rules(['numeric'])
                                    ->live()
                                    ->visible(fn (callable $get) => self::attributeUsesType($get('custom_attribute_id'), CustomAssetAttribute::TYPE_NUMBER))
                                    ->afterStateHydrated(function ($state, callable $set) {
                                        $set('value_number', $state ?? '');
                                    }),

                                // Input untuk textarea
                                Textarea::make('value_textarea')
                                    ->label(__('Nilai Atribut'))
                                    ->required(fn (callable $get) => self::customAttributeIsRequired($get('custom_attribute_id')))
                                    ->live()
                                    ->visible(fn (callable $get) => self::attributeUsesType($get('custom_attribute_id'), CustomAssetAttribute::TYPE_TEXTAREA))
                                    ->afterStateHydrated(function ($state, callable $set) {
                                        $set('value_textarea', $state ?? '');
                                    }),

                                // Input untuk date picker
                                DatePicker::make('value_date')
                                    ->label(__('Nilai Atribut'))
                                    ->required(fn (callable $get) => self::customAttributeIsRequired($get('custom_attribute_id')))
                                    ->live()
                                    ->visible(fn (callable $get) => self::attributeUsesType($get('custom_attribute_id'), CustomAssetAttribute::TYPE_DATE))
                                    ->afterStateHydrated(function ($state, callable $set) {
                                        $set('value_date', $state ?? '');
                                    }),

                                TextInput::make('document_number')
                                    ->label('Nomor Dokumen')
                                    ->maxLength(255)
                                    ->placeholder('Contoh: STNK-001')
                                    ->visible(fn (callable $get) => self::attributeUsesType($get('custom_attribute_id'), CustomAssetAttribute::TYPE_DOCUMENT_EXPIRY)),

                                DatePicker::make('document_expires_at')
                                    ->label('Berlaku Sampai')
                                    ->required(fn (callable $get) => self::attributeUsesType($get('custom_attribute_id'), CustomAssetAttribute::TYPE_DOCUMENT_EXPIRY))
                                    ->live()
                                    ->visible(fn (callable $get) => self::attributeUsesType($get('custom_attribute_id'), CustomAssetAttribute::TYPE_DOCUMENT_EXPIRY)),

                                FileUpload::make('document_file_path')
                                    ->label('Lampiran Dokumen')
                                    ->directory('asset-documents')
                                    ->preserveFilenames()
                                    ->maxSize(4096)
                                    ->acceptedFileTypes(['application/pdf', 'image/*'])
                                    ->helperText('Upload PDF/JPG/PNG sebagai bukti pembaruan dokumen.')
                                    // Wajib hanya untuk atribut dokumen baru. Hampir semua atribut dokumen lama
                                    // (hasil sinkron audit) belum punya lampiran; mewajibkannya di sini membuat
                                    // aset tidak bisa diedit sama sekali. Pembaruan dokumen tetap wajib lampiran
                                    // lewat aksi "Perbarui Dokumen".
                                    ->required(fn (callable $get, $record): bool => self::attributeUsesType($get('custom_attribute_id'), CustomAssetAttribute::TYPE_DOCUMENT_EXPIRY)
                                        && ! ($record instanceof AssetAttribute && $record->exists))
                                    ->columnSpan(2)
                                    ->visible(fn (callable $get) => self::attributeUsesType($get('custom_attribute_id'), CustomAssetAttribute::TYPE_DOCUMENT_EXPIRY)),

                                Textarea::make('document_notes')
                                    ->label('Catatan Dokumen')
                                    ->rows(2)
                                    ->placeholder('Catatan opsional terkait pembaruan dokumen.')
                                    ->columnSpan(2)
                                    ->visible(fn (callable $get) => self::attributeUsesType($get('custom_attribute_id'), CustomAssetAttribute::TYPE_DOCUMENT_EXPIRY)),

                                Placeholder::make('document_status')
                                    ->label('Status Pengingat')
                                    ->content(fn (callable $get): string => self::documentStatusFromForm($get))
                                    ->columnSpan(2)
                                    ->visible(fn (callable $get) => self::attributeUsesType($get('custom_attribute_id'), CustomAssetAttribute::TYPE_DOCUMENT_EXPIRY)),
                            ])
                            ->columns(2)
                            ->columnSpan(2)
                            ->visible(fn (callable $get) => $get('category_id') !== null)
                            ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => self::prepareAttributeRelationshipData($data))
                            ->mutateRelationshipDataBeforeSaveUsing(fn (array $data, AssetAttribute $record): array => self::prepareAttributeRelationshipData($data, $record))
                            // Isi lewat hook relasi, bukan $set() di afterStateHydrated: $set() membuang
                            // kunci `record-{id}` (semua atribut jadi dihapus lalu dibuat ulang saat simpan)
                            // dan melewati hidrasi FileUpload (lampiran jadi string → error 500 saat validasi).
                            ->mutateRelationshipDataBeforeFillUsing(
                                fn (array $data): array => self::attributeFormState((new AssetAttribute)->forceFill($data)),
                            ),

                        // Penjelasan per isian ada di ikon (i) supaya baris tidak memanjang.
                        Section::make('Kondisi & NBH')
                            ->description('Kelola kondisi fisik aset, dokumen NBH saat insiden, dan audit penjualan saat aset dijual.')
                            ->schema([
                                Select::make('condition_status')
                                    ->label('Status Kondisi')
                                    ->options(AssetCondition::options())
                                    ->default(AssetCondition::Available->value)
                                    ->required()
                                    ->live()
                                    ->hintIcon('heroicon-o-information-circle', tooltip: 'Pilih “Dijual” untuk aset yang sudah keluar inventaris, lalu lengkapi audit penjualannya.')
                                    ->columnSpan(1)
                                    ->afterStateUpdated(function ($state, callable $set, callable $get) {
                                        if (in_array($state, AssetCondition::incidentValues(), true)) {
                                            if (! $get('nbh_status') || $get('nbh_status') === NbhStatus::None->value) {
                                                $set('nbh_status', NbhStatus::Pending->value);
                                            }
                                        } else {
                                            $set('nbh_status', NbhStatus::None->value);
                                            $set('nbh_responsible_user_id', null);
                                            $set('nbh_reported_at', null);
                                        }

                                        if ($state === AssetCondition::Sold->value) {
                                            $set('recipient_id', null);
                                            $set('recipient_business_entity_id', null);
                                        } elseif ($state === AssetCondition::Available->value) {
                                            // Stok tidak punya pemegang; badan usaha penerima tetap sebagai penanda stok.
                                            $set('recipient_id', null);
                                        }

                                        if ($state !== AssetCondition::Sold->value) {
                                            $set('sold_at', null);
                                            $set('sold_to', null);
                                            $set('sold_price', null);
                                            $set('sale_document_path', null);
                                            $set('sale_notes', null);
                                        }
                                    }),
                                Select::make('nbh_status')
                                    ->label('Status NBH')
                                    ->options(function (callable $get): array {
                                        $condition = $get('condition_status');

                                        if (in_array($condition, AssetCondition::incidentValues(), true)) {
                                            return collect(NbhStatus::cases())
                                                ->reject(fn (NbhStatus $status) => $status === NbhStatus::None)
                                                ->mapWithKeys(fn (NbhStatus $status) => [$status->value => $status->label()])
                                                ->toArray();
                                        }

                                        return NbhStatus::options();
                                    })
                                    ->live()
                                    ->hintIcon('heroicon-o-information-circle', tooltip: 'Perbarui saat proses penggantian selesai.')
                                    ->columnSpan(1)
                                    ->visible(fn (callable $get) => in_array($get('condition_status'), AssetCondition::incidentValues(), true) || $get('nbh_status') !== NbhStatus::None->value),
                                DatePicker::make('nbh_reported_at')
                                    ->label('Tanggal Insiden')
                                    ->hintIcon('heroicon-o-information-circle', tooltip: 'Tanggal ditemukannya aset hilang atau rusak.')
                                    ->columnSpan(1)
                                    ->visible(fn (callable $get) => in_array($get('condition_status'), AssetCondition::incidentValues(), true) || $get('nbh_status') !== NbhStatus::None->value),
                                Select::make('nbh_responsible_user_id')
                                    ->label('Penanggung Jawab')
                                    ->options(fn () => Cache::remember('user_options', 300, fn () => User::orderBy('name')->pluck('name', 'id')))
                                    ->searchable()
                                    ->hintIcon('heroicon-o-information-circle', tooltip: 'Pihak yang bertanggung jawab atas NBH.')
                                    ->columnSpan(1)
                                    ->required(fn (callable $get) => $get('nbh_status') === NbhStatus::Resolved->value)
                                    ->visible(fn (callable $get) => in_array($get('condition_status'), AssetCondition::incidentValues(), true) || $get('nbh_status') === NbhStatus::Resolved->value),
                                FileUpload::make('audit_document_path')
                                    ->label('Dokumen Audit')
                                    ->directory('asset-audit')
                                    ->preserveFilenames()
                                    ->maxSize(4096)
                                    ->acceptedFileTypes(['application/pdf', 'image/*'])
                                    ->helperText('Unggah berita acara atau bukti audit (PDF/JPG, maks 4 MB). Wajib saat NBH selesai.')
                                    ->columnSpan(2)
                                    ->required(fn (callable $get) => $get('nbh_status') === NbhStatus::Resolved->value)
                                    ->visible(fn (callable $get) => in_array($get('condition_status'), AssetCondition::incidentValues(), true)),
                                FileUpload::make('nbh_document_path')
                                    ->label('Nota Barang Hilang (NBH)')
                                    ->directory('asset-nbh')
                                    ->preserveFilenames()
                                    ->maxSize(4096)
                                    ->acceptedFileTypes(['application/pdf', 'image/*'])
                                    ->helperText('Unggah bukti penggantian atau nota NBH selesai.')
                                    ->columnSpan(2)
                                    ->required(fn (callable $get) => $get('nbh_status') === NbhStatus::Resolved->value)
                                    ->visible(fn (callable $get) => $get('nbh_status') === NbhStatus::Resolved->value),
                                Textarea::make('nbh_notes')
                                    ->label('Catatan NBH')
                                    ->placeholder('Masukkan kronologi singkat, hasil audit, atau tindak lanjut.')
                                    ->rows(3)
                                    ->columnSpanFull()
                                    ->visible(fn (callable $get) => in_array($get('condition_status'), AssetCondition::incidentValues(), true) || $get('nbh_status') !== NbhStatus::None->value),
                                DatePicker::make('sold_at')
                                    ->label('Tanggal Jual')
                                    ->native(false)
                                    ->hintIcon('heroicon-o-information-circle', tooltip: 'Tanggal efektif aset dijual.')
                                    ->required(fn (callable $get) => $get('condition_status') === AssetCondition::Sold->value)
                                    ->visible(fn (callable $get): bool => self::shouldShowSaleAuditFields($get)),
                                TextInput::make('sold_to')
                                    ->label('Dijual Ke')
                                    ->maxLength(255)
                                    ->placeholder('Nama pembeli, vendor, atau tujuan penjualan')
                                    ->hintIcon('heroicon-o-information-circle', tooltip: 'Isi pihak tujuan penjualan untuk kebutuhan audit.')
                                    ->required(fn (callable $get) => $get('condition_status') === AssetCondition::Sold->value)
                                    ->visible(fn (callable $get): bool => self::shouldShowSaleAuditFields($get)),
                                TextInput::make('sold_price')
                                    ->label('Harga Jual')
                                    ->numeric()
                                    ->prefix('Rp')
                                    ->hintIcon('heroicon-o-information-circle', tooltip: 'Nilai transaksi penjualan aset.')
                                    ->required(fn (callable $get) => $get('condition_status') === AssetCondition::Sold->value)
                                    ->visible(fn (callable $get): bool => self::shouldShowSaleAuditFields($get)),
                                FileUpload::make('sale_document_path')
                                    ->label('Dokumen Penjualan')
                                    ->directory('asset-sales')
                                    ->preserveFilenames()
                                    ->maxSize(4096)
                                    ->acceptedFileTypes(['application/pdf', 'image/*'])
                                    ->helperText('Unggah kuitansi, invoice, BA penjualan, atau bukti transfer (PDF/JPG, maks 4 MB).')
                                    ->required(fn (callable $get) => $get('condition_status') === AssetCondition::Sold->value)
                                    ->columnSpan(2)
                                    ->visible(fn (callable $get): bool => self::shouldShowSaleAuditFields($get)),
                                Textarea::make('sale_notes')
                                    ->label('Catatan Penjualan')
                                    ->placeholder('Nomor referensi, alasan penjualan, metode pembayaran, atau detail audit lainnya.')
                                    ->rows(3)
                                    ->columnSpanFull()
                                    ->visible(fn (callable $get): bool => self::shouldShowSaleAuditFields($get)),
                            ])
                            ->columns(3)
                            ->visible(fn (): bool => auth()->user()?->can('manageCondition', Asset::class) ?? false),

                        Section::make('Penerima Aset')
                            ->description('Opsional: sesuaikan penerima aset secara manual untuk kasus khusus.')
                            ->schema([
                                Select::make('recipient_business_entity_id')
                                    ->label('Badan Usaha Penerima')
                                    ->options(fn (?Asset $record): array => BusinessEntity::optionsFor(auth()->user(), $record?->recipient_business_entity_id))
                                    ->searchable()
                                    ->hintIcon('heroicon-o-information-circle', tooltip: 'Kosongkan jika tetap mengikuti data transfer terakhir.'),
                                Select::make('recipient_id')
                                    ->label('Pemegang Aset')
                                    ->options(fn (?Asset $record): array => self::recipientOptions($record))
                                    ->searchable()
                                    ->disabled(fn (callable $get): bool => $get('condition_status') === AssetCondition::Available->value)
                                    ->hintIcon('heroicon-o-information-circle', tooltip: 'Pilih pemegang aset saat ini. Aset Tersedia berada di stok dan tidak punya pemegang.'),
                            ])
                            ->visible(fn (): bool => auth()->user()?->can('updateRecipient', Asset::class) ?? false),
                    ])
                    ->columnSpan(2),

                // Kolom kanan
                Group::make([
                    Section::make('Detail Pembelian')
                        ->schema([
                            DatePicker::make('purchase_date')
                                ->translateLabel()
                                ->required(),
                            TextInput::make('qty')
                                ->translateLabel()
                                ->default(1)
                                ->required()
                                ->numeric(),
                            TextInput::make('item_price')
                                ->translateLabel()
                                ->numeric()
                                ->columnSpanFull(),
                            // Selebar baris: tombol + membuat pilihan terlalu sempit kalau dibagi dua.
                            Select::make('asset_location_id')
                                ->translateLabel()
                                ->options(fn () => Cache::remember('asset_location_options', 300, fn () => AssetLocation::orderBy('name')->pluck('name', 'id')))
                                ->searchable()
                                ->columnSpanFull()
                                ->createOptionForm([
                                    TextInput::make('name')
                                        ->translateLabel()
                                        ->required()
                                        ->maxLength(255),
                                    TextInput::make('address')
                                        ->translateLabel()
                                        ->maxLength(255),
                                    TextInput::make('description')
                                        ->translateLabel()
                                        ->maxLength(255),
                                ])
                                ->createOptionUsing(function ($data) {
                                    $assetLocation = AssetLocation::create([
                                        'name' => $data['name'],
                                        'address' => $data['address'],
                                        'description' => $data['description'],
                                    ]);
                                    Cache::forget('asset_location_options');

                                    return $assetLocation->id;
                                }),
                            Select::make('business_entity_id')
                                ->translateLabel()
                                // Aset baru harus masuk badan usaha yang bisa diakses, kalau tidak
                                // aset itu langsung hilang dari daftar pembuatnya sendiri.
                                ->options(fn (?Asset $record): array => BusinessEntity::optionsFor(auth()->user(), $record?->business_entity_id))
                                ->in(fn (?Asset $record): array => array_keys(BusinessEntity::optionsFor(auth()->user(), $record?->business_entity_id)))
                                ->searchable()
                                ->required()
                                ->columnSpanFull(),
                            FileUpload::make('image')
                                ->label('Foto Aset')
                                ->directory('assets') // Define the directory to store images
                                ->image() // Only allow image uploads
                                ->maxSize(2048)
                                ->columnSpanFull(),
                        ])
                        ->columns(2),
                ])->columnSpan(1),
            ])->columns(3);
    }

    /**
     * Kolom tabel untuk atribut identitas (serial number, IMEI, tipe): diurutkan
     * lewat asset_attributes, judulnya mengikuti nama atribut. Pencariannya lewat
     * pencarian atribut di level tabel.
     */
    private static function identityColumn(string $key): TextColumn
    {
        return TextColumn::make($key)
            ->label(fn (): string => CustomAssetAttribute::labelForKey($key))
            ->state(fn (Asset $record): ?string => $record->{$key})
            ->placeholder('-')
            ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(Asset::identitySubquery($key), $direction));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withIdentity())
            // Cari juga di semua atribut kustom teks (serial, IMEI, plat nomor, BPKB, ...),
            // termasuk yang kolomnya sedang disembunyikan.
            ->searchable([fn (Builder $query, string $search): Builder => $query->whereAnyAttribute($search)])
            ->columns([
                TextColumn::make('purchase_date')->translateLabel()->date()->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('businessEntity.name') // Mengambil nama dari relasi businessEntity
                    ->translateLabel()
                    ->badge()
                    ->color(fn ($record) => $record->businessEntity->color)
                    ->getStateUsing(fn ($record) => $record->businessEntity->name)
                    ->toggleable(),
                TextColumn::make('name')->translateLabel()->sortable()->searchable()->toggleable(),
                TextColumn::make('catalogItem.external_code')
                    ->label('Kode Item CSA')
                    ->searchable(query: RelationSearch::on('catalogItem', 'external_code'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('category.name')->translateLabel()->sortable()->toggleable(),
                TextColumn::make('brand.name')->translateLabel()->sortable()->searchable(query: RelationSearch::on('brand', 'name'))->toggleable(),
                self::identityColumn(CustomAssetAttribute::KEY_TYPE)->toggleable(isToggledHiddenByDefault: true),
                self::identityColumn(CustomAssetAttribute::KEY_SERIAL_NUMBER)->toggleable(),
                self::identityColumn(CustomAssetAttribute::KEY_IMEI1)->toggleable(isToggledHiddenByDefault: true),
                self::identityColumn(CustomAssetAttribute::KEY_IMEI2)->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('item_price')->translateLabel()->sortable()->money('IDR', true)->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('item_age')
                    ->translateLabel()
                    ->sortable(query: fn ($query, $direction) => $query->sortByItemAge($direction))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('qty') // Mengambil nama dari relasi businessEntity
                    ->translateLabel()
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('inventory_active')
                    ->label('Status Inventori')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Aktif' : 'Saldo 0')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('assetLocation.name')->translateLabel()->sortable()->searchable(query: RelationSearch::on('assetLocation', 'name'))->toggleable(),
                TextColumn::make('condition_status_label')
                    ->label('Status Aset')
                    ->badge()
                    ->color(fn ($state, Asset $record): string => $record->condition_status_color ?? 'secondary')
                    ->toggleable(),
                TextColumn::make('sold_at')
                    ->label('Tanggal Jual')
                    ->date()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sold_to')
                    ->label('Dijual Ke')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sold_price')
                    ->label('Harga Jual')
                    ->money('IDR', true)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('nbh_status_label')
                    ->label('Status NBH')
                    ->badge()
                    ->color(fn ($state, Asset $record): string => $record->nbh_status_color ?? 'secondary')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TrashedFilter::make(),
                SelectFilter::make('businessEntity')
                    ->relationship('businessEntity', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->withoutTrashed())
                    ->translateLabel()
                    ->multiple()
                    ->searchable()
                    ->preload(),
                SelectFilter::make('category')
                    ->relationship('category', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->withoutTrashed())
                    ->label('Kategori')
                    ->multiple()
                    ->searchable()
                    ->preload(),
                SelectFilter::make('condition_status')
                    ->label('Status Aset')
                    ->options(AssetCondition::options())
                    ->multiple(),
                SelectFilter::make('nbh_status')
                    ->label('Status NBH')
                    ->options(NbhStatus::options())
                    ->multiple(),
                SelectFilter::make('assetLocation')
                    ->relationship('assetLocation', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->withoutTrashed())
                    ->translateLabel()
                    ->multiple()
                    ->searchable()
                    ->preload(),
                SelectFilter::make('inventory_active')
                    ->label('Status Inventori')
                    ->options([
                        1 => 'Aktif',
                        0 => 'Saldo 0 / Nonaktif',
                    ]),
                Filter::make('table_data_filter')
                    ->label('Filter Data Tabel')
                    ->form([
                        Grid::make(2)
                            ->schema([
                                TextInput::make('serial_number')
                                    ->label('Serial Number')
                                    ->placeholder('Cari serial number...'),
                                TextInput::make('imei')
                                    ->label('IMEI')
                                    ->placeholder('Cari IMEI 1 / IMEI 2...'),
                                TextInput::make('item_price_min')
                                    ->label('Harga Minimal')
                                    ->numeric(),
                                TextInput::make('item_price_max')
                                    ->label('Harga Maksimal')
                                    ->numeric(),
                            ]),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(filled($data['serial_number'] ?? null), fn (Builder $q) => $q->whereIdentity(CustomAssetAttribute::KEY_SERIAL_NUMBER, trim($data['serial_number'])))
                            ->when(filled($data['imei'] ?? null), fn (Builder $q) => $q->whereIdentity([CustomAssetAttribute::KEY_IMEI1, CustomAssetAttribute::KEY_IMEI2], trim($data['imei'])))
                            ->when(filled($data['item_price_min'] ?? null), fn (Builder $q) => $q->where('item_price', '>=', (float) $data['item_price_min']))
                            ->when(filled($data['item_price_max'] ?? null), fn (Builder $q) => $q->where('item_price', '<=', (float) $data['item_price_max']));
                    }),
            ])
            ->persistFiltersInSession()
            ->persistSearchInSession()
            ->persistSortInSession()
            ->columnToggleFormColumns(2)
            ->filtersLayout(FiltersLayout::Modal)
            ->filtersFormWidth('4xl')
            ->filtersTriggerAction(fn (Action $action) => $action
                ->label('Filter Audit')
                ->slideOver())
            ->actions([
                RestoreAction::make(),
                Action::make('completeRepair')
                    ->label('Selesaikan Perbaikan')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (Asset $record): bool => (auth()->user()?->can('manageCondition', Asset::class) ?? false)
                        && $record->condition_status === AssetCondition::Damaged
                        && $record->nbh_status === NbhStatus::Pending)
                    ->form(self::repairCompletionFormSchema())
                    ->slideOver()
                    ->modalWidth('md')
                    ->action(function (Asset $record, array $data): void {
                        $record->completeRepairProcessing(auth()->user(), $data);

                        Notification::make()
                            ->title('Perbaikan selesai')
                            ->body("Aset \"{$record->name}\" sudah kembali operasional dan NBH ditutup.")
                            ->success()
                            ->send();
                    }),
                ActionGroup::make([
                    Action::make('updateAttributeDocument')
                        ->label('Perbarui Dokumen (STNK/KIR)')
                        ->icon('heroicon-o-document-check')
                        ->color('warning')
                        ->visible(fn (Asset $record): bool => self::hasDocumentExpiryAttributes($record))
                        ->modalWidth('lg')
                        ->modalHeading(fn (Asset $record): string => 'Perbarui Dokumen: '.$record->name)
                        ->modalSubmitActionLabel('Simpan Pembaruan')
                        ->form(fn (Asset $record): array => self::attributeDocumentUpdateFormSchema($record))
                        ->action(function (Asset $record, array $data): void {
                            self::handleAttributeDocumentUpdate($record, $data);
                        }),

                    ViewAction::make(),
                    EditAction::make(),
                    DeleteAction::make(),
                ]),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    RestoreBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    BulkAction::make('printQrLabels')
                        ->label('Print Label QR')
                        ->icon('heroicon-o-printer')
                        ->action(function (Collection $records) {
                            $ids = $records->pluck('id')->implode(',');

                            return redirect()->route('assets.qr-labels.print', ['ids' => $ids]);
                        }),
                    BulkAction::make('downloadQrLabelsPdf')
                        ->label('Download Label QR (PDF)')
                        ->icon('heroicon-o-qr-code')
                        ->action(function (Collection $records) {
                            $history = app(AssetQrLabelHistoryService::class)->record(
                                auth()->user(),
                                AssetQrLabelHistory::ACTION_DOWNLOAD_PDF,
                                $records,
                            );

                            abort_unless($history, 500);

                            return app(AssetQrLabelHistoryService::class)->download($history);
                        }),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            AssetTransfersRelationManager::class,
            AssetServicesRelationManager::class,
            QrScansRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAssets::route('/'),
            'create' => Pages\CreateAsset::route('/create'),
            'edit' => Pages\EditAsset::route('/{record}/edit'),
            'view' => Pages\ViewAsset::route('/{record}'),
        ];
    }

    public static function getModelLabel(): string
    {
        return __('Asset');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Assets');
    }

    public static function infolist(Schema $infolist): Schema
    {
        $hasNbh = fn (?Asset $record): bool => $record?->nbh_status instanceof NbhStatus && $record->nbh_status !== NbhStatus::None;
        $qrUrl = fn (Asset $record): ?string => $record->qr ? app(AssetQrService::class)->publicUrl($record->qr) : null;

        // Kiri: data aset dan riwayatnya. Kanan: status, penempatan, QR.
        return $infolist
            ->columns(['default' => 1, 'lg' => 3])
            ->schema([
                Group::make([
                    Section::make('Informasi Aset')
                        ->icon('heroicon-o-cube')
                        ->schema([
                            // Nama aset sudah jadi judul halaman.
                            Grid::make(['default' => 2, 'xl' => 3])->schema([
                                TextEntry::make('category.name')
                                    ->label(__('Kategori'))
                                    ->placeholder('-'),
                                TextEntry::make('brand.name')
                                    ->label(__('Merek'))
                                    ->placeholder('-'),
                                TextEntry::make('type')
                                    ->label(fn (): string => CustomAssetAttribute::labelForKey(CustomAssetAttribute::KEY_TYPE))
                                    ->placeholder('-'),
                                ImageEntry::make('image')
                                    ->label('Foto Aset')
                                    ->height(160)
                                    ->columnSpanFull()
                                    ->visible(fn (?Asset $record): bool => filled($record?->image)),
                            ]),
                        ]),

                    // Atribut identitas Type sudah tampil di Informasi Aset.
                    Section::make('Atribut Khusus')
                        ->icon('heroicon-o-tag')
                        ->visible(fn (Asset $record): bool => static::detailAttributes($record)->isNotEmpty())
                        ->schema([
                            Grid::make(['default' => 2, 'xl' => 3])
                                ->schema(fn (Asset $record): array => static::detailAttributes($record)->map(function (AssetAttribute $attribute) {
                                    $entry = TextEntry::make("custom_attribute_{$attribute->custom_attribute_id}")
                                        ->label($attribute->customAttribute?->name ?? 'Unknown Attribute')
                                        ->state($attribute->displayValue())
                                        ->placeholder('-');

                                    if ($attribute->isDocumentExpiryAttribute()) {
                                        $entry
                                            ->badge()
                                            ->color(fn () => $attribute->expiryReminderStatusColorOn());

                                        if ($attribute->documentUrl()) {
                                            $entry->url($attribute->documentUrl(), true);
                                        }
                                    }

                                    return $entry;
                                })->all()),
                        ]),

                    Section::make('Detail Pembelian')
                        ->icon('heroicon-o-shopping-bag')
                        ->schema([
                            Grid::make(['default' => 2, 'xl' => 4])->schema([
                                TextEntry::make('purchase_date')
                                    ->label(__('Tanggal Pembelian'))
                                    ->date('d M Y')
                                    ->placeholder('-'),
                                TextEntry::make('item_price')
                                    ->label(__('Harga'))
                                    ->state(fn (Asset $record): ?string => $record->item_price !== null ? 'Rp '.number_format($record->item_price, 0, ',', '.') : null)
                                    ->weight(FontWeight::Bold)
                                    ->color('success')
                                    ->placeholder('-'),
                                TextEntry::make('qty')
                                    ->label(__('Kuantitas'))
                                    ->placeholder('-'),
                                TextEntry::make('businessEntity.name')
                                    ->label(__('Entitas Bisnis'))
                                    ->placeholder('-'),
                            ]),
                        ]),

                    Section::make('Audit Penjualan')
                        ->icon('heroicon-o-banknotes')
                        ->visible(fn (?Asset $record): bool => $record !== null && self::hasSaleAuditRecord($record))
                        ->schema([
                            Grid::make(['default' => 2, 'xl' => 3])->schema([
                                TextEntry::make('sold_at')
                                    ->label(__('Tanggal Jual'))
                                    ->date('d M Y')
                                    ->placeholder('-'),
                                TextEntry::make('sold_to')
                                    ->label(__('Dijual Ke'))
                                    ->placeholder('-'),
                                TextEntry::make('sold_price')
                                    ->label(__('Harga Jual'))
                                    ->state(fn (?Asset $record): ?string => $record?->sold_price !== null ? 'Rp '.number_format($record->sold_price, 0, ',', '.') : null)
                                    ->weight(FontWeight::Bold)
                                    ->placeholder('-'),
                            ]),
                            TextEntry::make('sale_notes')
                                ->label(__('Catatan Penjualan'))
                                ->visible(fn (?Asset $record): bool => filled($record?->sale_notes)),
                        ]),

                    // Penjualan antar badan usaha (AssetSale), urut kronologis;
                    // pemilik saat ini (Detail Pembelian) adalah pembeli terakhir.
                    Section::make('Riwayat Kepemilikan')
                        ->icon('heroicon-o-building-office-2')
                        ->description('Penjualan antar badan usaha di dalam grup; pemilik saat ini adalah pembeli terakhir.')
                        ->visible(fn (?Asset $record): bool => (bool) $record?->sales()->exists())
                        ->schema([
                            RepeatableEntry::make('sales')
                                ->hiddenLabel()
                                ->table([
                                    TableColumn::make(__('Tanggal')),
                                    TableColumn::make(__('Dari')),
                                    TableColumn::make(__('Kepada')),
                                    TableColumn::make(__('Harga'))->alignment(Alignment::End),
                                    TableColumn::make(__('Dokumen')),
                                    TableColumn::make(__('Dicatat oleh')),
                                ])
                                ->schema([
                                    TextEntry::make('sold_at')->label(__('Tanggal'))->date('d M Y')->placeholder('-'),
                                    TextEntry::make('fromBusinessEntity.name')->label(__('Dari'))->badge()->color('danger')->placeholder('-'),
                                    TextEntry::make('toBusinessEntity.name')->label(__('Kepada'))->badge()->color('success')->placeholder('-'),
                                    TextEntry::make('sold_price')->label(__('Harga'))->state(fn ($record) => 'Rp '.number_format($record->sold_price ?: 0, 0, ',', '.'))->alignEnd(),
                                    TextEntry::make('document_path')
                                        ->label(__('Dokumen'))
                                        ->state(fn ($record): string => $record->document_path ? 'Lihat' : '-')
                                        ->color(fn ($record): string => $record->document_path ? 'primary' : 'gray')
                                        ->url(fn ($record): ?string => $record->document_path ? StoredFile::url($record->document_path) : null, true),
                                    TextEntry::make('createdBy.name')->label(__('Dicatat oleh'))->placeholder('-'),
                                ]),
                        ]),

                    Section::make('Dokumen Pendukung')
                        ->icon('heroicon-o-paper-clip')
                        ->visible(fn (?Asset $record): bool => filled($record?->audit_document_path) || filled($record?->nbh_document_path) || filled($record?->sale_document_path))
                        ->schema([
                            Grid::make(['default' => 1, 'sm' => 3])->schema([
                                TextEntry::make('audit_document_path')
                                    ->label(__('Dokumen Audit'))
                                    ->state('Lihat Dokumen')
                                    ->icon('heroicon-o-paper-clip')
                                    ->color('primary')
                                    ->url(fn (?Asset $record) => $record?->audit_document_path ? StoredFile::url($record->audit_document_path) : null, true)
                                    ->visible(fn (?Asset $record): bool => filled($record?->audit_document_path)),
                                TextEntry::make('nbh_document_path')
                                    ->label(__('Nota Barang Hilang'))
                                    ->state('Lihat Dokumen')
                                    ->icon('heroicon-o-paper-clip')
                                    ->color('primary')
                                    ->url(fn (?Asset $record) => $record?->nbh_document_path ? StoredFile::url($record->nbh_document_path) : null, true)
                                    ->visible(fn (?Asset $record): bool => filled($record?->nbh_document_path)),
                                TextEntry::make('sale_document_path')
                                    ->label(__('Dokumen Penjualan'))
                                    ->state('Lihat Dokumen')
                                    ->icon('heroicon-o-paper-clip')
                                    ->color('primary')
                                    ->url(fn (?Asset $record) => self::resolveDocumentUrl($record?->sale_document_path), true)
                                    ->visible(fn (?Asset $record): bool => filled($record?->sale_document_path)),
                            ]),
                        ]),
                ])->columnSpan(['default' => 1, 'lg' => 2])->extraAttributes(['class' => 'gais-fill-column']),

                Group::make([
                    Section::make('Status')
                        ->icon('heroicon-o-shield-check')
                        ->schema([
                            Grid::make(['default' => 2, 'lg' => 1])->schema([
                                TextEntry::make('condition_status_label')
                                    ->label(__('Status Aset'))
                                    ->badge()
                                    ->color(fn ($state, Asset $record): string => $record->condition_status_color ?? 'gray'),
                                TextEntry::make('nbh_status_label')
                                    ->label(__('Status NBH'))
                                    ->badge()
                                    ->color(fn ($state, Asset $record): string => $record->nbh_status_color ?? 'gray'),
                                TextEntry::make('validasi_status')
                                    ->label(__('Status Validasi'))
                                    ->badge()
                                    ->color(fn ($state): string => $state === 'Valid' ? 'success' : 'danger')
                                    ->state(fn (Asset $record): string => $record->checkValidRecipient() ? 'Valid' : 'Tidak Valid'),
                            ]),
                            Grid::make(['default' => 2, 'lg' => 1])
                                ->visible($hasNbh)
                                ->schema([
                                    TextEntry::make('nbh_reported_at')
                                        ->label(__('Tanggal Insiden'))
                                        ->date('d M Y')
                                        ->placeholder('-'),
                                    TextEntry::make('nbhResponsible.name')
                                        ->label(__('Penanggung Jawab'))
                                        ->placeholder('-'),
                                ]),
                            TextEntry::make('nbh_notes')
                                ->label(__('Catatan NBH'))
                                ->visible(fn (?Asset $record): bool => filled($record?->nbh_notes)),
                        ]),

                    Section::make('Penempatan')
                        ->icon('heroicon-o-map-pin')
                        ->schema([
                            Grid::make(['default' => 2, 'lg' => 1])->schema([
                                TextEntry::make('assetLocation.name')
                                    ->label(__('Lokasi Aset'))
                                    ->placeholder('-'),
                                TextEntry::make('recipient_display')
                                    ->label(__('Pemegang Aset'))
                                    ->weight(FontWeight::SemiBold)
                                    // Stok tidak punya pemegang; tampilkan badan usaha stoknya, bukan "-".
                                    ->state(fn (Asset $record): string => $record->recipient?->name
                                        ?? ($record->condition_status === AssetCondition::Available
                                            ? collect(['Stok', $record->recipientBusinessEntity?->name])->filter()->implode(' · ')
                                            : '-')),
                            ]),
                        ]),

                    Section::make('QR Code')
                        ->icon('heroicon-o-qr-code')
                        ->schema([
                            ImageEntry::make('qr_preview')
                                ->hiddenLabel()
                                ->state(fn (Asset $record): ?string => $record->qr
                                    ? 'data:image/png;base64,'.base64_encode(app(AssetQrService::class)->png($record->qr, 200))
                                    : null)
                                ->height(140)
                                ->alignCenter()
                                ->visible(fn (Asset $record): bool => (bool) $record->qr),
                            TextEntry::make('qr.id')
                                ->label('ID QR')
                                ->copyable()
                                ->placeholder('Belum ada QR'),
                            TextEntry::make('qr_public_url')
                                ->label('URL Scan')
                                ->state($qrUrl)
                                ->url($qrUrl, true)
                                ->color('primary')
                                ->size(TextSize::Small)
                                ->visible(fn (Asset $record): bool => (bool) $record->qr),
                        ]),
                ])->columnSpan(1)->extraAttributes(['class' => 'gais-fill-column']),
            ]);
    }

    /**
     * Atribut khusus untuk bagian "Atribut Khusus", tanpa Type yang sudah
     * tampil di Informasi Aset.
     *
     * @return \Illuminate\Support\Collection<int, AssetAttribute>
     */
    private static function detailAttributes(Asset $record): \Illuminate\Support\Collection
    {
        $record->loadMissing('attributes.customAttribute');

        return $record->attributes
            ->reject(fn (AssetAttribute $attribute): bool => $attribute->custom_attribute_id === CustomAssetAttribute::idForKey(CustomAssetAttribute::KEY_TYPE))
            ->values();
    }
}
