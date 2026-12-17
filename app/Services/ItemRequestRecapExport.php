<?php

namespace App\Services;

use App\Enums\ItemRequestApprovalType;
use App\Enums\ItemRequestClientStatus;
use App\Enums\ItemRequestRecapStatus;
use App\Filament\Resources\ItemRequestResource;
use App\Models\Area;
use App\Models\Division;
use App\Models\ItemRequest;
use App\Models\ItemRequestType;
use App\Models\Product;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * Rekap per Divisi (sumo: RequestExport): pivot Barang x Divisi untuk satu
 * area, satu tipe pengajuan, dan rentang tanggal pengajuan. Jumlah memakai
 * qty_approved bila sudah diisi, kalau belum qty_request; divisi diambil dari
 * divisi pemohon saat ini.
 *
 * Tata letaknya sama dengan sumo supaya kolom divisi bisa langsung di-copy ke
 * rekap lama: baris barang adalah seluruh katalog kategori barang yang namanya
 * sama dengan tipe pengajuan (ATK → kategori ATK), urut id, termasuk yang tidak
 * diajukan; angka nol ditulis sebagai sel kosong. Barang yang diajukan tapi di
 * luar katalog itu (kategori lain atau sudah dihapus) ditambahkan di bawah
 * katalog supaya totalnya tetap utuh; sumo membuangnya.
 *
 * Hanya pengajuan yang boleh dilihat $viewer (aturan ItemRequestResource) yang
 * dihitung, jadi angkanya sama dengan yang tampil di daftar.
 */
final class ItemRequestRecapExport implements FromArray, ShouldAutoSize, WithHeadings, WithStrictNullComparison, WithTitle
{
    public const TOTAL_ITEMS_LABEL = 'Total Item per Divisi';

    public const TOTAL_COST_LABEL = 'Total Biaya per Divisi';

    /** @var Collection<int, Division>|null */
    private ?Collection $divisions = null;

    /** @var Collection<int, Product>|null */
    private ?Collection $products = null;

    /** @var array<string, float>|null kunci "product_id:division_id" */
    private ?array $totals = null;

    public function __construct(
        private readonly User $viewer,
        private readonly Area $area,
        private readonly ItemRequestType $type,
        private readonly CarbonInterface $from,
        private readonly CarbonInterface $until,
        private readonly ItemRequestRecapStatus $status = ItemRequestRecapStatus::NotCancelled,
    ) {}

    public function title(): string
    {
        return 'Rekap per Divisi';
    }

    public function fileName(): string
    {
        return sprintf(
            'rekap-pengajuan-%s-%s-%s-%s.xlsx',
            Str::slug($this->type->name) ?: 'tipe',
            Str::slug($this->area->name) ?: 'area',
            $this->from->format('Ymd'),
            $this->until->format('Ymd'),
        );
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return [
            'Barang',
            'Tipe Unit',
            'Harga',
            ...$this->divisions()->pluck('name')->all(),
            'Total Item',
            'Total Biaya',
        ];
    }

    /**
     * Satu baris per barang, lalu dua baris footer total per divisi.
     *
     * @return list<list<int|float|string|null>>
     */
    public function array(): array
    {
        $divisions = $this->divisions();
        $totals = $this->totals();

        $itemsByDivision = $divisions->mapWithKeys(fn (Division $division): array => [$division->id => 0.0])->all();
        $costByDivision = $itemsByDivision;
        $rows = [];

        foreach ($this->products() as $product) {
            $price = (float) $product->price;
            $quantities = [];

            foreach ($divisions as $division) {
                $qty = $totals["{$product->id}:{$division->id}"] ?? 0.0;
                $quantities[] = $qty;
                $itemsByDivision[$division->id] += $qty;
                $costByDivision[$division->id] += $qty * $price;
            }

            $totalItems = array_sum($quantities);

            $rows[] = [
                $product->name,
                $product->unitType?->name,
                self::cell($price),
                ...array_map(self::cell(...), $quantities),
                self::cell($totalItems),
                self::cell($totalItems * $price),
            ];
        }

        $rows[] = [
            self::TOTAL_ITEMS_LABEL,
            null,
            null,
            ...array_map(self::cell(...), array_values($itemsByDivision)),
            self::cell(array_sum($itemsByDivision)),
            null,
        ];

        $rows[] = [
            self::TOTAL_COST_LABEL,
            null,
            null,
            ...array_map(self::cell(...), array_values($costByDivision)),
            null,
            self::cell(array_sum($costByDivision)),
        ];

        return $rows;
    }

