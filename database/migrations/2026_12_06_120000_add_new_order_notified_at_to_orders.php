<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Cuándo se avisó por correo de la venta (WooCommerce: solo cuando la orden está pagada).
            $table->timestamp('new_order_notified_at')->nullable()->after('fulfillment_updated_at');
        });

        // Las órdenes de WooCommerce que ya no están «pending» ya se avisaron cuando se crearon: no repetir.
        // Las que siguen pendientes avisarán cuando pasen a «processing».
        DB::table('orders')->where('platform', 'woocommerce')
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'pending'))
            ->update(['new_order_notified_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('new_order_notified_at');
        });
    }
};
