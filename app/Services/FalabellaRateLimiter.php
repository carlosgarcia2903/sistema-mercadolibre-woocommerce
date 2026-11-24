<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Límite documentado por Falabella para las 5 APIs que generan feed (ProductCreate,
 * ProductUpdate, ProductRemove, Image, UpdateStock): las primeras 50 llamadas no tienen
 * restricción; después debe haber al menos 2 minutos entre llamadas y un máximo de 770 al día.
 * Si se incumple responde 429. Aquí se aplica sobre una ventana móvil de 24 horas, que es la
 * lectura más prudente de «las primeras 50» y «al día» (la documentación no define el corte).
 */
class FalabellaRateLimiter
{
    const FREE_CALLS = 50;
    const MIN_GAP_SECONDS = 120;
    const DAILY_MAX = 770;

    public function waitSeconds(): int
    {
        $since = now()->subDay();
        $calls = DB::table('falabella_api_calls')->where('called_at', '>=', $since);

        $count = (clone $calls)->count();

        if ($count >= self::DAILY_MAX) {
            $oldest = \Illuminate\Support\Carbon::parse((clone $calls)->min('called_at'));

            return max(1, (int) now()->diffInSeconds($oldest->copy()->addDay(), false));
        }

        if ($count >= self::FREE_CALLS) {
            $last = \Illuminate\Support\Carbon::parse((clone $calls)->max('called_at'));

            return max(0, self::MIN_GAP_SECONDS - (int) $last->diffInSeconds(now(), false));
        }

        return 0;
    }

    public function assertAvailable(): void
    {
        if (($wait = $this->waitSeconds()) > 0) {
            throw new FalabellaRateLimitedException($wait);
        }
    }

    public function record(string $action): void
    {
        DB::table('falabella_api_calls')->insert(['action' => $action, 'called_at' => now()]);
    }
}
