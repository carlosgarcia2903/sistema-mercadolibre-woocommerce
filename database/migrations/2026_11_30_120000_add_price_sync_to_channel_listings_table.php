<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_listings', function (Blueprint $table) {
            // Precio propio de esta plataforma (null = igual al del sitio, que es product_variants.sale_price).
            $table->unsignedInteger('price')->nullable()->after('reported_at');
            $table->unsignedInteger('synced_price')->nullable()->after('price');   // último precio que quedó en el canal
            $table->timestamp('price_synced_at')->nullable()->after('synced_price');
            $table->text('price_error')->nullable()->after('price_synced_at');
            $table->boolean('price_held')->default(false)->after('price_error');      // cambio grande esperando confirmación
            $table->boolean('price_confirmed')->default(false)->after('price_held');  // confirmado: se envía en la próxima pasada
        });

        // Lo ya publicado salió a un precio conocido (viene en el cuerpo que se envió al canal).
        DB::table('channel_listings')->whereNotNull('external_id')->whereNotNull('last_payload')
            ->whereIn('platform', ['mercadolibre'])->orderBy('id')->get(['id', 'last_payload'])
            ->each(function ($row) {
                $price = json_decode($row->last_payload, true)['price'] ?? null;
                if (is_numeric($price) && (int) $price > 0) {
                    DB::table('channel_listings')->where('id', $row->id)->update(['synced_price' => (int) $price]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('channel_listings', function (Blueprint $table) {
            $table->dropColumn(['price', 'synced_price', 'price_synced_at', 'price_error', 'price_held', 'price_confirmed']);
        });
    }
};
