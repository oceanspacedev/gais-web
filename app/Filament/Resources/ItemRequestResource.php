<?php

namespace App\Filament\Resources;

use App\Access\ScopesVisibleRecords;
use App\Enums\ItemRequestApprovalType;
use App\Enums\ItemRequestClientStatus;
use App\Enums\ItemRequestExecutorDecision;
use App\Exceptions\ItemRequestException;
use App\Filament\Resources\ItemRequestResource\Pages;
use App\Filament\Resources\ItemRequestResource\RelationManagers\DetailsRelationManager;
use App\Models\ItemRequest;
use App\Models\ItemRequestApproval;
use App\Models\ItemRequestType;
use App\Models\Product;
use App\Models\User;
use App\Services\ItemRequestWorkflow;
use App\Support\LegacyUpload;
use App\Support\RelationSearch;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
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
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use pxlrbt\FilamentExcel\Actions\Tables\ExportBulkAction;
use pxlrbt\FilamentExcel\Exports\ExcelExport;

/**
 * Pengajuan barang (sumo: menu PENGAJUAN). Alur per tahap ada di
 * ItemRequestWorkflow; siapa melihat apa ada di ItemRequest::visibility().
 */
class ItemRequestResource extends Resource
{
    use ScopesVisibleRecords;

    protected static ?string $model = ItemRequest::class;

    protected static \BackedEnum|string|null $navigationIcon = 'heroicon-o-shopping-cart';

    protected static string|\UnitEnum|null $navigationGroup = 'Pengajuan Barang';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'request_code';

