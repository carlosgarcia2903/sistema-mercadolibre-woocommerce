<?php

namespace App\Support;

class FalabellaShipping
{
    /**
     * Forma de envío de una orden de Falabella a partir de lo que guardó el sync (raw_json.items[0]).
     * Devuelve null si la orden no trae datos de envío.
     *
     * Valores observados en la API: ShippingProviderType = regular | nextday | clickandcollect | direct
     * (direct = envío directo por el seller, proveedor «falaflex»); DeliveryMethod = Home_delivery | Collect.
     *
     * @return array{mode: string, label: string, detail: string|null}|null
     */
    public static function describe(?array $rawJson): ?array
    {
        $item = $rawJson['items'][0] ?? null;
        if (!$item) {
            return null;
        }

        $type = strtolower((string) ($item['ShippingProviderType'] ?? ''));
        $provider = strtolower((string) ($item['ShipmentProvider'] ?? ''));
        $method = strtolower((string) ($item['DeliveryMethod'] ?? ''));

        if ($type === '' && $provider === '' && $method === '') {
            return null;
        }

        if ($type === 'direct' || $provider === 'falaflex') {
            return ['mode' => 'seller', 'label' => 'Envío directo por seller', 'detail' => $method === 'collect' ? 'Retiro' : 'Domicilio'];
        }

        $detail = match (true) {
            $type === 'clickandcollect' || $method === 'collect' => 'Punto de entrega',
            $type === 'nextday' => 'Domicilio · Next day',
            $method === 'home_delivery' => 'Domicilio',
            default => null,
        };

        return ['mode' => 'falabella', 'label' => 'Envío Falabella', 'detail' => $detail];
    }
}
