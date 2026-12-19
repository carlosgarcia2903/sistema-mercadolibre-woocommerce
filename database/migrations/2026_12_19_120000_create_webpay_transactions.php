<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Un intento de pago con Webpay Plus. Una orden puede tener varios (token vencido, pago abortado…).
        Schema::create('webpay_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('web_order_id')->constrained()->cascadeOnDelete();
            $table->string('token', 100)->unique();
            $table->string('buy_order', 26)->unique();
            $table->unsignedInteger('amount');
            $table->string('url', 300);
            // created → authorized | failed | aborted | timeout (lo que sabemos nosotros; el detalle va en `data`)
            $table->string('status', 20)->default('created');
            $table->json('data')->nullable();
            $table->dateTime('committed_at')->nullable();
            $table->timestamps();
        });

        Schema::table('web_orders', function (Blueprint $table) {
            $table->string('payment_gateway', 20)->default('mercadopago')->after('payment_url');
        });
    }

    public function down(): void
    {
        Schema::table('web_orders', fn (Blueprint $table) => $table->dropColumn('payment_gateway'));
        Schema::dropIfExists('webpay_transactions');
    }
};
