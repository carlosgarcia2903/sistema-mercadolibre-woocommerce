<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listing_drafts', function (Blueprint $table) {
            // En qué plataformas se quiere publicar este borrador: {"site": true, "mercadolibre": false}.
            // null = todas. No forma parte del contenido: cambiarlo no invalida la aprobación.
            $table->json('enabled_channels')->nullable()->after('publish_state');
        });
    }

    public function down(): void
    {
        Schema::table('listing_drafts', function (Blueprint $table) {
            $table->dropColumn('enabled_channels');
        });
    }
};
