<?php

namespace App\Services\Channels;

use App\Models\ChannelListing;

/**
 * Base de los canales que todavía no se construyen (Falabella: Fase 7, sitio web:
 * Fase 6). Cada método falla con un mensaje claro en vez de hacer nada en silencio.
 */
abstract class UnimplementedPublisher implements ChannelPublisher
{
    public function suggestCategories(string $query, int $limit = 5): array
    {
        throw ChannelNotImplementedException::for($this->platform(), __FUNCTION__);
    }

    public function attributes(string $categoryId): array
    {
        throw ChannelNotImplementedException::for($this->platform(), __FUNCTION__);
    }

    public function categoryRules(string $categoryId): array
    {
        throw ChannelNotImplementedException::for($this->platform(), __FUNCTION__);
    }

    public function validate(array $payload): ChannelResult
    {
        throw ChannelNotImplementedException::for($this->platform(), __FUNCTION__);
    }

    public function publish(array $payload): ChannelResult
    {
        throw ChannelNotImplementedException::for($this->platform(), __FUNCTION__);
    }

    public function updateStock(ChannelListing $listing, int $quantity): ChannelResult
    {
        throw ChannelNotImplementedException::for($this->platform(), __FUNCTION__);
    }

    public function updatePrice(ChannelListing $listing, float $price): ChannelResult
    {
        throw ChannelNotImplementedException::for($this->platform(), __FUNCTION__);
    }

    public function status(ChannelListing $listing): array
    {
        throw ChannelNotImplementedException::for($this->platform(), __FUNCTION__);
    }
}
