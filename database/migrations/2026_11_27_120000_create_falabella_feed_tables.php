<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Falabella procesa ProductCreate/Image/UpdateStock de forma asíncrona: cada llamada
        // devuelve un feed cuyo resultado hay que consultar después (FeedStatus).
        Schema::create('channel_feeds', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 20);
            $table->string('feed_id')->unique();
            $table->string('action', 30);
            $table->string('status', 20)->default('Queued'); // Queued | Processing | Finished | Canceled | Error
            $table->unsignedInteger('total_records')->default(0);
            $table->unsignedInteger('processed_records')->default(0);
            $table->unsignedInteger('failed_records')->default(0);
            $table->json('errors')->nullable();
            $table->json('listing_ids')->nullable();
            $table->json('next')->nullable();        // paso siguiente pendiente (p. ej. enviar las fotos)
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['platform', 'status']);
        });

        // Libro de llamadas asíncronas para respetar el límite de Falabella (ver FalabellaRateLimiter).
        Schema::create('falabella_api_calls', function (Blueprint $table) {
            $table->id();
            $table->string('action', 30);
            $table->timestamp('called_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('falabella_api_calls');
        Schema::dropIfExists('channel_feeds');
    }
};
