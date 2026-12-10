<?php

namespace App\Models;

use App\Access\HasVisibility;
use App\Access\Rules\BusinessEntityRule;
use App\Access\Rules\DivisionMemberGrant;
use App\Access\Rules\OwnerGrant;
use App\Access\Rules\PermissionGrant;
use App\Access\Visibility;
use App\Enums\ProblemReportStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Laporan gangguan ke GA (sumo: problem_report). GA mengubah status dan mengisi
 * hasil; pelapor mengonfirmasi (client_status 1), atau otomatis 24 jam setelah ditutup.
 */
class ProblemReport extends Model
{
    use HasFactory, HasVisibility, SoftDeletes;

    public const CLIENT_WAITING = 0;

    public const CLIENT_CONFIRMED = 1;

    protected $fillable = [
        'code',
        'user_id',
        'division_id',
        'problem_report_category_id',
        'business_entity_id',
        'reported_at',
        'title',
        'description',
        'photo_before',
        'photo_after',
        'status',
        'scheduled_at',
        'client_status',
        'review_user',
        'closed_by_user_id',
        'closed_at',
        'result_desc',
    ];

    protected $casts = [
        'reported_at' => 'datetime',
        'scheduled_at' => 'date',
        'closed_at' => 'datetime',
        'status' => ProblemReportStatus::class,
        'client_status' => 'integer',
    ];

    protected $attributes = [
        'status' => 'PENDING',
        'client_status' => 0,
    ];

    protected static function booted(): void
    {
        // Divisi/toko pelapor saat laporan dibuat; tidak ikut berubah bila pelapor pindah divisi.
        static::creating(function (self $report): void {
            if ($report->division_id === null && $report->user_id !== null) {
                $report->division_id = User::query()->whereKey($report->user_id)->value('division_id');
            }
        });

        static::created(function (self $report): void {
            if (blank($report->code)) {
                $report->forceFill(['code' => config('item-request.problem_report_code_prefix', 'PR').$report->id])->saveQuietly();
            }
        });
    }

    /**
     * Pelapor melihat laporannya sendiri dan laporan divisi/tokonya
     * (problem_reports.division_id); GA, yaitu pemegang "Lihat Data Semua
     * User", melihat semua laporan apa pun divisinya sendiri. Semuanya dibatasi
     * badan usaha laporan (kosong = semua).
     */
    public static function visibility(): Visibility
    {
        return Visibility::make()
            ->require(new BusinessEntityRule)
            ->grant(
                new PermissionGrant('ViewAll:ProblemReport'),
                new OwnerGrant,
                new DivisionMemberGrant,
            );
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Divisi/toko pelapor saat laporan dibuat.
     */
    public function division(): BelongsTo
    {
        return $this->belongsTo(Division::class)->withTrashed();
    }

    /**
     * Lokasi / cakupan gangguan yang dipilih pelapor (dulu jenis gangguan).
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ProblemReportCategory::class, 'problem_report_category_id')->withTrashed();
    }

    public function businessEntity(): BelongsTo
    {
        return $this->belongsTo(BusinessEntity::class)->withTrashed();
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    /**
     * Belum dikonfirmasi pelapor; membatasi satu laporan terbuka per pelapor.
     */
    public function scopeAwaitingClient(Builder $query): Builder
    {
        return $query->where('client_status', self::CLIENT_WAITING);
    }

    public function isConfirmed(): bool
    {
        return (int) $this->client_status === self::CLIENT_CONFIRMED;
    }

    public function isOwnedBy(?User $user): bool
    {
        return $user !== null && (int) $this->user_id === (int) $user->id;
    }
}
