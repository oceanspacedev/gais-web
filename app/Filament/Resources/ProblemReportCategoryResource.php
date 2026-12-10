<?php

namespace App\Filament\Resources;

use App\Access\ScopesVisibleRecords;
use App\Filament\Resources\ProblemReportCategoryResource\Pages;
use App\Models\ProblemReportCategory;
use App\Models\User;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Validation\Rules\Unique;

/**
 * Master lokasi / cakupan laporan gangguan (dulu "Jenis Gangguan") beserta
 * PIC GA-nya. PIC dipilih di sini supaya bisa diganti kapan saja dan berbeda
 * per lokasi, mis. lokasi badan usaha yang punya GA sendiri. Yang nonaktif
 * (termasuk jenis gangguan lama) tidak ditawarkan ke pelapor.
 */
class ProblemReportCategoryResource extends Resource
{
    use ScopesVisibleRecords;

    protected static ?string $model = ProblemReportCategory::class;

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-map-pin';

    protected static string|\UnitEnum|null $navigationGroup = 'Lapor Gangguan';

    protected static ?int $navigationSort = 2;

    public static function getModelLabel(): string
    {
        return __('Lokasi / Cakupan');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Lokasi / Cakupan');
    }

    public static function form(Schema $form): Schema
    {
        return $form
            ->columns(1)
            ->schema([
                TextInput::make('name')
                    ->label('Nama lokasi / cakupan')
                    ->placeholder('mis. Head Office Tuparev, Toko CS Jatiwangi 1, Gudang Semarang')
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule): Unique => $rule->whereNull('deleted_at')),

                Select::make('pics')
                    ->label('PIC (GA)')
                    ->hint(fn (?ProblemReportCategory $record): ?string => static::hiddenPicHint($record))
                    ->helperText('Dikabari setiap ada laporan baru di lokasi/cakupan ini, sebatas badan usaha yang bisa mereka akses. Pilihannya pengguna yang diberi izin memproses laporan gangguan di menu Peran. Bila dikosongkan, laporan dialihkan ke PIC lokasi lain.')
                    ->relationship(
                        'pics',
                        'name',
                        modifyQueryUsing: fn (Builder $query, ?ProblemReportCategory $record): Builder => ProblemReportCategory::constrainPicCandidates($query, auth()->user(), $record)
                            ->with('businessEntity')
                            ->orderBy($query->qualifyColumn('name')),
                    )
                    ->getOptionLabelFromRecordUsing(fn (User $record): string => static::picLabel($record))
                    ->multiple()
                    ->searchable()
                    ->preload(),

                Toggle::make('is_active')
                    ->label('Aktif')
                    ->helperText('Lokasi nonaktif tidak muncul saat membuat laporan; laporan lamanya tetap menampilkan namanya.')
                    ->default(true),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // Nama PIC di luar badan usaha yang bisa dilihat viewer tidak ditampilkan, hanya dihitung.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['pics' => function (BelongsToMany $pics): void {
                    UserResource::scopeToViewer($pics->getQuery(), auth()->user())->orderBy('users.name');
                }])
                ->withCount('pics'))
            ->columns([
                TextColumn::make('name')
                    ->label('Nama')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('pic_names')
                    ->label('PIC (GA)')
                    ->state(fn (ProblemReportCategory $record): array => static::picNames($record))
                    ->badge()
                    ->color('info')
                    ->wrap()
                    ->placeholder('Belum ada PIC'),

                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),

                TextColumn::make('reports_count')
                    ->label('Laporan')
                    ->counts('reports')
                    ->badge()
                    ->color('gray'),

                TextColumn::make('updated_at')
                    ->label('Diubah')
                    ->since()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            // Yang nonaktif (termasuk jenis gangguan lama) di bawah, supaya tidak menyela lokasi yang dipakai.
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('is_active')->orderBy('name'))
            ->filters([
                TrashedFilter::make(),
                TernaryFilter::make('is_active')
                    ->label('Aktif'),
            ])
            ->recordActions([
                RestoreAction::make(),
                EditAction::make()
                    ->slideOver()
                    ->modalWidth('md'),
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

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageProblemReportCategories::route('/'),
        ];
    }

    /**
     * Badan usaha ikut ditulis karena GA dengan nama mirip ada di beberapa badan usaha.
     */
    protected static function picLabel(User $user): string
    {
        $entity = $user->businessEntity?->name;

        return filled($entity) ? "{$user->name} ({$entity})" : (string) $user->name;
    }

    /**
     * Nama PIC yang boleh dilihat viewer, ditambah jumlah PIC di luar jangkauannya.
     *
     * @return list<string>
     */
    protected static function picNames(ProblemReportCategory $category): array
    {
        $names = $category->pics->pluck('name')->all();
        $hidden = (int) $category->pics_count - count($names);

        return $hidden > 0 ? [...$names, "+{$hidden} di luar akses Anda"] : $names;
    }

    /**
     * PIC di luar jangkauan viewer tidak tampil di isian, tetapi tetap terpasang
     * saat form disimpan; tanpa keterangan ini isian yang kosong terbaca
     * seolah-olah lokasinya belum punya PIC.
     */
    protected static function hiddenPicHint(?ProblemReportCategory $category): ?string
    {
        if (! $category?->exists) {
            return null;
        }

        $hidden = $category->pics()->count() - UserResource::scopeToViewer($category->pics()->getQuery(), auth()->user())->count();

        return $hidden > 0 ? "{$hidden} PIC di luar akses Anda tetap terpasang" : null;
    }
}
