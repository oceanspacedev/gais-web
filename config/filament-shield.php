<?php

declare(strict_types=1);

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Guide;
use App\Filament\Resources\AssetReconciliationResource;
use App\Filament\Resources\AssetResource;
use App\Filament\Resources\AssetSaleResource;
use App\Filament\Resources\AssetServiceResource;
use App\Filament\Resources\AssetTransferResource;
use App\Filament\Resources\DivisionResource;
use App\Filament\Resources\InsuranceResource;
use App\Filament\Resources\ItemRequestResource;
use App\Filament\Resources\ObChecksheetResource;
use App\Filament\Resources\ProblemReportResource;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\RentResource;
use App\Filament\Resources\SecurityChecksheetResource;
use App\Filament\Resources\SumoImportRunResource;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\VehicleChecksheetResource;
use App\Filament\Resources\VehicleInsuranceResource;
use App\Models\SumoImportRun;
use App\Support\ObservabilityAccess;
use Apriansyahrs\MekayaTheme\Auth\MekayaChangePassword;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;

return [
    'shield_resource' => [
        'slug' => 'shield/roles',
        'show_model_path' => true,
        'cluster' => null,
        'tabs' => [
            'pages' => true,
            'widgets' => true,
            'resources' => true,
            'custom_permissions' => true,
        ],
    ],

    'tenant_model' => null,

    'auth_provider_model' => 'App\\Models\\User',

    'super_admin' => [
        'enabled' => true,
        'name' => 'super_admin',
        'define_via_gate' => false,
        'intercept_gate' => 'before',
    ],

    'panel_user' => [
        'enabled' => false,
        'name' => 'panel_user',
    ],

    'permissions' => [
        'separator' => ':',
        'case' => 'pascal',
        'generate' => true,
        // Key custom dipakai persis seperti tertulis; tanpa ini Shield mengubah hurufnya.
        'format_custom_permission_keys' => false,
    ],

    'policies' => [
        'path' => app_path('Policies'),
        'merge' => true,
        'generate' => true,
        'methods' => [
            'viewAny', 'view', 'create', 'update', 'delete', 'deleteAny',
            'restore', 'restoreAny', 'forceDelete', 'forceDeleteAny',
        ],
        'single_parameter_methods' => [
            'viewAny',
            'create',
            'deleteAny',
            'forceDeleteAny',
            'restoreAny',
            'export',
            'import',
            'impersonate',
            'manageStock',
            'manageCondition',
            'repairValidation',
            'regenerateQr',
            'updateRecipient',
            'merge',
            'updateCore',
            'deleteDetail',
            'viewAll',
            'updateAll',
            'deleteAll',
            'assign',
            'manageAccess',
            'manageBusinessEntityAccess',
            'approveAccounting',
            'approveManager',
            'process',
            'audit',
            'changeApplicant',
        ],
    ],

    // Custom permission labels (Horizon, Log Viewer) are translated from
    // lang/vendor/filament-shield/{locale}/filament-shield.php.
    'localization' => [
        'enabled' => true,
        'key' => 'filament-shield::filament-shield.resource_permission_prefixes_labels',
    ],

    'resources' => [
        'subject' => 'model',
        'manage' => [
            AssetResource::class => [
                'export',
                'import',
                // Tandai dijual/rusak/hilang, selesaikan perbaikan, audit penjualan.
                'manageCondition',
                'repairValidation',
                'regenerateQr',
                'updateRecipient',
                'merge',
            ],
            // Penjualan antar badan usaha: ekspor riwayat dan impor massal dari Excel.
            AssetSaleResource::class => [
                'export',
                'import',
            ],
            AssetTransferResource::class => [
                'export',
                // BA Serah Terima/Pengembalian atas nama staf GA mana pun.
                'manageStock',
                // Ubah jenis BA, pihak, dan aset setelah BA dibuat.
                'updateCore',
                // Lepas riwayat transfer dari halaman aset.
                'deleteDetail',
            ],
            // viewAll/updateAll/deleteAll: data milik user lain; tanpa izin ini
            // user hanya mengelola datanya sendiri.
            AssetServiceResource::class => [
                'export',
                'viewAll',
                'updateAll',
                'deleteAll',
            ],
            ObChecksheetResource::class => [
                'export',
                'viewAll',
                'updateAll',
                'deleteAll',
                // Menugaskan pembersihan ke OB dan mengganti petugasnya.
                'assign',
            ],
            SecurityChecksheetResource::class => [
                'export',
                'viewAll',
                'updateAll',
                'deleteAll',
            ],
            // Alur pengajuan barang: tahap Accounting, Manager, Executor, catatan audit, ganti pemohon.
            ItemRequestResource::class => [
                'export',
                'viewAll',
                'approveAccounting',
                'approveManager',
                'process',
                'audit',
                'changeApplicant',
            ],
            ProblemReportResource::class => [
                'export',
                'viewAll',
                'process',
            ],
            InsuranceResource::class => [
                'export',
                'import',
            ],
            VehicleInsuranceResource::class => [
                'export',
            ],
            RentResource::class => [
                'export',
                'import',
            ],
            ProductResource::class => [
                'export',
                'import',
            ],
            DivisionResource::class => [
                'restore',
                'restoreAny',
                'forceDelete',
                'forceDeleteAny',
            ],
            UserResource::class => [
                'export',
                'import',
                'impersonate',
                // Username, email, password, role, dan login WhatsApp.
                'manageAccess',
                'manageBusinessEntityAccess',
            ],
            VehicleChecksheetResource::class => [
                'export',
                'import',
            ],
            RoleResource::class => [
                'viewAny',
                'view',
                'create',
                'update',
                'delete',
            ],
        ],
        'exclude' => [
            // Rekonsiliasi mewarisi izin import Asset agar tidak membuat
            // permission paralel yang dapat melewati kontrol import utama.
            AssetReconciliationResource::class,
            // Satu izin custom Manage:SumoImport (custom_permissions di bawah).
            SumoImportRunResource::class,
        ],
    ],

    'pages' => [
        'subject' => 'class',
        'prefix' => 'view',
        'exclude' => [
            Dashboard::class,
            Guide::class,
            // Halaman profil/ganti password terbuka untuk semua pengguna; izinnya tidak pernah diperiksa.
            MekayaChangePassword::class,
        ],
    ],

    'widgets' => [
        'subject' => 'class',
        'prefix' => 'view',
        'exclude' => [
            AccountWidget::class,
            FilamentInfoWidget::class,
        ],
    ],

    // Horizon & Log Viewer access, managed from the Shield role form (Custom tab).
    'custom_permissions' => [
        ...ObservabilityAccess::shieldPermissions(),
        SumoImportRun::PERMISSION => 'Kelola Impor Data Sumo',
    ],

    'discovery' => [
        'discover_all_resources' => false,
        'discover_all_widgets' => false,
        'discover_all_pages' => false,
    ],

    'register_role_policy' => false,
];
