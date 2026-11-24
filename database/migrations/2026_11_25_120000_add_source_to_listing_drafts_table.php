<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listing_drafts', function (Blueprint $table) {
            // ai: lo guardó Claude · manual: lo editó una persona en las vistas previas.
            $table->string('source', 10)->default('ai')->after('version');
            // Una edición manual debe llegar a Claude en el siguiente mensaje para que no la pise.
            $table->boolean('seen_by_ai')->default(true)->after('source');
        });
    }

    public function down(): void
    {
        Schema::table('listing_drafts', function (Blueprint $table) {
            $table->dropColumn(['source', 'seen_by_ai']);
        });
    }
};
