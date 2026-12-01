<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipping_methods', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('description', 300)->nullable();
            $table->unsignedInteger('price')->default(0);
            $table->unsignedInteger('seller_cost')->nullable();   // lo que paga la tienda; null = igual al precio
            $table->unsignedInteger('free_from')->nullable();
            $table->json('regions')->nullable();
            $table->json('communes')->nullable();
            $table->boolean('is_pickup')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // Datos propios de las órdenes del sitio (la orden en sí vive en `orders` con platform='web').
        Schema::create('web_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->string('idempotency_key', 100)->unique();
            $table->string('request_hash', 64);
            $table->string('access_salt', 40);
            $table->string('contact_name', 120);
            $table->string('contact_email', 190);
            $table->string('contact_phone', 30);
            $table->unsignedBigInteger('shipping_method_id')->nullable();
            $table->string('shipping_method_name', 80);
            $table->boolean('is_pickup')->default(false);
            $table->unsignedInteger('shipping_charged')->default(0);
            $table->string('address', 200)->nullable();
            $table->string('commune', 80)->nullable();
            $table->string('region', 80)->nullable();
            $table->string('notes', 500)->nullable();
            $table->string('tracking_carrier', 60)->nullable();
            $table->string('tracking_number', 80)->nullable();
            $table->string('tracking_url', 500)->nullable();
            $table->string('mp_preference_id', 100)->nullable();
            $table->string('mp_payment_id', 40)->nullable()->index();
            $table->string('payment_status', 30)->nullable();
            $table->string('payment_detail', 80)->nullable();
            $table->string('payment_url', 600)->nullable();
            $table->string('review_note', 300)->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('paid_notified_at')->nullable();
            $table->dateTime('dispatch_notified_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_orders');
        Schema::dropIfExists('shipping_methods');
    }
};
