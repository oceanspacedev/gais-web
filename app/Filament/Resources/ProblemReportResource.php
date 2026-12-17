<?php

namespace App\Filament\Resources;

use App\Access\ScopesVisibleRecords;
use App\Enums\ProblemReportStatus;
use App\Exceptions\ItemRequestException;
use App\Filament\Resources\ProblemReportResource\Pages;
use App\Models\ProblemReport;
use App\Models\ProblemReportCategory;
use App\Models\User;
use App\Services\ProblemReportWorkflow;
use App\Support\LegacyUpload;
use App\Support\RelationSearch;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use pxlrbt\FilamentExcel\Actions\Tables\ExportBulkAction;
use pxlrbt\FilamentExcel\Exports\ExcelExport;

/**
 * Laporan gangguan ke GA (sumo: LAPOR GANGGUAN). Pelapor memilih lokasi/cakupan
 * dan melampirkan foto, PIC GA lokasi itu dikabari, GA memproses, pelapor
 * mengonfirmasi hasilnya.
 */
class ProblemReportResource extends Resource
{
    use ScopesVisibleRecords;

    protected static ?string $model = ProblemReport::class;

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-chat-bubble-left-ellipsis';

    protected static string|\UnitEnum|null $navigationGroup = 'Lapor Gangguan';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'code';

