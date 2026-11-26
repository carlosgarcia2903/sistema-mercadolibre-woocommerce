<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Sin clave no se construye el cliente: el chat muestra un mensaje claro.
        $this->app->singleton(\Anthropic\Client::class, function () {
            $key = trim((string) config('services.anthropic.key'));

            if ($key === '') {
                throw new \App\Services\Publisher\MissingApiKeyException();
            }

            return new \Anthropic\Client(apiKey: $key);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        RateLimiter::for('customers', fn () => Limit::perMinute(300)->by('site-customers'));

        // Solo administradores editan lo que ve el público (menús, home, páginas y categorías del sitio).
        Gate::define('manage-site', fn (\App\Models\User $user) => (bool) $user->is_admin);
    }
}
