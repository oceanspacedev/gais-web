<?php

namespace App\Filament\Resources\ObChecksheetResource\Pages;

use App\Filament\Concerns\MemoizesTableQuery;
use App\Filament\Exports\ObChecksheetExporter;
use App\Filament\Resources\ObChecksheetResource;
use App\Forms\Components\CameraCapture;
use App\Models\ObChecksheet;
use App\Models\ObRoom;
use App\Models\ObShift;
use App\Models\User;
use App\Services\ObTaskAssignmentService;
use App\Support\ObPhotoDraft;
use Filament\Actions;
use Filament\Actions\Action;
use Filament\Actions\ExportAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class ListObChecksheets extends ListRecords
{
    use MemoizesTableQuery;

    /** Modal foto massal dan draf fotonya (lihat ObPhotoDraft). */
    private const PHOTO_DRAFTS = ['startAll' => ObPhotoDraft::BEFORE, 'finishAll' => ObPhotoDraft::AFTER];

    protected bool $draftCleared = false;

    /**
     * Livewire memanggil ini di akhir setiap request: selama modal foto massal
     * terbuka, foto yang sudah diambil disimpan sebagai draf per tugas.
     */
    public function dehydrate(): void
    {
        $mounted = $this->mountedActions === [] ? null : $this->mountedActions[array_key_last($this->mountedActions)];
        $bucket = self::PHOTO_DRAFTS[$mounted['name'] ?? ''] ?? null;

        if ($bucket === null || $this->draftCleared) {
            return;
        }

        ObPhotoDraft::put($bucket, $this->submittedPhotos($mounted['data']['tasks'] ?? []));
    }

    protected static string $resource = ObChecksheetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->startAllAction(),
            $this->finishAllAction(),
            $this->assignFromShiftAction(),
            $this->assignManualAction(),
            ExportAction::make()
                ->exporter(ObChecksheetExporter::class)
                ->label('Ekspor Excel')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->visible(fn () => auth()->user()?->can('export', ObChecksheet::class) ?? false),
            Actions\CreateAction::make(),
        ];
    }

    /**
     * Foto sebelum untuk semua tugas hari ini sekaligus. Hanya ruangan yang difoto
     * yang dimulai; sisanya tetap Belum Dikerjakan.
     */
    protected function startAllAction(): Action
    {
        return Action::make('startAll')
            ->label('Mulai Semua & Foto Sebelum')
            ->icon('heroicon-o-play')
            ->color('warning')
            ->visible(fn (): bool => $this->startableTasks()->exists())
            ->modalHeading('Foto Sebelum Pembersihan')
            ->modalDescription('Foto pekerjaan yang akan dikerjakan. Pekerjaan tanpa foto tetap Belum Dikerjakan. Pekerjaan yang tidak ada nama petugasnya menjadi milik OB yang lebih dulu mengirim fotonya.')
            ->modalWidth('2xl')
            ->modalAutofocus(false)
            ->modalSubmitActionLabel('Simpan & Mulai')
            ->fillForm(fn (): array => [
                'tasks' => $this->startableTasks()
                    ->get()
                    ->map(fn (ObChecksheet $task): array => [
                        'id' => $task->id,
                        'room' => $task->room,
                        ...$this->draftedPhoto(ObPhotoDraft::BEFORE, $task),
                    ])
                    ->all(),
            ])
            ->schema([
                Repeater::make('tasks')
                    ->hiddenLabel()
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->schema([
                        Hidden::make('id'),
                        Hidden::make('room')->dehydrated(false),
                        Text::make(fn (Get $get): string => (string) $get('room'))
                            ->weight(FontWeight::Bold)
                            ->size(TextSize::Large)
                            ->color('primary'),
                        CameraCapture::make('photo')
                            ->label('Foto Sebelum Pembersihan')
                            ->folder('ob-checksheets/before')
                            ->columnSpanFull(),
                        Textarea::make('notes')
                            ->label('Catatan (Opsional)')
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),
            ])
            ->action(function (array $data, Action $action): void {
                $submitted = $this->submittedPhotos($data['tasks'] ?? []);

                if ($submitted === []) {
                    Notification::make()
                        ->title('Isi foto minimal satu pekerjaan')
                        ->danger()
                        ->send();

                    $action->halt();
                }

                // Dicek ulang ke database: hanya tugas pending milik user sendiri atau kolam yang boleh dimulai.
                $tasks = $this->startableTasks()
                    ->whereKey(array_keys($submitted))
                    ->get();

                $started = 0;

                foreach ($tasks as $task) {
                    // Tugas kolam diambil atomik; OB yang kalah cepat tidak memulai tugas itu.
                    if ($task->isUnclaimed() && ! $task->claim(auth()->user())) {
                        continue;
                    }

                    $task->startWork($submitted[$task->id]['photo'], $submitted[$task->id]['notes']);
                    $started++;
                }

                $this->clearPhotoDraft(ObPhotoDraft::BEFORE);

                // Selisihnya sudah diambil OB lain sejak form dibuka (atau bukan tugas yang boleh dimulai).
                $taken = count($submitted) - $started;

                $notification = Notification::make()
                    ->title($started.' pekerjaan dimulai')
                    ->body($taken > 0
                        ? $taken.' pekerjaan sudah diambil OB lain.'
                        : 'Ambil Foto Sesudah setelah pekerjaan selesai.');

                ($started > 0 ? $notification->success() : $notification->warning())->send();
            });
    }

    /**
     * Foto sesudah untuk semua ruangan yang sedang dikerjakan hari ini sekaligus.
     */
    protected function finishAllAction(): Action
    {
        return Action::make('finishAll')
            ->label('Selesaikan Semua & Foto Sesudah')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->visible(fn (): bool => $this->todayTasks(ObChecksheet::STATUS_IN_PROGRESS)->exists())
            ->modalHeading('Foto Sesudah Pembersihan')
            ->modalDescription('Foto pekerjaan yang sudah selesai. Pekerjaan tanpa foto tetap Sedang Dikerjakan.')
            ->modalWidth('2xl')
            ->modalAutofocus(false)
            ->modalSubmitActionLabel('Simpan & Selesaikan')
            ->fillForm(fn (): array => [
                'tasks' => $this->todayTasks(ObChecksheet::STATUS_IN_PROGRESS)
                    ->get()
                    ->map(fn (ObChecksheet $task): array => [
                        'id' => $task->id,
                        'room' => $task->room,
                        'before' => $task->before_photo,
                        ...$this->draftedPhoto(ObPhotoDraft::AFTER, $task),
                    ])
                    ->all(),
            ])
            ->schema([
                Repeater::make('tasks')
                    ->hiddenLabel()
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->schema([
                        Hidden::make('id'),
                        Hidden::make('room')->dehydrated(false),
                        Text::make(fn (Get $get): string => (string) $get('room'))
                            ->weight(FontWeight::Bold)
                            ->size(TextSize::Large)
                            ->color('primary'),
                        ViewField::make('before')
                            ->label('Foto Sebelum')
                            ->view('filament.forms.components.ob-photo-preview')
                            ->dehydrated(false),
                        CameraCapture::make('photo')
                            ->label('Foto Sesudah Pembersihan')
                            ->folder('ob-checksheets/after')
                            ->columnSpanFull(),
                        Textarea::make('notes')
                            ->label('Catatan (Opsional)')
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),
            ])
            ->action(function (array $data, Action $action): void {
                $submitted = $this->submittedPhotos($data['tasks'] ?? []);

                if ($submitted === []) {
                    Notification::make()
                        ->title('Isi foto minimal satu pekerjaan')
                        ->danger()
                        ->send();

                    $action->halt();
                }

                $tasks = $this->todayTasks(ObChecksheet::STATUS_IN_PROGRESS)
                    ->whereKey(array_keys($submitted))
                    ->get();

                foreach ($tasks as $task) {
                    $task->markAsCompleted($submitted[$task->id]['photo'], $submitted[$task->id]['notes']);
                }

                $this->clearPhotoDraft(ObPhotoDraft::AFTER);

                Notification::make()
                    ->title($tasks->count().' pekerjaan selesai')
                    ->success()
                    ->send();
            });
    }

    /**
     * Pilih shift, semua ruangannya langsung tercentang; atasan cukup mencoret yang tidak perlu.
     */
    protected function assignFromShiftAction(): Action
    {
        return Action::make('assignFromShift')
            ->label('Tugaskan per Shift')
            ->icon('heroicon-o-clock')
            ->color('info')
            ->visible(fn (): bool => $this->canAssign())
            ->modalWidth('lg')
            ->modalSubmitActionLabel('Tugaskan')
            ->schema([
                Select::make('ob_shift_id')
                    ->label('Shift')
                    ->placeholder('Ketik nama shift, mis. Shift Pagi')
                    ->options(fn (): array => ObShift::options())
                    ->searchable()
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (mixed $state, Set $set) => $set(
                        'room_ids',
                        array_map('strval', array_keys($this->shiftRoomOptions($state))),
                    )),
                CheckboxList::make('room_ids')
                    ->label('Pekerjaan')
                    ->helperText('Hilangkan centang pekerjaan yang tidak perlu dikerjakan.')
                    ->options(fn (Get $get): array => $this->shiftRoomOptions($get('ob_shift_id')))
                    ->visible(fn (Get $get): bool => filled($get('ob_shift_id')))
                    ->bulkToggleable()
                    ->columns(2)
                    ->required(),
                Select::make('user_id')
                    ->label('Petugas OB')
                    ->placeholder('Semua OB (kolam bersama)')
                    ->helperText('Kosongkan agar tugas muncul untuk semua OB; petugasnya terisi saat ada yang mengambil.')
                    ->options(fn (): array => ObChecksheetResource::officeBoyOptions())
                    ->searchable(),
                DatePicker::make('date')
                    ->label('Tanggal')
                    ->default(now())
                    ->required(),
            ])
            ->action(function (array $data, ObTaskAssignmentService $assignments): void {
                abort_unless($this->canAssign(), 403);

                $result = $assignments->assignShift(
                    ObShift::query()->active()->findOrFail($data['ob_shift_id']),
                    array_values($data['room_ids'] ?? []),
                    $this->officeBoy($data['user_id'] ?? null),
                    Carbon::parse($data['date']),
                    auth()->user(),
                );

                $this->notifyAssigned($result);
            });
    }

    protected function assignManualAction(): Action
    {
        return Action::make('assignManual')
            ->label('Tambah Tugas')
            ->icon('heroicon-o-plus-circle')
            ->color('info')
            ->visible(fn (): bool => $this->canAssign())
            ->modalWidth('lg')
            ->modalSubmitActionLabel('Tugaskan')
            ->schema([
                Select::make('user_id')
                    ->label('Petugas OB')
                    ->placeholder('Semua OB (kolam bersama)')
                    ->helperText('Kosongkan agar tugas muncul untuk semua OB; petugasnya terisi saat ada yang mengambil.')
                    ->options(fn (): array => ObChecksheetResource::officeBoyOptions())
                    ->searchable(),
                DatePicker::make('date')
                    ->label('Tanggal')
                    ->default(now())
                    ->required(),
                Select::make('ob_shift_id')
                    ->label('Shift (Opsional)')
                    ->options(fn (): array => ObShift::options())
                    ->searchable()
                    ->live(),
                Repeater::make('rooms')
                    ->label('Pekerjaan')
                    ->helperText('Pilih dari saran Master Pekerjaan atau ketik nama pekerjaan lain.')
                    ->simple(
                        TextInput::make('room')
                            ->placeholder('Contoh: Ruang Meeting Finance')
                            ->datalist(fn (Get $get): array => ObRoom::suggestions($this->shiftLocationId($get('../../ob_shift_id'))))
                            ->required()
                            ->maxLength(255),
                    )
                    ->minItems(1)
                    ->defaultItems(1)
                    ->addActionLabel('Tambah pekerjaan'),
            ])
            ->action(function (array $data, ObTaskAssignmentService $assignments): void {
                abort_unless($this->canAssign(), 403);

                $result = $assignments->assignRooms(
                    array_values($data['rooms'] ?? []),
                    $this->officeBoy($data['user_id'] ?? null),
                    Carbon::parse($data['date']),
                    auth()->user(),
                    filled($data['ob_shift_id'] ?? null) ? ObShift::query()->active()->findOrFail($data['ob_shift_id']) : null,
                );

                $this->notifyAssigned($result);
            });
    }

    /**
     * @return array<int, string>
     */
    private function shiftRoomOptions(mixed $shiftId): array
    {
        return filled($shiftId) ? (ObShift::query()->active()->find($shiftId)?->roomOptions() ?? []) : [];
    }

    private function shiftLocationId(mixed $shiftId): ?int
    {
        return filled($shiftId) ? ObShift::query()->whereKey($shiftId)->value('asset_location_id') : null;
    }

    private function canAssign(): bool
    {
        return auth()->user()?->can('assign', ObChecksheet::class) ?? false;
    }

    /**
     * Hanya user dengan role office_boy yang bisa menerima tugas.
     */
    private function officeBoy(mixed $id): ?User
    {
        if (blank($id)) {
            return null;
        }

        abort_unless(array_key_exists((int) $id, ObChecksheetResource::officeBoyOptions()), 422);

        return User::query()->findOrFail((int) $id);
    }

    /**
     * @param  array{created: int, skipped: int}  $result
     */
    private function notifyAssigned(array $result): void
    {
        Notification::make()
            ->title($result['created'].' tugas dibuat')
            ->body($result['skipped'] > 0 ? $result['skipped'].' pekerjaan sudah ditugaskan pada tanggal itu dan dilewati.' : null)
            ->success()
            ->send();
    }

    /**
     * Tugas milik user yang sedang login untuk hari ini.
     *
     * @return Builder<ObChecksheet>
     */
    private function todayTasks(string $status): Builder
    {
        return ObChecksheetResource::scopeToViewer(ObChecksheet::query(), auth()->user())
            ->where('user_id', auth()->id())
            ->where('status', $status)
            ->whereDate('scheduled_date', today())
            ->orderBy('id');
    }

    /**
     * Tugas yang bisa dimulai OB: miliknya hari ini, dan tugas kolam yang belum diambil
     * (tetap tampil walau jadwalnya sudah lewat, sampai ada yang mengambil).
     *
     * @return Builder<ObChecksheet>
     */
    private function startableTasks(): Builder
    {
        return ObChecksheetResource::scopeToViewer(ObChecksheet::query(), auth()->user())
            ->where('status', ObChecksheet::STATUS_PENDING)
            ->where(function (Builder $query): void {
                $query
                    ->where(fn (Builder $query) => $query
                        ->where('user_id', auth()->id())
                        ->whereDate('scheduled_date', today()))
                    ->orWhere(fn (Builder $query) => $query
                        ->unclaimed()
                        ->whereDate('scheduled_date', '<=', today()));
            })
            ->orderBy('id');
    }

    /**
     * Foto (dan catatan) tugas ini yang sudah diambil tetapi belum disimpan.
     *
     * @return array{photo: ?string, notes: ?string}
     */
    private function draftedPhoto(string $bucket, ObChecksheet $task): array
    {
        $draft = ObPhotoDraft::get($bucket)[$task->id] ?? [];

        return ['photo' => $draft['photo'] ?? null, 'notes' => $draft['notes'] ?? null];
    }

    private function clearPhotoDraft(string $bucket): void
    {
        ObPhotoDraft::forget($bucket);
        $this->draftCleared = true;
    }

    /**
     * Ruangan yang fotonya diisi, dikunci per id tugas.
     *
     * @param  array<int|string, array<string, mixed>>  $tasks
     * @return array<int, array{photo: string, notes: ?string}>
     */
    private function submittedPhotos(array $tasks): array
    {
        $submitted = [];

        foreach ($tasks as $task) {
            $photo = ObChecksheetResource::photoPath($task['photo'] ?? null);

            if ($photo === '' || blank($task['id'] ?? null)) {
                continue;
            }

            $submitted[(int) $task['id']] = [
                'photo' => $photo,
                'notes' => filled($task['notes'] ?? null) ? $task['notes'] : null,
            ];
        }

        return $submitted;
    }
}
