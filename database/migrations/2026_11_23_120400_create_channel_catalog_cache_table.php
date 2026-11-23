<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channel_catalog_cache', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 20);
            $table->string('kind', 20);
            $table->string('key', 100);
            $table->json('data');
            $table->timestamp('fetched_at');
            $table->timestamps();

            $table->unique(['platform', 'kind', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_catalog_cache');
    }
};
