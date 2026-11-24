<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Bitácora de stock: cada cambio del stock de una variante deja una fila (nunca se edita ni se borra).
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->integer('delta');                 // lo que realmente cambió (con signo)
            $table->integer('stock_after');
            $table->string('reason', 20);             // sale | cancel | manual | import
            $table->string('ref', 100)->nullable();   // order:{id}: hace idempotente cada venta/cancelación
            $table->string('note')->nullable();
            $table->json('meta')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['variant_id', 'reason', 'ref']);
            $table->index(['variant_id', 'id']);
        });

        // Cómo se asocia una venta de un canal con una variante del catálogo maestro.
        // size/color vacíos significan «cualquiera». variant_id null = ignorar (no toca el stock).
        Schema::create('stock_links', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 20);
            $table->string('external_id', 100);       // ID de la publicación (ML), SKU (Falabella/Paris), ID de producto (Woo) o ID de variante del POS
            $table->string('size', 50)->default('');
            $table->string('color', 60)->default('');
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->string('source', 10)->default('manual'); // listing | sku | manual
            $table->timestamps();

            $table->unique(['platform', 'external_id', 'size', 'color']);
        });

        Schema::table('channel_listings', function (Blueprint $table) {
            $table->integer('synced_stock')->nullable()->after('last_error');      // último stock enviado al canal
            $table->timestamp('stock_synced_at')->nullable()->after('synced_stock');
            $table->text('stock_error')->nullable()->after('stock_synced_at');
            $table->integer('reported_stock')->nullable()->after('stock_error');   // lo que el canal informó al consultarlo
            $table->timestamp('reported_at')->nullable()->after('reported_stock');
        });
    }

    public function down(): void
    {
        Schema::table('channel_listings', function (Blueprint $table) {
            $table->dropColumn(['synced_stock', 'stock_synced_at', 'stock_error', 'reported_stock', 'reported_at']);
        });
        Schema::dropIfExists('stock_links');
        Schema::dropIfExists('stock_movements');
    }
};
