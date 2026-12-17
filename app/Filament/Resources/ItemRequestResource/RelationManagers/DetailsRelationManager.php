<?php

namespace App\Filament\Resources\ItemRequestResource\RelationManagers;

use App\Enums\ItemRequestClientStatus;
use App\Exceptions\ItemRequestException;
use App\Models\ItemRequest;
use App\Models\ItemRequestDetail;
use App\Models\ItemRequestType;
use App\Models\Product;
use App\Services\ItemRequestWorkflow;
use Closure;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Barang yang diajukan. Jumlah disetujui diisi manager; barang hanya bisa
 * ditambah/dihapus selama pengajuan masih menunggu.
 */
class DetailsRelationManager extends RelationManager
{
    protected static string $relationship = 'details';

    protected static ?string $title = 'Barang yang Diajukan';

    /**
     * Relation manager di halaman detail bawaan Filament hanya-baca; di sini
     * riwayat memang diisi dari halaman detail, jadi hak akses mengikuti policy.
     */
    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->columns(2)
            ->schema([
                Select::make('product_id')
                    ->label('Barang')
                    ->options(fn (?ItemRequestDetail $record): array => $this->productOptions($record))
                    ->rule(fn (?ItemRequestDetail $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        if (blank($value)) {
                            return;
                        }

                        if ($record instanceof ItemRequestDetail && (int) $value === (int) $record->product_id) {
                            return;
                        }

                        $type = $this->request()->type;

                        if (! $type instanceof ItemRequestType) {
                            return;
                        }

                        try {
                            app(ItemRequestWorkflow::class)->assertProductsAllowedForType(
                                $type,
                                [(int) $value],
                                existingRequest: $this->request(),
                                ignoreDetailId: $record?->id,
                            );
                        } catch (ItemRequestException $exception) {
                            $fail($exception->getMessage());
                        }
                    })
                    ->searchable()
                    ->required()
                    ->columnSpanFull(),
                TextInput::make('qty_request')
                    ->label('Jumlah Diminta')
                    ->numeric()
                    ->minValue(0.01)
                    ->required(),
                TextInput::make('qty_approved')
                    ->label('Jumlah Disetujui')
                    ->numeric()
                    ->minValue(0)
                    ->visible(fn (): bool => $this->canApproveQty()),
                TextInput::make('description')
                    ->label('Keterangan')
                    ->maxLength(255)
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('product.unitType'))
            ->columns([
                TextColumn::make('product.name')->label('Barang')->weight('bold')->wrap()->placeholder('(barang dihapus)')
                    ->description(fn (ItemRequestDetail $record): ?string => $record->description),
                TextColumn::make('qty_request')->label('Diminta')->numeric(decimalPlaces: 0)->alignEnd()
                    ->suffix(fn (ItemRequestDetail $record): string => $record->product?->unitType ? ' '.$record->product->unitType->name : ''),
                TextColumn::make('qty_approved')->label('Disetujui')->numeric(decimalPlaces: 0)->alignEnd()->placeholder('Belum')
                    ->suffix(fn (ItemRequestDetail $record): string => $record->product?->unitType ? ' '.$record->product->unitType->name : ''),
                TextColumn::make('product.price')->label('Harga')->money('IDR', decimalPlaces: 0)->alignEnd()->placeholder('-'),
                TextColumn::make('line_total')->label('Subtotal')->weight('semibold')->alignEnd()
                    ->state(fn (ItemRequestDetail $record): string => 'Rp '.number_format($record->lineTotal(), 0, ',', '.')),
            ])
            ->filters([
                TrashedFilter::make(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Tambah Barang')
                    ->visible(fn (): bool => $this->canEditItems()),
            ])
            ->recordActions([
                EditAction::make()
                    ->visible(fn (): bool => $this->canEditItems() || $this->canApproveQty()),
                DeleteAction::make()
                    ->visible(fn (): bool => $this->canEditItems()),
                RestoreAction::make()
                    ->hidden(fn (): bool => ! $this->canEditItems()),
                ForceDeleteAction::make()
                    ->hidden(fn (): bool => ! $this->canEditItems()),
            ]);
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof ItemRequest && (bool) $ownerRecord->type?->requires_products
            || ($ownerRecord instanceof ItemRequest && $ownerRecord->details()->exists());
    }

    /**
     * Pilihan barang yang boleh ditambahkan pada pengajuan ini. Bila sedang
     * mengubah baris lama, barang lama tetap disertakan supaya qty_approved atau
     * keterangannya masih bisa diperbarui.
     *
     * @return array<int, string>
     */
    private function productOptions(?ItemRequestDetail $record): array
    {
        $request = $this->request();
        $type = $request->type;

        $query = $type instanceof ItemRequestType
            ? $type->allowedProductsQuery()
            : Product::query();

        if ($type instanceof ItemRequestType && $type->resolvedProductCategoryId() === null) {
            $lockedCategoryIds = $request->details()
                ->join('products', 'products.id', '=', 'item_request_details.product_id')
                ->when($record !== null, fn (Builder $details) => $details->where('item_request_details.id', '!=', $record->id))
                ->whereNotNull('products.product_category_id')
                ->distinct()
                ->pluck('products.product_category_id');

            if ($lockedCategoryIds->count() === 1) {
                $query->where('products.product_category_id', (int) $lockedCategoryIds->first());
            }
        }

        $options = $query
            ->with('unitType')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Product $product): array => [$product->id => $product->label()])
            ->all();

        if ($record instanceof ItemRequestDetail && $record->product_id !== null && ! array_key_exists((int) $record->product_id, $options)) {
            $current = $record->product()->withTrashed()->with('unitType')->first();

            if ($current instanceof Product) {
                $options = [$current->id => $current->label()] + $options;
            }
        }

        return $options;
    }

    private function request(): ItemRequest
    {
        /** @var ItemRequest $record */
        $record = $this->getOwnerRecord();

        return $record;
    }

    private function isFinal(): bool
    {
        return in_array($this->request()->client_status, [ItemRequestClientStatus::Accepted, ItemRequestClientStatus::Cancelled], true);
    }

    private function canEditItems(): bool
    {
        $user = auth()->user();

        return $user !== null
            && ! $this->request()->trashed()
            && $this->request()->client_status === ItemRequestClientStatus::Waiting
            && ($this->request()->isOwnedBy($user) || $user->can('update', $this->request()));
    }

    private function canApproveQty(): bool
    {
        $user = auth()->user();

        return ! $this->isFinal()
            && ! $this->request()->trashed()
            && ($user?->can('approveManager', ItemRequest::class) ?? false)
            && app(ItemRequestWorkflow::class)->canApproveQuantity($user, $this->request());
    }
}
