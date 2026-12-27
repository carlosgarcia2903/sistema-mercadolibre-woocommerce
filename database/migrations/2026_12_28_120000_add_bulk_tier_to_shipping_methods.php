<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('shipping_methods', function (Blueprint $table) {
            $table->unsignedInteger('bulk_over_units')->nullable()->after('rate_tier');
            $table->string('bulk_rate_tier', 4)->nullable()->after('bulk_over_units');
        });
        // Regla del negocio: con más de 30 unidades el pedido va en tramo M.
        DB::table('shipping_methods')->whereNotNull('rate_tier')->update(['bulk_over_units' => 30, 'bulk_rate_tier' => 'M']);
    }

    public function down(): void
    {
        Schema::table('shipping_methods', fn (Blueprint $table) => $table->dropColumn(['bulk_over_units', 'bulk_rate_tier']));
    }
};
