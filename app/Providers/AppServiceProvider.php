<?php

namespace App\Providers;

use App\Access\BaselineAccess;
use App\Enums\BadgeColor;
use App\Filament\Auth\Pages\EmailLogin;
use App\Filament\Auth\Pages\PhoneLogin;
use App\Filament\Resources\SecurityChecksheetResource;
use App\Jobs\Filament\CreateXlsxFile as RetryingCreateXlsxFile;
use App\Jobs\Filament\ExportCompletion as RetryingExportCompletion;
use App\Jobs\Filament\ExportCsv as RetryingExportCsv;
use App\Jobs\Filament\ImportCsv as RetryingImportCsv;
use App\Jobs\Filament\PrepareCsvExport as RetryingPrepareCsvExport;
use App\Models\Area;
use App\Models\AssetSale;
use App\Models\AssetService;
use App\Models\AssetTransfer;
use App\Models\Insurance;
use App\Models\InsuranceCategory;
use App\Models\InsuranceProvider;
use App\Models\InsuranceScope;
use App\Models\InsuranceUpdate;
use App\Models\ItemRequest;
use App\Models\ItemRequestDetail;
use App\Models\ItemRequestLog;
use App\Models\ItemRequestSetting;
use App\Models\ItemRequestType;
use App\Models\ObChecksheet;
use App\Models\ObRoom;
use App\Models\ObShift;
use App\Models\ProblemReport;
use App\Models\ProblemReportCategory;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Rent;
use App\Models\RentUpdate;
use App\Models\SecurityChecklistItem;
use App\Models\SecurityChecksheet;
use App\Models\Task;
use App\Models\UnitType;
use App\Models\User;
use App\Models\VehicleInsurance;
use App\Models\VehicleInsuranceUpdate;
use App\Policies\AreaPolicy;
use App\Policies\AssetSalePolicy;
use App\Policies\AssetServicePolicy;
use App\Policies\AssetTransferPolicy;
use App\Policies\ExceptionPolicy;
use App\Policies\InsuranceCategoryPolicy;
use App\Policies\InsurancePolicy;
use App\Policies\InsuranceProviderPolicy;
use App\Policies\InsuranceScopePolicy;
use App\Policies\InsuranceUpdatePolicy;
use App\Policies\ItemRequestDetailPolicy;
use App\Policies\ItemRequestLogPolicy;
use App\Policies\ItemRequestPolicy;
use App\Policies\ItemRequestSettingPolicy;
use App\Policies\ItemRequestTypePolicy;
use App\Policies\ObChecksheetPolicy;
use App\Policies\ObRoomPolicy;
use App\Policies\ObShiftPolicy;
use App\Policies\ProblemReportCategoryPolicy;
use App\Policies\ProblemReportPolicy;
use App\Policies\ProductCategoryPolicy;
use App\Policies\ProductPolicy;
use App\Policies\RentPolicy;
use App\Policies\RentUpdatePolicy;
use App\Policies\RolePolicy;
use App\Policies\SecurityChecklistItemPolicy;
use App\Policies\SecurityChecksheetPolicy;
use App\Policies\TaskPolicy;
use App\Policies\UnitTypePolicy;
use App\Policies\VehicleInsurancePolicy;
use App\Policies\VehicleInsuranceUpdatePolicy;
use App\Services\ItemRequestWorkflow;
use App\Support\AuditedImpersonateManager;
use App\Support\IndexedPermissionRegistrar;
use App\Support\MekayaAssets;
use App\Support\ObservabilityAccess;
use App\Support\StoredFile;
use Apriansyahrs\MekayaTheme\Mekaya;
use BezhanSalleh\FilamentExceptions\Models\Exception;
use BezhanSalleh\LanguageSwitch\Enums\TriggerStyle;
use BezhanSalleh\LanguageSwitch\LanguageSwitch;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\Exports\Jobs\CreateXlsxFile;
use Filament\Actions\Exports\Jobs\ExportCompletion;
use Filament\Actions\Exports\Jobs\ExportCsv;
use Filament\Actions\Exports\Jobs\PrepareCsvExport;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\Imports\Jobs\ImportCsv;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\FileUpload;
use Filament\Infolists\Components\ImageEntry;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Support\Facades\FilamentColor;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use STS\FilamentImpersonate\Events\EnterImpersonation;
use STS\FilamentImpersonate\Events\LeaveImpersonation;
use STS\FilamentImpersonate\ImpersonateManager;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->registerQueuedFilamentJobs();

        // Logs the end of an impersonation that the package ends silently (logout, new login).
        $this->app->scoped(ImpersonateManager::class, AuditedImpersonateManager::class);
    }

    /**
     * Filament resolves export and import jobs from the container. Swap in
     * subclasses that can see a row committed slightly after the job is queued.
     */
    protected function registerQueuedFilamentJobs(): void
    {
        $this->app->bind(PrepareCsvExport::class, RetryingPrepareCsvExport::class);
        $this->app->bind(ExportCsv::class, RetryingExportCsv::class);
        $this->app->bind(CreateXlsxFile::class, RetryingCreateXlsxFile::class);
        $this->app->bind(ExportCompletion::class, RetryingExportCompletion::class);
        $this->app->bind(ImportCsv::class, RetryingImportCsv::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Teks aksi Impor Excel (App\Support\ExcelImport) tetap memakai namespace terjemahan paket asalnya.
        $this->loadTranslationsFrom(lang_path('vendor/excel-import'), 'excel-import');

        $this->app->singleton(Mekaya::class, fn (): MekayaAssets => new MekayaAssets);
        // Spatie mendaftarkan registrarnya saat boot, jadi penggantinya juga di sini.
        $this->app->singleton(PermissionRegistrar::class, IndexedPermissionRegistrar::class);

        // Satu instance per request: memo once() cakupan "menyetujui jumlah" dipakai
        // bersama oleh tabel, aksi, relation manager, dan widget pengajuan.
        $this->app->scoped(ItemRequestWorkflow::class);

        Livewire::component('phone-login', PhoneLogin::class);
        Livewire::component('email-login', EmailLogin::class);

        if (PHP_OS_FAMILY === 'Windows' && $this->app->runningInConsole()) {
            ServeCommand::$passthroughVariables = array_values(array_unique([
                ...ServeCommand::$passthroughVariables,
                'TEMP',
                'TMP',
                'TMPDIR',
            ]));
        }

        ObservabilityAccess::register();
        $this->registerAuthorization();
        $this->protectSystemRoles();
        $this->logImpersonation();
        $this->configureHttps();
        $this->configureLivewireUploads();
        $this->configureRateLimiting();
        $this->registerFilamentBadgeColors();

        View::prependNamespace('filament-panels', resource_path('views/vendor/filament-panels'));

        // Preserve Filament v3 layout behavior: Section/Grid/Fieldset span all columns.
        Fieldset::configureUsing(fn (Fieldset $fieldset) => $fieldset->columnSpanFull());
        Grid::configureUsing(fn (Grid $grid) => $grid->columnSpanFull());
        Section::configureUsing(fn (Section $section) => $section->columnSpanFull());
        FileUpload::configureUsing(fn (FileUpload $upload) => $upload->disk('public')->visibility(fn (): string => StoredFile::uploadVisibility()));
        ImageEntry::configureUsing(fn (ImageEntry $image) => $image->visibility(fn (): string => StoredFile::uploadVisibility()));
        ImageColumn::configureUsing(fn (ImageColumn $image) => $image->visibility(fn (): string => StoredFile::uploadVisibility()));
        ExportAction::configureUsing(fn (ExportAction $action) => $action->fileDisk(fn (): string => config('filesystems.default')));
        ExportBulkAction::configureUsing(fn (ExportBulkAction $action) => $action->fileDisk(fn (): string => config('filesystems.default')));
        // Pencarian tabel sudah di bawah ~200 ms, jadi tunggu ketikan lebih singkat dari bawaan 500 ms.
        Table::configureUsing(fn (Table $table) => $table->searchDebounce('300ms'));

        // Record di Sampah hanya-baca: setiap aksi ber-record disembunyikan kecuali Lihat, Pulihkan, dan Hapus permanen.
        Action::configureUsing(function (Action $action): void {
            if ($action instanceof ViewAction || $action instanceof RestoreAction || $action instanceof ForceDeleteAction) {
                return;
            }

            $action->hidden(fn (?Model $record): bool => $record instanceof Model && method_exists($record, 'trashed') && $record->trashed());
        });

        // Soft delete adalah standar semua fitur; istilahnya sama di panel, panduan, dan dokumentasi.
        TrashedFilter::configureUsing(fn (TrashedFilter $filter) => $filter->label('Sampah'));
        RestoreAction::configureUsing(fn (RestoreAction $action) => $action->label('Pulihkan'));
        RestoreBulkAction::configureUsing(fn (RestoreBulkAction $action) => $action->label('Pulihkan yang dipilih'));
        ForceDeleteAction::configureUsing(fn (ForceDeleteAction $action) => $action->label('Hapus permanen'));
        ForceDeleteBulkAction::configureUsing(fn (ForceDeleteBulkAction $action) => $action->label('Hapus permanen yang dipilih'));

        LanguageSwitch::configureUsing(function (LanguageSwitch $switch) {
            $switch
                ->locales(['id', 'en'])
                ->circular()
                ->renderHook('panels::user-menu.before')
                // v5 menampilkan ikon bahasa secara default; tetap pakai kode bahasa (ID/EN) seperti sebelumnya.
                ->trigger(TriggerStyle::Avatar)
                // v5 mendahulukan bahasa browser daripada cookie dan APP_LOCALE. Tetap pakai pilihan
                // terakhir pengguna (cookie), lalu bahasa aplikasi, seperti sebelum upgrade ke v5.
                ->userPreferredLocale(fn (): ?string => request()->cookie($switch->getCookieName()) ?? config('app.locale'));
        });
    }

    /**
     * Proyek belum memakai activity log, jadi masuk dan keluar "Masuk sebagai"
     * dicatat ke log aplikasi agar tetap bisa diaudit.
     */
    protected function logImpersonation(): void
    {
        Event::listen(EnterImpersonation::class, function (EnterImpersonation $event): void {
            Log::info('Impersonation started.', [
                'impersonator_id' => $event->impersonator->getAuthIdentifier(),
                'impersonated_id' => $event->impersonated->getAuthIdentifier(),
                'ip' => request()->ip(),
            ]);
        });

        Event::listen(LeaveImpersonation::class, function (LeaveImpersonation $event): void {
            Log::info('Impersonation ended.', [
                'impersonator_id' => $event->impersonator->getAuthIdentifier(),
                'impersonated_id' => $event->impersonated?->getAuthIdentifier(),
                'ip' => request()->ip(),
            ]);
        });
    }

    /**
     * Force HTTPS URLs when the app is served over HTTPS (e.g. Filament FileUpload previews).
     */
    protected function configureHttps(): void
    {
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }
    }

    /**
     * Aplikasi mencari role ini lewat namanya (User::systemRoleNames()), jadi
     * tidak boleh diganti nama, dipindah guard, atau dihapus dari halaman Roles. Dijaga di event
     * model supaya berlaku juga di luar halaman itu.
     */
    protected function protectSystemRoles(): void
    {
        $isSystemRole = fn (?string $name): bool => in_array($name, User::systemRoleNames(), true);

        Role::deleting(fn (Role $role): bool => ! $isSystemRole($role->name));

        Role::updating(function (Role $role) use ($isSystemRole): void {
            if (! $isSystemRole($role->getOriginal('name'))) {
                return;
            }

            if ($role->isDirty('name')) {
                throw ValidationException::withMessages([
                    'data.name' => 'Nama role sistem tidak boleh diubah karena dipakai langsung oleh aplikasi.',
                ]);
            }

            // Pemberian role dan sinkronisasi mencari role ini di guard web.
            if ($role->isDirty('guard_name')) {
                throw ValidationException::withMessages([
                    'data.guard_name' => 'Guard role sistem tidak boleh diubah karena dipakai langsung oleh aplikasi.',
                ]);
            }
        });

        // Penghapusan yang dibatalkan model tidak memberi tahu apa-apa; jelaskan alasannya.
        DeleteAction::configureUsing(function (DeleteAction $action) use ($isSystemRole): void {
            $blocked = fn (?Model $record): bool => $record instanceof Role && $isSystemRole($record->name);

            $action
                ->failureNotificationTitle(fn (?Model $record): ?string => $blocked($record) ? 'Data tidak dapat dihapus' : null)
                ->failureNotificationBody(fn (?Model $record): ?string => $blocked($record) ? 'Role sistem dipakai langsung oleh aplikasi dan tidak boleh dihapus.' : null);
        });
    }

    protected function registerAuthorization(): void
    {
        Gate::policy(AssetSale::class, AssetSalePolicy::class);
        Gate::policy(AssetService::class, AssetServicePolicy::class);
        Gate::policy(AssetTransfer::class, AssetTransferPolicy::class);
        Gate::policy(ObChecksheet::class, ObChecksheetPolicy::class);
        Gate::policy(SecurityChecksheet::class, SecurityChecksheetPolicy::class);
        Gate::policy(SecurityChecklistItem::class, SecurityChecklistItemPolicy::class);
        Gate::policy(ObRoom::class, ObRoomPolicy::class);
        Gate::policy(ObShift::class, ObShiftPolicy::class);
        Gate::policy(Exception::class, ExceptionPolicy::class);
        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(Task::class, TaskPolicy::class);
        Gate::policy(RentUpdate::class, RentUpdatePolicy::class);
        Gate::policy(ItemRequestDetail::class, ItemRequestDetailPolicy::class);
        Gate::policy(InsuranceUpdate::class, InsuranceUpdatePolicy::class);
        Gate::policy(Area::class, AreaPolicy::class);
        Gate::policy(Insurance::class, InsurancePolicy::class);
        Gate::policy(VehicleInsurance::class, VehicleInsurancePolicy::class);
        Gate::policy(VehicleInsuranceUpdate::class, VehicleInsuranceUpdatePolicy::class);
        Gate::policy(InsuranceCategory::class, InsuranceCategoryPolicy::class);
        Gate::policy(InsuranceProvider::class, InsuranceProviderPolicy::class);
        Gate::policy(InsuranceScope::class, InsuranceScopePolicy::class);
        Gate::policy(ItemRequest::class, ItemRequestPolicy::class);
        Gate::policy(ItemRequestLog::class, ItemRequestLogPolicy::class);
        Gate::policy(ItemRequestSetting::class, ItemRequestSettingPolicy::class);
        Gate::policy(ItemRequestType::class, ItemRequestTypePolicy::class);
        Gate::policy(ProblemReport::class, ProblemReportPolicy::class);
        Gate::policy(ProblemReportCategory::class, ProblemReportCategoryPolicy::class);
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(ProductCategory::class, ProductCategoryPolicy::class);
        Gate::policy(Rent::class, RentPolicy::class);
        Gate::policy(UnitType::class, UnitTypePolicy::class);

        BaselineAccess::register();
    }

    /**
     * Keep Livewire temp uploads on the private local disk (not public/),
     * so they are not web-accessible and do not depend on public/ subdirectory perms.
     * Batas unggah sementara dinaikkan dari 12 MB bawaan Livewire supaya video
     * lampiran laporan security lolos; tiap field tetap punya maxSize sendiri.
     */
    protected function configureLivewireUploads(): void
    {
        config([
            'livewire.temporary_file_upload.disk' => 'local',
            'livewire.temporary_file_upload.directory' => 'livewire-tmp',
            'livewire.temporary_file_upload.rules' => ['required', 'file', 'max:'.SecurityChecksheetResource::MAX_ATTACHMENT_KB],
            'livewire.temporary_file_upload.max_upload_time' => 15,
        ]);
    }

    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Rate limiter untuk endpoint publik pengajuan aset (tanpa auth).
        // Membatasi spam + memperkecil window race condition reference_number.
        RateLimiter::for('public', function (Request $request) {
            if (app()->environment('testing')) {
                return Limit::none();
            }

            return Limit::perMinute(5)->by($request->ip());
        });
    }

    /**
     * Warna BadgeColor (amber, pink, rose, …) dipakai di badge entitas bisnis.
     * Harus didaftarkan ke Filament agar CSS variable warna ter-generate.
     *
     * 'gray' dilewati: Filament memakai nama itu untuk warna dasar panel (latar, garis,
     * teks). Menimpanya dengan Color::Gray mengubah nuansa dark mode jadi kebiruan,
     * berbeda dari aplikasi lain. Badge "gray" tetap tampil, memakai abu-abu bawaan panel.
     */
    protected function registerFilamentBadgeColors(): void
    {
        FilamentColor::register(
            collect(BadgeColor::cases())
                ->reject(fn (BadgeColor $color) => $color === BadgeColor::Gray)
                ->mapWithKeys(fn (BadgeColor $color) => [$color->value => $color->getColor()])
                ->all()
        );
    }
}