    public static function getModelLabel(): string
    {
        return __('Pengajuan Barang');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Pengajuan Barang');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = static::getEloquentQuery()->where('client_status', ItemRequestClientStatus::Waiting->value)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function form(Schema $form): Schema
    {
        $viewer = auth()->user();
        $canPickApplicant = $viewer?->can('changeApplicant', ItemRequest::class) ?? false;

        return $form
            ->columns(1)
            ->schema([
                Section::make('Pengajuan')
                    ->schema([
                        Select::make('user_id')
                            ->label('Pemohon')
                            ->relationship('user', 'name', fn (Builder $query): Builder => $query->orderBy('name'))
                            ->getOptionLabelFromRecordUsing(fn (User $record): string => $record->division ? "{$record->name} ({$record->division->name})" : $record->name)
                            ->default($viewer?->id)
                            ->searchable()
                            ->preload(false)
                            ->required()
                            ->live()
                            ->visible($canPickApplicant),

                        Select::make('item_request_type_id')
                            ->label('Tipe Pengajuan')
                            ->options(fn (Get $get, string $operation): array => static::typeOptions($get('user_id'), $operation))
                            ->helperText('Tipe yang kuota pengajuan terbukanya sudah penuh tidak ditampilkan.')
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                                $items = $get('items');

                                if (! is_array($items)) {
                                    return;
                                }

                                $allowedLookup = array_fill_keys(array_map('intval', array_keys(static::productOptions($state))), true);
                                $changed = false;

                                foreach ($items as $key => $item) {
                                    if (is_array($item) && filled($item['product_id'] ?? null) && ! isset($allowedLookup[(int) $item['product_id']])) {
                                        $items[$key]['product_id'] = null;
                                        $changed = true;
                                    }
                                }

                                if ($changed) {
                                    $set('items', $items);
                                }
                            })
                            ->disabled(fn (string $operation): bool => $operation === 'edit'),

                        FileUpload::make('request_file')
                            ->label('File Persetujuan Atasan')
                            ->helperText('1) Unduh template DOCX, 2) isi dan minta tanda tangan atasan, 3) unggah hasilnya dalam bentuk PDF (maks. 5 MB).')
                            ->hintAction(
                                Action::make('downloadApprovalTemplate')
                                    ->label('Unduh Template (DOCX)')
                                    ->icon('heroicon-m-arrow-down-tray')
                                    ->url(asset('templates/form-persetujuan-atasan.docx'))
                                    ->extraAttributes(['download' => 'Form Persetujuan Atasan.docx']),
                            )
                            ->directory(LegacyUpload::REQUEST_DIR)
                            ->acceptedFileTypes(['application/pdf'])
                            ->maxSize(5120)
                            ->openable()
                            ->required(fn (Get $get): bool => static::typeRequires($get('item_request_type_id'), 'requires_attachment'))
                            ->visible(fn (Get $get): bool => static::typeRequires($get('item_request_type_id'), 'requires_attachment')),

                        FileUpload::make('request_file_2')
                            ->label('File Tambahan (opsional)')
                            ->helperText('Foto, PDF, atau Excel (JPG, PNG, PDF, XLSX, XLS, maks. 5 MB).')
                            ->directory(LegacyUpload::REQUEST_DIR)
                            ->acceptedFileTypes([
                                'image/jpeg',
                                'image/png',
                                'application/pdf',
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                'application/vnd.ms-excel',
                            ])
                            ->maxSize(5120)
                            ->openable()
                            ->visible(fn (Get $get): bool => static::typeRequires($get('item_request_type_id'), 'requires_attachment')),

                        Repeater::make('items')
                            ->label('Barang yang diajukan')
                            ->schema([
                                Select::make('product_id')
                                    ->label('Barang')
                                    ->options(fn (Get $get): array => static::productOptions($get('../../item_request_type_id')))
                                    ->in(fn (Get $get): array => array_keys(static::productOptions($get('../../item_request_type_id'))))
                                    ->searchable()
                                    ->required()
                                    ->columnSpan(2),
                                TextInput::make('qty_request')
                                    ->label('Jumlah')
                                    ->numeric()
                                    ->minValue(0.01)
                                    ->required(),
                                TextInput::make('description')
                                    ->label('Keterangan')
                                    ->maxLength(255)
                                    ->columnSpan(2),
                            ])
                            ->columns(5)
                            ->minItems(1)
                            ->defaultItems(1)
                            ->addActionLabel('Tambah barang')
                            ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                $typeId = $get('item_request_type_id');

                                if (blank($typeId) || ! is_array($value)) {
                                    return;
                                }

                                $type = ItemRequestType::query()->find($typeId);

                                if (! $type instanceof ItemRequestType) {
                                    return;
                                }

                                $productIds = collect($value)
                                    ->filter(fn (mixed $item): bool => is_array($item) && filled($item['product_id'] ?? null))
                                    ->pluck('product_id')
                                    ->all();

                                try {
                                    app(ItemRequestWorkflow::class)->assertProductsAllowedForType($type, $productIds);
                                } catch (ItemRequestException $exception) {
                                    $fail($exception->getMessage());
                                }
                            })
                            ->required(fn (Get $get): bool => static::typeRequires($get('item_request_type_id'), 'requires_products'))
                            ->visible(fn (Get $get, string $operation): bool => $operation === 'create' && static::typeRequires($get('item_request_type_id'), 'requires_products')),

                        Textarea::make('notes')
                            ->label('Catatan Executor')
                            ->rows(3)
                            ->visible(fn (string $operation): bool => $operation === 'edit'),
                    ]),
            ]);
    }

    public static function infolist(Schema $infolist): Schema
    {
        $canAudit = fn (): bool => auth()->user()?->can('audit', ItemRequest::class) ?? false;
        $hasDocuments = fn (ItemRequest $record): bool => (bool) $record->type?->requires_attachment
            || (bool) $record->type?->requires_accounting_approval
            || filled($record->request_file)
            || filled($record->request_file_2);

        // Kiri: data pengajuan, dokumen, catatan. Kanan: alur approval per tahap.
        return $infolist
            ->columns(['default' => 1, 'lg' => 3])
            ->schema([
                Group::make([
                    Section::make('Informasi Pengajuan')
                        ->icon('heroicon-o-document-text')
                        ->schema([
                            Grid::make(['default' => 2, 'xl' => 3])->schema([
                                TextEntry::make('user.name')->label('Pemohon')->placeholder('-')->weight(FontWeight::SemiBold)
                                    ->helperText(fn (ItemRequest $record): ?string => $record->division?->name),
                                TextEntry::make('requested_at')->label('Tanggal Pengajuan')->dateTime('d M Y, H:i'),
                                TextEntry::make('client_status')->label('Status')->badge(),
                                TextEntry::make('type.name')->label('Tipe Pengajuan'),
                                TextEntry::make('grand_total')->label('Total')->weight(FontWeight::Bold)->color('primary')
                                    ->state(fn (ItemRequest $record): string => 'Rp '.number_format($record->grandTotal(), 0, ',', '.')),
                                TextEntry::make('closedBy.name')->label('Ditutup Oleh')->placeholder('-'),
                            ]),
                        ]),

                    Section::make('Dokumen & PO')
                        ->icon('heroicon-o-paper-clip')
                        ->visible($hasDocuments)
                        ->columns(['default' => 1, 'sm' => 2])
                        ->schema([
                            TextEntry::make('request_file')->label('File Persetujuan')
                                ->state(fn (ItemRequest $record): string => LegacyUpload::fileName($record->request_file) ?? '-')
                                ->url(fn (ItemRequest $record): ?string => LegacyUpload::url(LegacyUpload::REQUEST_DIR, $record->request_file), true)
                                ->icon(fn (ItemRequest $record): ?string => filled($record->request_file) ? 'heroicon-o-paper-clip' : null),
                            TextEntry::make('request_file_2')->label('File Tambahan')
                                ->state(fn (ItemRequest $record): string => LegacyUpload::fileName($record->request_file_2) ?? '-')
                                ->url(fn (ItemRequest $record): ?string => LegacyUpload::url(LegacyUpload::REQUEST_DIR, $record->request_file_2), true)
                                ->icon(fn (ItemRequest $record): ?string => filled($record->request_file_2) ? 'heroicon-o-paper-clip' : null),
                            IconEntry::make('po_status')->label('Status PO')->boolean()->visible(fn (ItemRequest $record): bool => (bool) $record->type?->requires_accounting_approval),
                            TextEntry::make('po_number')->label('Nomor PO')->placeholder('-')->visible(fn (ItemRequest $record): bool => (bool) $record->type?->requires_accounting_approval),
                        ]),

                    // Catatan yang kosong tidak ditampilkan supaya halaman tidak penuh tanda "-".
                    Section::make('Catatan')
                        ->icon('heroicon-o-chat-bubble-left-ellipsis')
                        ->visible(fn (ItemRequest $record): bool => filled($record->notes) || filled($record->user_notes) || ($canAudit() && filled($record->audit_notes)))
                        ->schema([
                            TextEntry::make('user_notes')->label('Catatan Pemohon')->visible(fn (ItemRequest $record): bool => filled($record->user_notes)),
                            TextEntry::make('notes')->label('Catatan Executor')->visible(fn (ItemRequest $record): bool => filled($record->notes)),
                            TextEntry::make('audit_notes')->label('Catatan Audit')
                                ->visible(fn (ItemRequest $record): bool => $canAudit() && filled($record->audit_notes)),
                        ]),
                ])->columnSpan(['default' => 1, 'lg' => 2])->extraAttributes(['class' => 'gais-fill-column']),

                Group::make([
                    Section::make('Riwayat Approval')
                        ->icon('heroicon-o-check-badge')
                        ->schema([
                            // Tahap Accounting hanya tampil kalau tipenya memang butuh, sama seperti ringkasan di tabel.
                            RepeatableEntry::make('approvals')
                                ->hiddenLabel()
                                ->state(fn (ItemRequest $record) => $record->approvals
                                    ->filter(fn (ItemRequestApproval $approval): bool => $approval->approval_type !== ItemRequestApprovalType::Accounting
                                        || (bool) $record->type?->requires_accounting_approval)
                                    ->values())
                                ->schema([
                                    Grid::make(['default' => 2])->schema([
                                        TextEntry::make('approval_type')->hiddenLabel()->badge()->color('gray'),
                                        TextEntry::make('approved_at')->hiddenLabel()->dateTime('d/m/Y H:i')
                                            ->size(TextSize::Small)->color('gray')->alignEnd(),
                                    ]),
                                    TextEntry::make('approver.name')->hiddenLabel()
                                        ->state(fn (ItemRequestApproval $record): string => $record->isApproved() ? ($record->approver?->name ?? '-') : 'Menunggu')
                                        ->icon(fn (ItemRequestApproval $record): string => $record->isApproved() ? 'heroicon-m-check-circle' : 'heroicon-m-clock')
                                        ->iconColor(fn (ItemRequestApproval $record): string => $record->isApproved() ? 'success' : 'gray')
                                        ->color(fn (ItemRequestApproval $record): ?string => $record->isApproved() ? null : 'gray'),
                                ]),
                        ]),
                ])->columnSpan(1)->extraAttributes(['class' => 'gais-fill-column']),
            ]);
    }

    public static function table(Table $table): Table
    {
        $workflow = app(ItemRequestWorkflow::class);

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['user', 'division', 'type', 'approvals', 'closedBy']))
            ->columns([
                TextColumn::make('request_code')->label('Kode')->searchable()->sortable()->badge()->color('primary'),
                TextColumn::make('user.name')->label('Pemohon')->searchable(query: RelationSearch::on('user', 'name'))->sortable()->description(fn (ItemRequest $record): ?string => $record->division?->name),
                TextColumn::make('type.name')->label('Tipe')->sortable(),
                TextColumn::make('requested_at')->label('Tanggal')->dateTime('d/m/Y H:i')->sortable(),
                TextColumn::make('details_count')->label('Item')->counts('details')->badge()->color('gray'),
                IconColumn::make('po_status')->label('PO')->boolean()->toggleable(),
                TextColumn::make('approval_progress')->label('Tahap')
                    ->state(fn (ItemRequest $record): string => static::approvalSummary($record))
                    ->wrap(),
                TextColumn::make('client_status')->label('Status Akhir')->badge()->sortable(),
                TextColumn::make('closedBy.name')->label('Ditutup Oleh')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('requested_at', 'desc')
            ->filters([
                TrashedFilter::make(),
                SelectFilter::make('item_request_type_id')->label('Tipe')->relationship('type', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->withoutTrashed())->preload(),
                SelectFilter::make('client_status')->label('Status Akhir')->options(ItemRequestClientStatus::options()),
                Filter::make('awaiting_executor')
                    ->label('Belum diproses executor')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $workflow->scopeAwaitingExecutor($query, auth()->user())),
                Filter::make('requested_at')
                    ->form([
                        DatePicker::make('from')->label('Dari tanggal')->native(false),
                        DatePicker::make('until')->label('Sampai tanggal')->native(false),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, string $from) => $q->whereDate('requested_at', '>=', $from))
                        ->when($data['until'] ?? null, fn (Builder $q, string $until) => $q->whereDate('requested_at', '<=', $until))),
                SelectFilter::make('user_id')
                    ->label('Pemohon')
                    ->relationship('user', 'name')
                    ->searchable()
                    ->visible(fn (): bool => auth()->user()?->can('viewAll', ItemRequest::class) ?? false),
            ])
            ->recordActions([
                RestoreAction::make(),
                ViewAction::make(),
                ActionGroup::make([
                    ...static::workflowActions(),
                    Action::make('printQr')
                        ->label('Cetak QR')
                        ->icon('heroicon-o-qr-code')
                        ->color('gray')
                        ->url(fn (ItemRequest $record): string => route('item-requests.qr-labels', $record), shouldOpenInNewTab: true)
                        // details_count dari kolom Item; query hanya bila record dimuat tanpa hitungan itu.
                        ->visible(fn (ItemRequest $record): bool => isset($record->details_count) ? $record->details_count > 0 : $record->details()->exists()),
                    EditAction::make()->visible(fn (ItemRequest $record): bool => (auth()->user()?->can('update', $record) ?? false) && (auth()->user()?->can('changeApplicant', ItemRequest::class) ?? false)),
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
                            ExcelExport::make('pengajuan')->fromTable()->withFilename('pengajuan-barang-'.now()->format('Ymd-His')),
                        ])
                        ->visible(fn (): bool => auth()->user()?->can('export', ItemRequest::class) ?? false),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /**
     * Aksi per tahap; dipakai tabel dan halaman detail.
     *
     * @return list<Action>
     */
    public static function workflowActions(): array
    {
        $workflow = app(ItemRequestWorkflow::class);
        $user = fn (): ?User => auth()->user();

        $actions = [
            Action::make('statusPo')
                ->label('Status PO (Accounting)')
                ->icon('heroicon-o-banknotes')
                ->color('warning')
                ->modalHeading('Status PO')
                ->modalWidth('md')
                // Executor yang juga pemegang izin Accounting (staf GA) mengisi PO di form
                // Proses, jadi tombol terpisah ini hanya untuk Accounting murni.
                ->visible(fn (ItemRequest $record) => ($user()?->can('approveAccounting', ItemRequest::class) ?? false)
                    && (bool) $record->type?->requires_accounting_approval
                    && ! ($user()?->can('process', ItemRequest::class) ?? false)
                    && ! in_array($record->client_status, [ItemRequestClientStatus::Accepted, ItemRequestClientStatus::Cancelled], true))
                ->schema(fn (ItemRequest $record): array => [
                    Toggle::make('po_status')->label('PO sudah diterbitkan')->default($record->po_status),
                    TextInput::make('po_number')->label('Nomor PO')->default($record->po_number)->maxLength(255),
                ])
                ->action(fn (ItemRequest $record, array $data) => static::runWorkflow(
                    fn () => $workflow->approveAccounting($record, $user(), (bool) ($data['po_status'] ?? false), $data['po_number'] ?? null),
                    'Status PO disimpan.',
                )),

            Action::make('approveManager')
                ->label('Setujui Jumlah (Manager)')
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Setujui pengajuan ini?')
                ->modalDescription('Jumlah barang yang belum diisi akan disetujui sesuai jumlah yang diminta. Ubah jumlah per barang lebih dulu bila perlu.')
                ->visible(fn (ItemRequest $record) => ($user()?->can('approveManager', ItemRequest::class) ?? false)
                    && $workflow->canApproveQuantity($user(), $record)
                    && ! $record->isApproved(ItemRequestApprovalType::Manager)
                    && ! in_array($record->client_status, [ItemRequestClientStatus::Accepted, ItemRequestClientStatus::Cancelled], true))
                ->action(fn (ItemRequest $record) => static::runWorkflow(fn () => $workflow->approveManager($record, $user()), 'Pengajuan telah disetujui.')),

            Action::make('process')
                ->label('Proses (Executor)')
                ->icon('heroicon-o-cog-6-tooth')
                ->color('info')
                ->modalHeading('Proses pengajuan')
                ->modalWidth('md')
                ->visible(fn (ItemRequest $record) => ($user()?->can('process', ItemRequest::class) ?? false)
                    && $workflow->executorMayProcess($record, $user())
                    && ! in_array($record->client_status, [ItemRequestClientStatus::Accepted], true))
                ->schema(fn (ItemRequest $record): array => [
                    Radio::make('decision')->label('Keputusan')->options(ItemRequestExecutorDecision::class)->default(static::defaultDecision($record))->required(),
                    Toggle::make('po_status')
                        ->label('PO sudah diterbitkan')
                        ->helperText('Menggantikan tahap Accounting: Status PO diisi sekalian di sini.')
                        ->default($record->po_status)
                        ->visible($workflow->fillsPoWhileProcessing($user(), $record)),
                    TextInput::make('po_number')
                        ->label('Nomor PO')
                        ->default($record->po_number)
                        ->maxLength(255)
                        ->visible($workflow->fillsPoWhileProcessing($user(), $record)),
                    Textarea::make('notes')->label('Catatan')->default($record->notes)->rows(3),
                ])
                ->action(fn (ItemRequest $record, array $data) => static::runWorkflow(
                    fn () => $workflow->process(
                        $record,
                        $user(),
                        ($data['decision'] instanceof ItemRequestExecutorDecision ? $data['decision'] : ItemRequestExecutorDecision::from($data['decision'])),
                        $data['notes'] ?? null,
                        array_key_exists('po_status', $data) ? (bool) $data['po_status'] : null,
                        $data['po_number'] ?? null,
                    ),
                    'Status pengajuan diperbarui.',
                )),

            Action::make('confirm')
                ->label('Konfirmasi Penerimaan')
                ->icon('heroicon-o-hand-thumb-up')
                ->color('success')
                ->modalHeading('Konfirmasi penerimaan barang')
                ->modalWidth('md')
                ->visible(fn (ItemRequest $record) => $record->canBeConfirmedBy($user())
                    && $record->isApproved(ItemRequestApprovalType::Executor)
                    && ! $record->isApproved(ItemRequestApprovalType::EndUser)
                    && in_array($record->client_status, [ItemRequestClientStatus::Closed, ItemRequestClientStatus::Waiting], true))
                ->schema(fn (ItemRequest $record): array => [
                    Radio::make('accepted')->label('Status')->options(['1' => 'Diterima', '0' => 'Masih menunggu'])->default('1')->required(),
                    Textarea::make('user_notes')->label('Catatan')->default($record->user_notes)->rows(3),
                ])
                ->action(fn (ItemRequest $record, array $data) => static::runWorkflow(
                    fn () => $workflow->confirm($record, $user(), (string) ($data['accepted'] ?? '0') === '1', $data['user_notes'] ?? null),
                    'Konfirmasi disimpan.',
                )),

            Action::make('cancel')
                ->label('Batalkan')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading('Batalkan pengajuan ini?')
                ->visible(fn (ItemRequest $record) => ($record->isOwnedBy($user()) || ($user()?->can('delete', $record) ?? false))
                    && ! in_array($record->client_status, [ItemRequestClientStatus::Accepted, ItemRequestClientStatus::Cancelled], true))
                ->schema([
                    Textarea::make('reason')->label('Alasan (opsional)')->rows(2),
                ])
                ->action(fn (ItemRequest $record, array $data) => static::runWorkflow(fn () => $workflow->cancel($record, $user(), $data['reason'] ?? null), 'Pengajuan dibatalkan.')),

            Action::make('audit')
                ->label('Catatan Audit')
                ->icon('heroicon-o-document-magnifying-glass')
                ->color('gray')
                ->modalHeading('Catatan Audit')
                ->modalWidth('md')
                ->visible(fn () => $user()?->can('audit', ItemRequest::class) ?? false)
                ->schema(fn (ItemRequest $record): array => [
                    Textarea::make('audit_notes')->label('Catatan')->default($record->audit_notes)->rows(4),
                ])
                ->action(fn (ItemRequest $record, array $data) => static::runWorkflow(fn () => $workflow->updateAuditNotes($record, $data['audit_notes'] ?? null), 'Catatan audit disimpan.')),

            Action::make('changeApplicant')
                ->label('Ubah Pemohon')
                ->icon('heroicon-o-user')
                ->color('gray')
                ->modalHeading('Ubah pemohon')
                ->modalWidth('md')
                ->visible(fn (ItemRequest $record) => ($user()?->can('changeApplicant', ItemRequest::class) ?? false)
                    && $record->client_status !== ItemRequestClientStatus::Cancelled)
                ->schema([
                    Select::make('new_user_id')
                        ->label('Pemohon baru')
                        ->options(fn (): array => User::query()->whereNotNull('username')->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()
                        ->required(),
                ])
                ->action(fn (ItemRequest $record, array $data) => static::runWorkflow(
                    fn () => $workflow->changeApplicant($record, $user(), User::query()->findOrFail($data['new_user_id'])),
                    'Pemohon diubah dan dicatat di log.',
                )),
        ];

        return $actions;
    }

    public static function getRelations(): array
    {
        return [
            DetailsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListItemRequests::route('/'),
            'create' => Pages\CreateItemRequest::route('/create'),
            'view' => Pages\ViewItemRequest::route('/{record}'),
            'edit' => Pages\EditItemRequest::route('/{record}/edit'),
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function typeOptions(mixed $requesterId, string $operation): array
    {
        if ($operation !== 'create') {
            return ItemRequestType::query()->orderBy('id')->pluck('name', 'id')->all();
        }

        $requester = filled($requesterId) ? User::query()->find($requesterId) : auth()->user();

        if (! $requester instanceof User) {
            return [];
        }

        return app(ItemRequestWorkflow::class)->availableTypes($requester)->pluck('name', 'id')->all();
    }

    /**
     * @return array<int, string>
     */
    private static function productOptions(mixed $typeId): array
    {
        if (blank($typeId)) {
            return [];
        }

        $type = ItemRequestType::query()->find($typeId);

        if (! $type instanceof ItemRequestType) {
            return [];
        }

        return $type->allowedProductsQuery()
            ->with('unitType')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Product $product): array => [$product->id => $product->label()])
            ->all();
    }

    private static function typeRequires(mixed $typeId, string $flag): bool
    {
        if (blank($typeId)) {
            return false;
        }

        return (bool) ItemRequestType::query()->whereKey($typeId)->value($flag);
    }

    private static function approvalSummary(ItemRequest $record): string
    {
        $pending = app(ItemRequestWorkflow::class)->pendingStageBeforeExecutor($record);

        return collect(ItemRequestApprovalType::cases())
            ->filter(fn (ItemRequestApprovalType $type): bool => $type !== ItemRequestApprovalType::Accounting || (bool) $record->type?->requires_accounting_approval)
            ->map(fn (ItemRequestApprovalType $type): string => ($record->isApproved($type) ? '✓ ' : ($type === $pending ? '⏳ ' : '○ ')).$type->label())
            ->implode('  ');
    }

    private static function defaultDecision(ItemRequest $record): string
    {
        return match ($record->client_status) {
            ItemRequestClientStatus::Processed => ItemRequestExecutorDecision::Processed->value,
            ItemRequestClientStatus::Closed => ItemRequestExecutorDecision::Closed->value,
            ItemRequestClientStatus::Cancelled => ItemRequestExecutorDecision::Cancelled->value,
            default => ItemRequestExecutorDecision::Pending->value,
        };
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
