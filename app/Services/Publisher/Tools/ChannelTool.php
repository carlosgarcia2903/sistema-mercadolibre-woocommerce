<?php

namespace App\Services\Publisher\Tools;

use App\Services\Channels\ChannelManager;
use App\Services\Channels\ChannelNotImplementedException;
use App\Services\Channels\ChannelPublisher;
use App\Services\Publisher\ToolFailure;

/** Base de las herramientas que consultan un canal (elige el adaptador por `channel`). */
abstract class ChannelTool implements PublisherTool
{
    public function __construct(protected ChannelManager $channels)
    {
    }

    protected function channelProperty(): array
    {
        return [
            'type' => 'string',
            'enum' => config('publisher.channels'),
            'description' => 'Canal: "mercadolibre" o "site" (el sitio web propio).',
        ];
    }

    protected function channel(array $input): ChannelPublisher
    {
        $channel = (string) ($input['channel'] ?? '');

        if (!in_array($channel, config('publisher.channels'), true)) {
            throw new ToolFailure("Canal «{$channel}» no disponible. Usa uno de: " . implode(', ', config('publisher.channels')) . '.');
        }

        return $this->channels->for($channel);
    }

    /** Ejecuta contra el canal traduciendo las fallas esperables a mensajes útiles para Claude. */
    protected function guard(callable $fn): array
    {
        try {
            return $fn();
        } catch (ChannelNotImplementedException $e) {
            throw new ToolFailure($e->getMessage() . ' Para este canal no hay datos de categorías: redacta solo lo que no dependa de ellas.');
        } catch (\Illuminate\Http\Client\RequestException $e) {
            throw new ToolFailure('El canal respondió con error (HTTP ' . $e->response->status() . '). Reintenta o pregunta al usuario.');
        } catch (\Illuminate\Http\Client\ConnectionException) {
            throw new ToolFailure('No se pudo conectar con el canal en este momento. Reintenta en un momento.');
        }
    }
}
