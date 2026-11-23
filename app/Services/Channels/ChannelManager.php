<?php

namespace App\Services\Channels;

use InvalidArgumentException;

class ChannelManager
{
    /** Canales activos del proyecto. Paris queda fuera hasta tener su documentación. */
    const CHANNELS = [
        'mercadolibre' => MercadoLibrePublisher::class,
        'falabella' => FalabellaPublisher::class,
        'site' => SitePublisher::class,
    ];

    public function for(string $platform): ChannelPublisher
    {
        $class = self::CHANNELS[$platform] ?? null;

        if (!$class) {
            throw new InvalidArgumentException("Canal desconocido: {$platform}");
        }

        return app($class);
    }

    public function platforms(): array
    {
        return array_keys(self::CHANNELS);
    }
}
