<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            // '' (no null) para que la unicidad (producto, talla, color) siga
            // impidiendo duplicados cuando el producto no tiene color, igual que
            // la clave (producto, talla) anterior que usa el POS.
            $table->string('color', 60)->default('')->after('size');
            $table->integer('stock')->default(0)->after('wholesale_price');
            $table->string('ean', 20)->nullable()->after('sku');
        });

        // El índice nuevo se crea antes de borrar el viejo: product_id tiene una
        // FK que necesita siempre un índice que empiece por esa columna.
        Schema::table('product_variants', function (Blueprint $table) {
            $table->unique(['product_id', 'size', 'color'], 'product_variants_product_size_color_unique');
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropUnique(['product_id', 'size']);
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->unique(['product_id', 'size']);
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropUnique('product_variants_product_size_color_unique');
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn(['color', 'stock', 'ean']);
        });
    }
};
