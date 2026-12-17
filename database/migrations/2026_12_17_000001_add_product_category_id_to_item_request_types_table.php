<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Mengaitkan tipe pengajuan dengan kategori barang (mis. ASSET/NONASSET dan
 * ATK) supaya pilihan barang tidak tercampur antar kategori. Data lama yang
 * belum punya tautan otomatis diisi bila ada kategori aktif bernama sama.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('item_request_types', function (Blueprint $table): void {
            $table->foreignId('product_category_id')
                ->nullable()
                ->after('pic_division_id')
                ->constrained('product_categories')
                ->nullOnDelete();
        });

        $categoriesByName = [];

        foreach (DB::table('product_categories')->whereNull('deleted_at')->orderBy('id')->get(['id', 'name']) as $category) {
            $key = Str::lower(trim((string) $category->name));

            if ($key !== '' && ! isset($categoriesByName[$key])) {
                $categoriesByName[$key] = (int) $category->id;
            }
        }

        if ($categoriesByName === []) {
            return;
        }

        foreach (DB::table('item_request_types')->whereNull('product_category_id')->get(['id', 'name']) as $type) {
            $key = Str::lower(trim((string) $type->name));

            if (isset($categoriesByName[$key])) {
                DB::table('item_request_types')
                    ->where('id', $type->id)
                    ->update(['product_category_id' => $categoriesByName[$key]]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('item_request_types', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('product_category_id');
        });
    }
};
