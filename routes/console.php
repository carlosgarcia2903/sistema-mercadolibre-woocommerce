<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Sincronización incremental (desde las 00:00 de ayer) — cada 30 minutos
Schedule::command('sync:woocommerce')->everyThirtyMinutes()->when(fn () => !config('services.woocommerce.retired'))->withoutOverlapping();
Schedule::command('sync:mercadolibre')->everyThirtyMinutes()->withoutOverlapping();
Schedule::command('sync:falabella')->everyThirtyMinutes()->withoutOverlapping();
// Órdenes del sitio: concilia con Mercado Pago (por si se pierde un aviso) y expira las impagas.
Schedule::command('web:reconcile')->everyTenMinutes()->withoutOverlapping();
Schedule::command('web:reconcile --paid')->dailyAt('04:00')->withoutOverlapping();
Schedule::command('stock:push')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('price:push')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('falabella:poll-feeds')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('sync:paris')->everyThirtyMinutes()->withoutOverlapping();
Schedule::command('sync:ml-updates')->hourly()->withoutOverlapping();
Schedule::command('sync:ml-claims')->everyThirtyMinutes()->withoutOverlapping();
Schedule::command('ml:refresh-token')->cron('0 */5 * * *');

// Facturación (RCV del SII): domingos 23:30 (el cron de cPanel solo corre en :00 y :30), solo si SIMPLEAPI_AUTO_SYNC=true.
Schedule::command('facturacion:sync --auto')->weeklyOn(0, '23:30')->when(fn () => config('services.simpleapi.auto_sync'));

// Publicador IA: procesa los turnos del chat en cola. En cPanel el cron solo ejecuta
// schedule:run cada minuto, así que el worker corre ~55 s y termina (sin quedar colgado).
Schedule::command('queue:work --stop-when-empty --max-time=55 --tries=3')->everyMinute()->withoutOverlapping();
