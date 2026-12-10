<?php

namespace App\Models;

use App\Access\HasVisibility;
use App\Access\Rules\EveryoneGrant;
use App\Access\Visibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * Lokasi / cakupan laporan gangguan (menu Lapor Gangguan > Lokasi / Cakupan):
 * tempat atau cakupan gangguan yang dipilih pelapor, beserta PIC GA-nya. Dulu
 * "Jenis Gangguan" (sumo: problem_report_categories); nama tabel dan model
 * dipertahankan supaya riwayat laporan dan impor sumo tetap utuh.
 *
 * Yang nonaktif (termasuk semua jenis gangguan lama) tidak bisa dipilih untuk
 * laporan baru, tetapi tetap menjadi label laporan lamanya.
 */
class ProblemReportCategory extends Model
{
    use HasFactory, HasVisibility, SoftDeletes;

    /**
     * Izin yang wajib dipegang PIC supaya bisa menindaklanjuti laporan; sama
     * dengan yang diperiksa ProblemReportPolicy::process().
     */
    public const PIC_PERMISSION = 'Process:ProblemReport';

    protected $fillable = ['name', 'is_active'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    protected $attributes = [
        'is_active' => true,
    ];

    public function reports(): HasMany
    {
        return $this->hasMany(ProblemReport::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('is_active'), true);
    }

    /**
     * Masih ada lokasi/cakupan yang bisa dipilih pelapor? Selama belum ada (GA
     * belum mengisi master), form laporan tidak menanyakannya dan laporan dibuat
     * tanpa lokasi, supaya karyawan tetap bisa melapor.
     */
    public static function hasActive(): bool
    {
        return self::query()->active()->exists();
    }

    /**
     * Nama untuk pilihan saring: yang nonaktif diberi tanda.
     */
    public function optionLabel(): string
    {
        return $this->is_active ? (string) $this->name : "{$this->name} (nonaktif)";
    }

    /**
     * Pilihan saring di daftar laporan dan dasbor: yang aktif lebih dulu, yang
     * nonaktif tetap ada supaya laporan lamanya bisa disaring.
     *
     * @return array<int, string>
     */
    public static function filterOptions(): array
    {
        return self::query()
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (self $location): array => [$location->getKey() => $location->optionLabel()])
            ->all();
    }

    /**
     * PIC lokasi/cakupan ini: penerima notifikasi laporan baru (lihat
     * ProblemReportNotifier). Diatur admin di form, bukan ditulis di kode.
     */
    public function pics(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'problem_report_category_user')->withTimestamps();
    }

    /**
     * Batasi $query (user) ke kandidat PIC yang boleh dipilih $viewer: pemegang
     * izin proses laporan gangguan yang loginnya aktif, di badan usaha yang
     * boleh dilihat $viewer (User::visibility()). PIC yang sudah terpasang di
     * $category tetap ikut selama boleh dilihat $viewer, supaya PIC yang izinnya
     * sudah dicabut masih bisa dilepas; PIC di luar jangkauan $viewer tidak
     * tampil dan tidak tersentuh saat form disimpan.
     */
    public static function constrainPicCandidates(Builder $query, User $viewer, ?self $category = null): Builder
    {
        return $query
            ->visibleTo($viewer)
            ->where(function (Builder $candidates) use ($category): void {
                $candidates->where(fn (Builder $processors): Builder => self::whereMayProcessReports($processors));

                if ($category?->exists) {
                    $candidates->orWhereIn(
                        $candidates->qualifyColumn('id'),
                        DB::table('problem_report_category_user')
                            ->where('problem_report_category_id', $category->getKey())
                            ->select('user_id'),
                    );
                }
            });
    }

    /**
     * Izin dibuat migrasi modul sumo; di database yang belum memilikinya tidak
     * ada kandidat sama sekali.
     */
    private static function whereMayProcessReports(Builder $query): Builder
    {
        try {
            $query->permission(self::PIC_PERMISSION);
        } catch (PermissionDoesNotExist) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereNull($query->qualifyColumn('login_disabled_at'));
    }

    /**
     * Semua record terlihat; pembatasan hanya lewat izin Shield di policy.
     */
    public static function visibility(): Visibility
    {
        return Visibility::make()->grant(new EveryoneGrant);
    }
}