    public static function getModelLabel(): string
    {
        return __('Laporan Gangguan');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Laporan Gangguan');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = static::getEloquentQuery()->where('status', ProblemReportStatus::Pending->value)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function form(Schema $form): Schema
    {
        $viewer = auth()->user();
        $onBehalf = $viewer?->can('process', ProblemReport::class) ?? false;

        return $form
            ->columns(1)
            ->schema([
                Section::make('Laporan')
                    ->schema([
                        Select::make('user_id')
                            ->label('Pelapor')
                            ->relationship('user', 'name', fn (Builder $query): Builder => $query->orderBy('name'))
                            ->default($viewer?->id)
                            ->searchable()
                            ->preload(false)
                            ->required()
                            ->visible($onBehalf),
                        // Hanya lokasi aktif; selama GA belum mengisi satu pun, isian ini tidak ditanyakan.
                        Select::make('problem_report_category_id')
                            ->label('Lokasi / Cakupan')
                            ->helperText('Tempat atau cakupan gangguan; menentukan PIC GA yang dikabari begitu laporan dikirim.')
                            ->relationship('category', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->withoutTrashed()->active())
                            ->searchable()
                            ->preload()
                            ->required()
                            ->visible(fn (): bool => ProblemReportCategory::hasActive()),
                        TextInput::make('title')
                            ->label('Judul (opsional)')
                            ->placeholder('Contoh: Lampu kanopi depan mati')
                            ->maxLength(255),
                        Textarea::make('description')
                            ->label('Keterangan Gangguan')
                            ->placeholder('Contoh: Lampu kanopi depan mati 3 titik sejak Senin malam. Bohlam sudah dicoba diganti tetapi tetap mati, jadi area parkir gelap saat toko buka malam.')
                            // GA yang mencatat untuk karyawan lain tidak disapa "nama Anda": pelapornya orang yang ia pilih.
                            ->helperText(fn (): string => 'Tulis sekali dengan lengkap supaya GA tidak perlu bertanya ulang: apa yang rusak dan berapa banyak, titik tepatnya (ruangan, lantai, atau area), sejak kapan, dan dampaknya. '
                                .(ProblemReportCategory::hasActive()
                                    ? 'Lokasi dan '.($onBehalf ? 'nama pelapor' : 'nama Anda').' sudah tercatat, jadi tidak perlu ditulis lagi.'
                                    : 'Sebutkan juga lokasinya; '.($onBehalf ? 'nama pelapor' : 'nama Anda').' sudah tercatat.'))
                            ->rows(5)
                            ->required(),
                        FileUpload::make('photo_before')
                            ->label('Foto Gangguan / Kerusakan')
                            ->image()
                            ->directory(LegacyUpload::PROBLEM_REPORT_DIR)
                            ->maxSize(5120)
                            ->imagePreviewHeight('200')
                            ->required(),
                    ]),
            ]);
    }

    public static function infolist(Schema $infolist): Schema
    {
        // Kiri: data laporan, keterangan, hasil. Kanan: foto sebelum/sesudah.
        return $infolist
            ->columns(['default' => 1, 'lg' => 3])
            ->schema([
                Group::make([
                    Section::make('Informasi Laporan')
                        ->icon('heroicon-o-document-text')
                        ->schema([
                            Grid::make(['default' => 2, 'xl' => 3])->schema([
                                TextEntry::make('user.name')->label('Pelapor')->weight(FontWeight::SemiBold)
                                    ->helperText(fn (ProblemReport $record): ?string => $record->division?->name),
                                TextEntry::make('category.name')->label('Lokasi / Cakupan')->placeholder('-'),
                                TextEntry::make('reported_at')->label('Dilaporkan')->dateTime('d M Y, H:i'),
                                TextEntry::make('status')->label('Status')->badge(),
                                TextEntry::make('client_status')->label('Konfirmasi Pelapor')
                                    ->state(fn (ProblemReport $record): string => $record->isConfirmed() ? 'Selesai' : 'Menunggu')
                                    ->badge()
                                    ->color(fn (ProblemReport $record): string => $record->isConfirmed() ? 'success' : 'warning'),
                                TextEntry::make('scheduled_at')->label('Jadwal Pengerjaan')->date('d M Y')->placeholder('-'),
                            ]),
                        ]),

                    Section::make('Keterangan Gangguan')
                        ->icon('heroicon-o-exclamation-triangle')
                        ->schema([
                            TextEntry::make('title')->label('Judul')->weight(FontWeight::SemiBold)
                                ->visible(fn (ProblemReport $record): bool => filled($record->title)),
                            TextEntry::make('description')->label('Keterangan')->placeholder('-'),
                        ]),

                    // Baru tampil setelah ada yang mengerjakan; isian kosong disembunyikan.
                    Section::make('Hasil Pengerjaan')
                        ->icon('heroicon-o-wrench-screwdriver')
                        ->visible(fn (ProblemReport $record): bool => filled($record->result_desc) || filled($record->review_user) || filled($record->closed_by_user_id))
                        ->schema([
                            TextEntry::make('closedBy.name')->label('Ditutup Oleh')
                                ->visible(fn (ProblemReport $record): bool => filled($record->closed_by_user_id)),
                            TextEntry::make('result_desc')->label('Hasil Pengerjaan')
                                ->visible(fn (ProblemReport $record): bool => filled($record->result_desc)),
                            TextEntry::make('review_user')->label('Ulasan Pelapor')
                                ->visible(fn (ProblemReport $record): bool => filled($record->review_user)),
                        ]),
                ])->columnSpan(['default' => 1, 'lg' => 2])->extraAttributes(['class' => 'gais-fill-column']),

                Group::make([
                    Section::make('Foto')
                        ->icon('heroicon-o-photo')
                        ->schema([
                            ImageEntry::make('photo_before')->label('Sebelum')->disk('public')
                                ->state(fn (ProblemReport $record): ?string => LegacyUpload::path(LegacyUpload::PROBLEM_REPORT_DIR, $record->photo_before))
                                ->url(fn (ProblemReport $record): ?string => LegacyUpload::url(LegacyUpload::PROBLEM_REPORT_DIR, $record->photo_before), true)
                                ->height(220)
                                ->placeholder('Tidak ada foto'),
                            ImageEntry::make('photo_after')->label('Sesudah')->disk('public')
                                ->state(fn (ProblemReport $record): ?string => LegacyUpload::path(LegacyUpload::PROBLEM_REPORT_DIR, $record->photo_after))
                                ->url(fn (ProblemReport $record): ?string => LegacyUpload::url(LegacyUpload::PROBLEM_REPORT_DIR, $record->photo_after), true)
                                ->height(220)
                                ->placeholder('Belum ada'),
                        ]),
                ])->columnSpan(1)->extraAttributes(['class' => 'gais-fill-column']),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['user', 'division', 'category', 'closedBy']))
            ->columns([
                TextColumn::make('code')->label('Kode')->searchable()->sortable()->badge()->color('primary'),
                TextColumn::make('user.name')->label('Pelapor')->searchable(query: RelationSearch::on('user', 'name'))->sortable()->description(fn (ProblemReport $record): ?string => $record->division?->name),
                TextColumn::make('category.name')->label('Lokasi / Cakupan')->sortable()->placeholder('-'),
                TextColumn::make('description')->label('Keterangan')->limit(50)->wrap()->toggleable(),
                TextColumn::make('reported_at')->label('Dilaporkan')->dateTime('d/m/Y H:i')->sortable(),
                TextColumn::make('scheduled_at')->label('Jadwal')->date('d/m/Y')->placeholder('-')->toggleable(),
                TextColumn::make('status')->label('Status')->badge()->sortable(),
                TextColumn::make('client_status')->label('Konfirmasi')
                    ->state(fn (ProblemReport $record): string => $record->isConfirmed() ? 'Selesai' : 'Menunggu')
                    ->badge()
                    ->color(fn (ProblemReport $record): string => $record->isConfirmed() ? 'success' : 'warning'),
                TextColumn::make('closedBy.name')->label('Ditutup Oleh')->placeholder('-')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('reported_at', 'desc')
            ->filters([
                TrashedFilter::make(),
                SelectFilter::make('problem_report_category_id')->label('Lokasi / Cakupan')->options(fn (): array => ProblemReportCategory::filterOptions()),
                SelectFilter::make('status')->label('Status')->options(ProblemReportStatus::class),
                SelectFilter::make('client_status')->label('Konfirmasi')->options([0 => 'Menunggu', 1 => 'Selesai']),
                Filter::make('reported_at')
                    ->form([
                        DatePicker::make('from')->label('Dari tanggal')->native(false),
                        DatePicker::make('until')->label('Sampai tanggal')->native(false),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, string $from) => $q->whereDate('reported_at', '>=', $from))
                        ->when($data['until'] ?? null, fn (Builder $q, string $until) => $q->whereDate('reported_at', '<=', $until))),
            ])
            ->recordActions([
                RestoreAction::make(),
                ViewAction::make(),
                ActionGroup::make([
                    ...static::workflowActions(),
                    DeleteAction::make(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    RestoreBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    ExportBulkAction::make()
                        ->label('Ekspor Excel')
                        ->exports([
                            ExcelExport::make('gangguan')->fromTable()->withFilename('laporan-gangguan-'.now()->format('Ymd-His')),
                        ])
                        ->visible(fn (): bool => auth()->user()?->can('export', ProblemReport::class) ?? false),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * @return list<Action>
     */
    public static function workflowActions(): array
    {
        $workflow = app(ProblemReportWorkflow::class);
        $user = fn (): ?User => auth()->user();

        $actions = [
            Action::make('process')
                ->label('Proses (GA)')
                ->icon('heroicon-o-wrench-screwdriver')
                ->color('info')
                ->modalHeading('Proses laporan gangguan')
                ->modalWidth('lg')
                ->visible(fn (ProblemReport $record) => ($user()?->can('process', ProblemReport::class) ?? false)
                    && (! $record->status->isFinal() || ! $record->isConfirmed()))
                ->schema(fn (ProblemReport $record): array => [
                    Radio::make('status')->label('Status')->options(ProblemReportStatus::class)->default($record->status->value)->required(),
                    DatePicker::make('scheduled_at')->label('Jadwal Pengerjaan')->default($record->scheduled_at)->native(false),
                    FileUpload::make('photo_after')->label('Foto Hasil')->image()->directory(LegacyUpload::PROBLEM_REPORT_DIR)->maxSize(5120),
                    Textarea::make('result_desc')->label('Hasil Pengerjaan')->default($record->result_desc)->rows(3),
                ])
                ->action(function (ProblemReport $record, array $data) use ($workflow, $user): void {
                    static::runWorkflow(fn () => $workflow->process(
                        $record,
                        $user(),
                        ($data['status'] instanceof ProblemReportStatus ? $data['status'] : ProblemReportStatus::from($data['status'])),
                        filled($data['scheduled_at'] ?? null) ? Carbon::parse($data['scheduled_at']) : null,
                        $data['photo_after'] ?? null,
                        $data['result_desc'] ?? null,
                    ), 'Laporan diperbarui.');
                }),

            Action::make('confirm')
                ->label('Konfirmasi Selesai')
                ->icon('heroicon-o-hand-thumb-up')
                ->color('success')
                ->modalHeading('Konfirmasi gangguan sudah selesai?')
                ->modalWidth('md')
                ->visible(fn (ProblemReport $record) => $record->isOwnedBy($user())
                    && $record->status === ProblemReportStatus::Closed
                    && ! $record->isConfirmed())
                ->schema([
                    Textarea::make('review_user')->label('Ulasan (opsional)')->rows(2),
                ])
                ->action(fn (ProblemReport $record, array $data) => static::runWorkflow(
                    fn () => $workflow->confirm($record, $user(), $data['review_user'] ?? null),
                    'Terima kasih, laporan ditandai selesai.',
                )),
        ];

        return $actions;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProblemReports::route('/'),
            'create' => Pages\CreateProblemReport::route('/create'),
            'view' => Pages\ViewProblemReport::route('/{record}'),
        ];
    }

    private static function runWorkflow(callable $callback, string $successMessage): void
    {
        try {
            $callback();
            Notification::make()->title($successMessage)->success()->send();
        } catch (ItemRequestException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
        }
    }
}
