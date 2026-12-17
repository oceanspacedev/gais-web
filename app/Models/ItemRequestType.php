<?php

namespace App\Models;

use App\Access\HasVisibility;
use App\Access\Rules\EveryoneGrant;
use App\Access\Visibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * Tipe pengajuan (sumo: ASSET/NONASSET, ATK, NOTA). Flag-nya menentukan alur:
 * wajib lampiran, wajib daftar barang, dan lewat tahap Accounting.
 */
class ItemRequestType extends Model
{
    use HasFactory, HasVisibility, SoftDeletes;

    protected $fillable = [
        'name',
        'pic_division_id',
        'product_category_id',
        'requires_attachment',
        'requires_products',
        'requires_accounting_approval',
        'is_active',
    ];

    protected $casts = [
        'requires_attachment' => 'boolean',
        'requires_products' => 'boolean',
        'requires_accounting_approval' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function picDivision(): BelongsTo
    {
        return $this->belongsTo(Division::class, 'pic_division_id')->withTrashed();
    }

    public function productCategory(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'product_category_id')->withTrashed();
    }

    public function requests(): HasMany
    {
        return $this->hasMany(ItemRequest::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * ID kategori barang untuk tipe ini: pakai tautan eksplisit bila diisi,
     * kalau belum coba cocokkan kategori aktif yang namanya sama persis.
     */
    public function resolvedProductCategoryId(): ?int
    {
        if ($this->product_category_id !== null) {
            return (int) $this->product_category_id;
        }

        $name = Str::lower(trim((string) $this->name));

        if ($name === '') {
            return null;
        }

        $matched = ProductCategory::query()
            ->withoutTrashed()
            ->whereRaw('LOWER(TRIM(name)) = ?', [$name])
            ->orderBy('id')
            ->value('id');

        return $matched !== null ? (int) $matched : null;
    }

    /**
     * Kueri barang aktif yang boleh diajukan untuk tipe pengajuan ini.
     *
     * @return Builder<Product>
     */
    public function allowedProductsQuery(): Builder
    {
        $query = Product::query();
        $categoryId = $this->resolvedProductCategoryId();

        if ($categoryId !== null) {
            $query->where('products.product_category_id', $categoryId);
        }

        return $query;
    }

    public function allowsProduct(Product $product): bool
    {
        $categoryId = $this->resolvedProductCategoryId();

        if ($categoryId === null) {
            return true;
        }

        return $product->product_category_id !== null && (int) $product->product_category_id === $categoryId;
    }

    /**
     * Semua record terlihat; pembatasan hanya lewat izin Shield di policy.
     */
    public static function visibility(): Visibility
    {
        return Visibility::make()->grant(new EveryoneGrant);
    }
}
