<?php

namespace App\Filament\Resources;

use App\Access\ScopesVisibleRecords;
use App\Filament\Resources\UserResource\Pages;
use App\Filament\Resources\UserResource\RelationManagers\AssetTransfersRelationManager;
use App\Filament\Resources\UserResource\RelationManagers\HeldAssetsRelationManager;
use App\Filament\Resources\UserResource\RelationManagers\ItemRequestApprovalsRelationManager;
use App\Filament\Resources\UserResource\RelationManagers\ItemRequestsRelationManager;
use App\Filament\Resources\UserResource\RelationManagers\ProblemReportsRelationManager;
use App\Models\BusinessEntity;
use App\Models\Division;
use App\Models\JobTitle;
use App\Models\User;
use App\Support\PhoneNumber;
use App\Support\RelationSearch;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use STS\FilamentImpersonate\Actions\Impersonate;

class UserResource extends Resource
{
    use ScopesVisibleRecords;

    protected static ?string $model = User::class;

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-users';

    protected static string|\UnitEnum|null $navigationGroup = 'Organisasi';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $form): Schema
    {
        $canManageAccess = Auth::user()->can('manageAccess', User::class);
        // Query role yang bisa diberikan cukup sekali per render; Select memanggilnya berulang.
        $assignableRoleIds = null;
        $assignable = function () use (&$assignableRoleIds): array {
            return $assignableRoleIds ??= static::assignableRoleIds();
        };
        $lockedByRecord = [];
        $hasUnassignableRole = function (?User $record) use ($assignable, &$lockedByRecord): bool {
            return $lockedByRecord[$record?->getKey() ?? 0] ??= static::hasUnassignableRole($record, $assignable());
        };

        // User dari Talenta (punya Employee ID) memakai Talenta sebagai sumber data
        // identitasnya: field berikut dikunci dan hanya berubah lewat import JSON Talenta.
        $fromTalenta = fn (?User $record): bool => static::isSyncedFromTalenta($record);
        $talentaHint = fn (?User $record): ?string => static::isSyncedFromTalenta($record)
            ? 'Mengikuti Talenta. Ubah di Talenta lalu import ulang JSON Talenta.'
            : null;

        return $form
            ->schema([
                // 3 isian per baris di desktop supaya form tidak memanjang.
                Section::make('Informasi Pengguna')
                    ->columns(['default' => 1, 'md' => 2, 'lg' => 3])
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255)
                            ->disabled($fromTalenta)
                            ->helperText($talentaHint),
                        Select::make('business_entity_id')
                            ->options(fn (): array => static::businessEntityOptions())
                            ->label(__('Business Entity'))
                            ->searchable()
                            // Scoped admins must place every new user inside an entity they can
                            // reach, otherwise the record would vanish from their own list.
                            ->required(fn (string $operation): bool => $operation === 'create' && ! static::viewerHasUnrestrictedAccess())
                            ->in(fn (): array => array_keys(static::businessEntityOptions()))
                            ->disabled($fromTalenta)
                            ->helperText($talentaHint),
                        Select::make('job_title_id')
                            ->options(JobTitle::all()->pluck('title', 'id'))
                            ->label('Job Title')
                            ->searchable()
                            ->disabled($fromTalenta)
                            ->helperText($talentaHint),
                        TextInput::make('employee_id')
                            ->label('Employee ID')
                            ->maxLength(64)
                            ->unique(User::class, 'employee_id', ignoreRecord: true)
                            ->disabled($fromTalenta)
                            ->helperText($talentaHint),
                        // Tanpa preload: opsi baru diambil saat dicari, jadi halaman user tetap
                        // terbuka walau tabel divisi belum ada (lihat PhoneOtpLoginTest).
                        Select::make('division_id')
                            ->label('Divisi')
                            ->relationship('division', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->withoutTrashed())
                            ->searchable()
                            ->preload(false),
                        Select::make('approver_user_id')
                            ->label('Atasan (approver pengajuan barang)')
                            ->relationship('approver', 'name', fn (Builder $query, ?User $record): Builder => $query
                                ->when($record, fn (Builder $q) => $q->whereKeyNot($record->id))
                                ->orderBy('name'))
                            ->searchable()
                            ->preload(false),
                        TextInput::make('whatsapp_number')
                            ->label('Nomor WhatsApp')
                            ->tel()
                            ->placeholder('081234567890')
                            ->disabled($fromTalenta)
                            // Penjelasan umum di ikon (i); teks di bawah hanya untuk kunci Talenta.
                            ->helperText($talentaHint)
                            ->hintIcon('heroicon-o-information-circle', tooltip: 'Dipakai untuk pengingat aset via WhatsApp dan login OTP. Kosongkan untuk menonaktifkan login WhatsApp.')
                            ->afterStateHydrated(function (TextInput $component, ?User $record) use ($canManageAccess): void {
                                if ($canManageAccess && $record && blank($record->whatsapp_number) && filled($record->whatsapp_login_number)) {
                                    $component->state($record->whatsapp_login_number);
                                }
                            })
                            ->mutateStateForValidationUsing(fn ($state) => PhoneNumber::canonical($state) ?? $state)
                            ->rules($canManageAccess ? ['nullable', 'regex:/^[1-9][0-9]{9,14}$/D'] : ['nullable'])
                            ->unique(User::class, 'whatsapp_login_number', ignoreRecord: true)
                            ->dehydrateStateUsing(fn ($state) => filled($state) ? preg_replace('/[^\d+]/', '', (string) $state) : null)
                            ->maxLength(32),
                        TextInput::make('whatsapp_login_number')
                            ->hidden()
                            ->dehydrated(false),
                    ]),
                Section::make('Akses & Keamanan')
                    ->columns(['default' => 1, 'md' => 2, 'lg' => 3])
                    ->schema([
                        TextInput::make('username')
                            ->maxLength(255)
                            ->unique(User::class, 'username', ignoreRecord: true)
                            ->visible($canManageAccess),
                        TextInput::make('email')
                            ->email()
                            ->maxLength(255)
                            ->unique(User::class, 'email', ignoreRecord: true)
                            ->rules(['not_regex:/[\r\n]/'])
                            ->disabled($fromTalenta)
                            ->helperText($talentaHint)
                            ->visible($canManageAccess),
                        TextInput::make('password')
                            ->password()
                            ->dehydrateStateUsing(fn ($state) => Hash::make($state))
                            ->dehydrated(fn ($state) => filled($state))
                            ->maxLength(255)
                            ->visible($canManageAccess),
                        DateTimePicker::make('email_verified_at')
                            ->label('Email Verified At')
                            ->visible($canManageAccess),
                        // Hanya role yang bisa diberikan viewer yang bisa dipilih. Role user
                        // yang di luar itu tetap tampil tetapi terkunci (lihat syncAssignableRoles).
                        Select::make('roles')
                            ->label('Roles')
                            ->relationship('roles', 'name', fn (Builder $query, ?User $record): Builder => $query->whereKey([
                                ...$assignable(),
                                ...($record?->roles->modelKeys() ?? []),
                            ]))
                            ->disabled(fn (?User $record): bool => $hasUnassignableRole($record))
                            ->helperText(fn (?User $record): ?string => $hasUnassignableRole($record)
                                ? 'Role user ini memberi akses yang tidak Anda miliki, jadi tidak bisa Anda ubah.'
                                : null)
                            ->saveRelationshipsUsing(fn (User $record, $state) => static::syncAssignableRoles($record, array_filter((array) $state)))
                            ->preload()
                            ->searchable()
                            ->columnSpan(['md' => 2])
                            ->visible($canManageAccess),
                        // Untuk akun bersama toko/divisi yang sudah digantikan akun pribadi
                        // karyawannya: riwayatnya tetap, tetapi tidak bisa dipakai login lagi.
                        Toggle::make('login_disabled')
                            ->label('Nonaktifkan login')
                            ->helperText('Akun tidak bisa login dengan cara apa pun; riwayat pengajuan dan laporannya tetap ada.')
                            ->afterStateHydrated(fn (Toggle $component, ?User $record) => $component->state($record?->isLoginDisabled() ?? false))
                            ->disabled(fn (?User $record): bool => $record !== null && $record->is(Auth::user()))
                            ->columnSpanFull()
                            ->visible($canManageAccess),
                    ])->visible($canManageAccess),
                // Izin sendiri, terpisah dari "Kelola Akses": pemegangnya belum tentu
                // boleh mengubah username, password, atau role.
                Section::make('Akses Badan Usaha')
                    ->schema([
                        Toggle::make('access_all_business_entities')
                            ->label('Akses semua badan usaha')
                            ->helperText('Termasuk badan usaha yang dibuat nanti. Matikan untuk membatasi ke badan usaha asal dan yang dicentang di bawah.')
                            ->live(),
                        CheckboxList::make('accessibleBusinessEntities')
                            ->label('Akses Badan Usaha')
                            ->relationship('accessibleBusinessEntities', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->withoutTrashed())
                            ->helperText('Badan usaha asal pengguna selalu termasuk. Centang badan usaha lain yang boleh dilihat dan dikelola pengguna ini.')
                            ->searchable()
                            ->bulkToggleable()
                            ->columns([
                                'default' => 1,
                                'sm' => 2,
                                'lg' => 3,
                                'xl' => 4,
                            ])
                            ->visible(fn (Get $get): bool => ! $get('access_all_business_entities')),
                    ])->visible(fn (): bool => static::viewerMayManageBusinessEntityAccess()),
            ]);
    }

    public static function table(Table $table): Table
    {
        $canManageAccess = Auth::user()->can('manageAccess', User::class);

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['roles', 'permissions', 'businessEntity', 'accessibleBusinessEntities', 'approver']))
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('businessEntity.name')
                    ->translateLabel('Business Entity')
                    ->badge()
                    ->color(fn ($record) => $record->businessEntity?->color)
                    ->getStateUsing(fn ($record) => $record->businessEntity?->name)
                    ->toggleable(),
                TextColumn::make('business_entity_access')
                    ->label(__('Business Entity Access'))
                    ->badge()
                    ->color('gray')
                    ->getStateUsing(fn (User $record): array => static::businessEntityAccessLabels($record))
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('jobTitle.title')->translateLabel()->sortable()->searchable(query: RelationSearch::on('jobTitle', 'title'))->toggleable(),
                TextColumn::make('division.name')
                    ->label('Divisi')
                    ->placeholder('-')
                    ->description(fn (User $record): ?string => $record->isLoginDisabled() ? 'Login dinonaktifkan' : null)
                    ->toggleable(),
                TextColumn::make('approver.name')
                    ->label('Atasan')
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('employee_id')
                    ->label('Employee ID')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('whatsapp_number')
                    ->label('WhatsApp')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('roles.name')
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible($canManageAccess),
            ])
            ->filters([
                SelectFilter::make('businessEntity')
                    ->relationship(
                        'businessEntity',
                        'name',
                        fn (Builder $query): Builder => static::viewer()->limitToAccessibleBusinessEntities($query, 'business_entities.id'),
                    )
                    ->label(__('Business Entity'))
                    ->searchable()
                    ->preload(),
                SelectFilter::make('jobTitle')
                    ->relationship('jobTitle', 'title', modifyQueryUsing: fn (Builder $query): Builder => $query->withoutTrashed())
                    ->label('Job Title')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('division')
                    ->relationship('division', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->withoutTrashed())
                    ->label('Divisi')
                    ->searchable(),
                TernaryFilter::make('has_division')
                    ->label('Punya divisi')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('division_id'),
                        false: fn (Builder $query): Builder => $query->whereNull('division_id'),
                    ),
                TernaryFilter::make('login_disabled')
                    ->label('Login dinonaktifkan')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('login_disabled_at'),
                        false: fn (Builder $query): Builder => $query->whereNull('login_disabled_at'),
                    )
                    ->visible($canManageAccess),
                SelectFilter::make('roles')
                    ->relationship('roles', 'name')
                    ->label('Roles')
                    ->searchable()
                    ->preload()
                    ->visible($canManageAccess),
            ])
            ->defaultSort('created_at', 'desc')
            ->persistFiltersInSession()
            ->persistSearchInSession()
            ->persistSortInSession()
            ->columnToggleFormColumns(2)
            ->recordActions([
                Impersonate::make()
                    ->requiresConfirmation()
                    ->modalHeading(fn (User $record): string => __('filament-impersonate::action.modal_heading', ['name' => filament()->getUserName($record)]))
                    ->modalDescription(__('filament-impersonate::action.modal_description'))
                    ->modalSubmitActionLabel(__('filament-impersonate::action.modal_submit'))
                    ->redirectTo(fn (): string => filament()->getUrl())
                    ->backTo(fn (): string => static::getUrl('index')),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    // Talenta hanya tahu organisasi (mis. RETAIL STORE), bukan tokonya:
                    // karyawan satu toko dipilih lalu ditempatkan sekaligus.
                    BulkAction::make('setDivision')
                        ->label('Atur divisi/toko')
                        ->icon('heroicon-o-building-storefront')
                        ->schema([
                            Select::make('division_id')
                                ->label('Divisi')
                                ->options(fn (): array => Division::query()->orderBy('name')->pluck('name', 'id')->all())
                                ->searchable()
                                ->required(),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            $records
                                ->filter(fn (User $record): bool => Auth::user()->can('update', $record))
                                ->each(fn (User $record) => $record->update(['division_id' => $data['division_id']]));
                        })
                        ->deselectRecordsAfterCompletion()
                        ->successNotificationTitle('Divisi diperbarui'),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            HeldAssetsRelationManager::class,
            AssetTransfersRelationManager::class,
            ItemRequestsRelationManager::class,
            ItemRequestApprovalsRelationManager::class,
            ProblemReportsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
            'view' => Pages\ViewUser::route('/{record}'),
        ];
    }

    /**
     * Employee ID hanya datang dari Talenta, jadi user yang memilikinya
     * datanya disinkronkan dari import JSON Talenta.
     */
    public static function isSyncedFromTalenta(?User $user): bool
    {
        return $user?->exists === true && filled($user->getOriginal('employee_id'));
    }

    protected static function viewer(): User
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            abort(403);
        }

        return $user;
    }

    protected static function viewerHasUnrestrictedAccess(): bool
    {
        return static::viewer()->hasUnrestrictedBusinessEntityAccess();
    }

    /**
     * Akses yang diberikan tidak boleh melebihi milik pemberi, jadi pemegang
     * "Kelola Akses Badan Usaha" juga harus tidak dibatasi badan usaha.
     */
    protected static function viewerMayManageBusinessEntityAccess(): bool
    {
        $viewer = static::viewer();

        return $viewer->can('manageBusinessEntityAccess', User::class)
            && $viewer->hasUnrestrictedBusinessEntityAccess();
    }

    /**
     * Role yang semua permission-nya juga dimiliki viewer, supaya tidak ada
     * yang bisa memberi (termasuk ke dirinya sendiri) akses melebihi miliknya.
     *
     * @return list<int>
     */
    public static function assignableRoleIds(): array
    {
        $viewerPermissionIds = static::viewer()->getAllPermissions()->modelKeys();

        return Role::query()
            ->whereDoesntHave('permissions', fn (Builder $query): Builder => $query->whereKeyNot($viewerPermissionIds))
            ->pluck('id')
            ->all();
    }

    /**
     * @param  list<int>|null  $assignableRoleIds
     */
    protected static function hasUnassignableRole(?User $user, ?array $assignableRoleIds = null): bool
    {
        return $user?->exists
            && $user->roles()->whereKeyNot($assignableRoleIds ?? static::assignableRoleIds())->exists();
    }

    /**
     * Pilihan role hanya berlaku untuk role yang bisa diberikan viewer; role
     * user yang di luar itu dipertahankan.
     *
     * @param  array<int|string>  $roleIds
     */
    public static function syncAssignableRoles(User $user, array $roleIds): void
    {
        $assignable = static::assignableRoleIds();
        $chosen = array_intersect(array_map('intval', $roleIds), $assignable);
        $kept = $user->roles()->whereKeyNot($assignable)->pluck('roles.id')->all();

        $user->syncRoles(Role::query()->whereKey([...$chosen, ...$kept])->get());
    }

    /**
     * Badges describing every business entity a user can reach.
     *
     * @return list<string>
     */
    protected static function businessEntityAccessLabels(User $user): array
    {
        if ($user->hasUnrestrictedBusinessEntityAccess()) {
            return ['Semua badan usaha'];
        }

        return $user->effectiveBusinessEntities()->pluck('name')->all();
    }

    /**
     * Business entities the current viewer may assign to a user.
     *
     * @return array<int, string>
     */
    protected static function businessEntityOptions(): array
    {
        return static::viewer()
            ->limitToAccessibleBusinessEntities(BusinessEntity::query()->orderBy('name'), 'business_entities.id')
            ->pluck('name', 'id')
            ->all();
    }

    public static function getModelLabel(): string
    {
        return __('User');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Users');
    }

    public static function infolist(Schema $infolist): Schema
    {
        $canManageAccess = Auth::user()?->can('manageAccess', User::class) ?? false;

        // Satu kotak selebar layar, 4 isian per baris; nama sudah jadi judul halaman.
        return $infolist
            ->columns(1)
            ->schema([
                Section::make('Informasi Pengguna')
                    ->icon('heroicon-o-user')
                    ->schema([
                        Grid::make(['default' => 2, 'lg' => 4])->schema([
                            TextEntry::make('email')->label('Email')->placeholder('-'),
                            TextEntry::make('whatsapp_number')->label('Nomor WhatsApp')->placeholder('-'),
                            TextEntry::make('employee_id')->label('Employee ID')->placeholder('-'),
                            TextEntry::make('username')->label('Username')->placeholder('-')->visible($canManageAccess),
                            TextEntry::make('businessEntity.name')->label('Badan Usaha')->placeholder('-'),
                            TextEntry::make('jobTitle.title')->label('Jabatan')->placeholder('-'),
                            TextEntry::make('division.name')->label('Divisi')->placeholder('-'),
                            TextEntry::make('approver.name')->label('Atasan (approver pengajuan)')->placeholder('-'),
                            TextEntry::make('roles.name')->label('Roles')->badge()->placeholder('-')
                                ->columnSpan(['default' => 2])
                                ->visible($canManageAccess),
                            TextEntry::make('created_at')->label('Dibuat')->dateTime('d M Y, H:i'),
                            TextEntry::make('business_entity_access')
                                ->label('Akses Badan Usaha')
                                ->badge()
                                ->color('gray')
                                ->state(fn (User $record): array => static::businessEntityAccessLabels($record))
                                ->placeholder('-')
                                ->columnSpanFull(),
                        ]),
                    ]),
            ]);
    }
}
