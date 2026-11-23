<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Una fila por (variante, canal): en Mercado Libre cada talla/color es un
        // ítem propio; en Falabella y el sitio puede haber también una a nivel producto.
        Schema::create('channel_listings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->string('platform', 20);
            $table->string('external_id')->nullable();
            $table->string('external_url')->nullable();
            $table->string('status', 20)->default('pending');
            $table->json('last_payload')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['product_id', 'platform']);
            $table->unique(['platform', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_listings');
    }
};