    /**
     * Divisi aktif (belum dihapus) di area ini, urut nama.
     *
     * @return Collection<int, Division>
     */
    public function divisions(): Collection
    {
        return $this->divisions ??= Division::query()
            ->where('area_id', $this->area->id)
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /**
     * Katalog barang aktif di kategori yang namanya sama dengan tipe pengajuan,
     * urut id seperti sumo, lalu barang lain yang ikut diajukan (kategori lain
     * atau sudah dihapus), juga urut id.
     *
     * @return Collection<int, Product>
     */
    public function products(): Collection
    {
        if ($this->products !== null) {
            return $this->products;
        }

        $categoryId = $this->type->resolvedProductCategoryId();

        $catalog = $categoryId === null
            ? new Collection
            : Product::query()
                ->with('unitType')
                ->whereHas('category', fn (Builder $category): Builder => $category
                    ->withoutTrashed()
                    ->whereKey($categoryId))
                ->orderBy('id')
                ->get();

        $requestedIds = collect(array_keys($this->totals()))
            ->map(fn (string $key): int => (int) Str::before($key, ':'))
            ->unique()
            ->diff($catalog->modelKeys())
            ->all();

        $others = $requestedIds === [] ? new Collection : Product::withTrashed()
            ->with('unitType')
            ->whereKey($requestedIds)
            ->orderBy('id')
            ->get();

        return $this->products = $catalog->concat($others);
    }

    /**
     * SUM(COALESCE(qty_approved, qty_request)) per barang per divisi pemohon.
     *
     * @return array<string, float>
     */
    public function totals(): array
    {
        if ($this->totals !== null) {
            return $this->totals;
        }

        $rows = $this->applyStatusFilter($this->matchingRequests())
            ->join('item_request_details', 'item_request_details.item_request_id', '=', 'item_requests.id')
            ->join('users', 'users.id', '=', 'item_requests.user_id')
            ->join('divisions', 'divisions.id', '=', 'item_requests.division_id')
            ->where('divisions.area_id', $this->area->id)
            ->whereNull('divisions.deleted_at')
            ->whereNull('item_request_details.deleted_at')
            ->whereNotNull('item_request_details.product_id')
            ->toBase()
            ->selectRaw('item_request_details.product_id, divisions.id AS division_id, SUM(COALESCE(item_request_details.qty_approved, item_request_details.qty_request)) AS total_qty')
            ->groupBy('item_request_details.product_id', 'divisions.id')
            ->get();

        $totals = [];

        foreach ($rows as $row) {
            $totals["{$row->product_id}:{$row->division_id}"] = (float) $row->total_qty;
        }

        return $this->totals = $totals;
    }

    /**
     * Pengajuan tipe ini dalam rentang tanggal yang boleh dilihat viewer
     * (visibilitas, badan usaha, dan soft delete ikut aturan resource).
     *
     * @return Builder<ItemRequest>
     */
    private function matchingRequests(): Builder
    {
        $query = ItemRequestResource::scopeToViewer(ItemRequest::query(), $this->viewer);

        return $query
            ->where('item_requests.item_request_type_id', $this->type->id)
            ->whereBetween('item_requests.requested_at', [
                $this->from->copy()->startOfDay(),
                $this->until->copy()->endOfDay(),
            ]);
    }

    /**
     * Arti tiap pilihan sama dengan switch filter_request di sumo.
     *
     * @param  Builder<ItemRequest>  $query
     * @return Builder<ItemRequest>
     */
    private function applyStatusFilter(Builder $query): Builder
    {
        $notCancelled = fn (Builder $q): Builder => $q->where('item_requests.client_status', '!=', ItemRequestClientStatus::Cancelled->value);

        return match ($this->status) {
            ItemRequestRecapStatus::AwaitingExecutor => $this->whereExecutorApproval($notCancelled($query), approved: false),
            ItemRequestRecapStatus::ProcessedByExecutor => $this->whereExecutorApproval($notCancelled($query), approved: true),
            ItemRequestRecapStatus::NotCancelled => $notCancelled($query),
            ItemRequestRecapStatus::Cancelled => $query->where('item_requests.client_status', ItemRequestClientStatus::Cancelled->value),
            ItemRequestRecapStatus::Closed => $query->where('item_requests.client_status', ItemRequestClientStatus::Closed->value),
        };
    }

    /**
     * @param  Builder<ItemRequest>  $query
     * @return Builder<ItemRequest>
     */
    private function whereExecutorApproval(Builder $query, bool $approved): Builder
    {
        return $query->whereHas('approvals', fn (Builder $approvals): Builder => $approvals
            ->where('item_request_approvals.approval_type', ItemRequestApprovalType::Executor->value)
            ->when(
                $approved,
                fn (Builder $q): Builder => $q->whereNotNull('item_request_approvals.approved_by_user_id'),
                fn (Builder $q): Builder => $q->whereNull('item_request_approvals.approved_by_user_id'),
            ));
    }

    /**
     * Nol jadi sel kosong seperti sumo; angka bulat ditulis tanpa desimal
     * supaya sel Excel tidak menampilkan 3.0.
     */
    private static function cell(float $value): int|float|null
    {
        $rounded = round($value, 2);

        if ($rounded == 0) {
            return null;
        }

        return floor($rounded) === $rounded ? (int) $rounded : $rounded;
    }
}
