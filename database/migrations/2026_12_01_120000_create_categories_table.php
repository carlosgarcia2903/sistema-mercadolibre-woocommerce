<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('name');
            $table->string('slug', 160)->unique();
            $table->text('description')->nullable();
            $table->string('seo_title')->nullable();
            $table->string('seo_description', 320)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('category_product', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unique(['category_id', 'product_id']);
        });

        // Las categorías que el importador de WooCommerce dejó como texto en products.attributes pasan a la tabla.
        $rows = DB::table('products')->where('source', 'catalogo')->whereNotNull('attributes')->get(['id', 'attributes']);
        foreach ($rows as $row) {
            $attrs = json_decode($row->attributes, true) ?: [];
            if (!isset($attrs['categories'])) {
                continue;
            }
            foreach ((array) $attrs['categories'] as $c) {
                if (empty($c['slug']) || empty($c['name'])) {
                    continue;
                }
                $categoryId = DB::table('categories')->where('slug', $c['slug'])->value('id')
                    ?? DB::table('categories')->insertGetId(['name' => $c['name'], 'slug' => $c['slug'], 'created_at' => now(), 'updated_at' => now()]);
                DB::table('category_product')->insertOrIgnore(['category_id' => $categoryId, 'product_id' => $row->id]);
            }
            unset($attrs['categories']);
            DB::table('products')->where('id', $row->id)->update(['attributes' => json_encode($attrs, JSON_UNESCAPED_UNICODE)]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('category_product');
        Schema::dropIfExists('categories');
    }
};
