<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipping_methods', function (Blueprint $table) {
            // Tarifa por región (p. ej. Blue Express): { "Región": { "XS": 3100, "S": 3650, … } } y el tramo de peso que se cobra.
            $table->string('rate_tier', 2)->nullable()->after('communes');
            $table->json('region_rates')->nullable()->after('rate_tier');
        });
    }

    public function down(): void
    {
        Schema::table('shipping_methods', function (Blueprint $table) {
            $table->dropColumn(['rate_tier', 'region_rates']);
        });
    }
};
