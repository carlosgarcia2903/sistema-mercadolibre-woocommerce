<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('publisher_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title')->nullable();
            $table->string('state', 20)->default('idle'); // idle | running | error
            $table->text('error')->nullable();
            $table->timestamps();
        });

        // Una fila = un mensaje de la API de Claude (rol + bloques de contenido tal
        // cual los emite/espera la API, incluidos `thinking` y `tool_use`). Es solo
        // de agregado: no se edita ni se borra un mensaje pasado para no invalidar el
        // razonamiento guardado en los bloques `thinking`.
        Schema::create('publisher_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('publisher_conversations')->cascadeOnDelete();
            $table->string('role', 10);
            $table->json('content');
            $table->json('images')->nullable();        // rutas de las fotos adjuntas (solo mensajes del usuario)
            $table->boolean('visible')->default(true); // false: resultados de herramientas
            $table->string('model', 60)->nullable();
            $table->string('stop_reason', 30)->nullable();
            $table->unsignedInteger('tokens_in')->default(0);
            $table->unsignedInteger('tokens_out')->default(0);
            $table->unsignedInteger('tokens_cache_read')->default(0);
            $table->unsignedInteger('tokens_cache_write')->default(0);
            $table->decimal('cost_usd', 10, 4)->default(0);
            $table->timestamps();

            $table->index(['conversation_id', 'id']);
            $table->index('created_at');
        });

        Schema::create('listing_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('publisher_conversations')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('version');
            $table->json('payload');
            $table->string('status', 20)->default('draft'); // draft | approved | publishing | published | failed
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('payload_hash', 64)->nullable();
            $table->timestamps();

            $table->unique(['conversation_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listing_drafts');
        Schema::dropIfExists('publisher_messages');
        Schema::dropIfExists('publisher_conversations');
    }
};
