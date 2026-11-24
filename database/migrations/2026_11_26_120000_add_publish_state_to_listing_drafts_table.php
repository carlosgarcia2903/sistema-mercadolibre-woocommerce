<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listing_drafts', function (Blueprint $table) {
            // Estado de publicación por canal: {"mercadolibre": {"state": "running|done|failed", "message": "...", "at": "..."}}
            $table->json('publish_state')->nullable()->after('payload_hash');
        });
    }

    public function down(): void
    {
        Schema::table('listing_drafts', function (Blueprint $table) {
            $table->dropColumn('publish_state');
        });
    }
};
