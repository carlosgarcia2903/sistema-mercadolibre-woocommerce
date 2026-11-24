<?php

namespace App\Services\Channels;

use App\Models\ChannelListing;

/**
 * Contrato común de los canales de publicación (Mercado Libre, Falabella, sitio…).
 * El agente de IA y los jobs de publicación solo hablan con esta interfaz.
 */
interface ChannelPublisher
{
    /** Identificador del canal; coincide con channel_listings.platform. */
    public function platform(): string;

    /**
     * Categorías sugeridas para un texto de producto.
     *
     * @return array<int, array{id: string, name: string, path: string}>
     */
    public function suggestCategories(string $query, int $limit = 5): array;

    /**
     * Atributos de una categoría, normalizados entre canales.
     *
     * @return array<int, array{id: string, name: string, type: string, required: bool, conditional_required: bool, fixed: bool, editable: bool, hidden: bool, allow_variations: bool, max_length: ?int, values: array<int, array{id: string, name: string}>, hint: ?string}>
     */
    public function attributes(string $categoryId): array;

    /** Reglas de la categoría que importan al redactar (largo de título, precio mínimo, máx. de fotos). */
    public function categoryRules(string $categoryId): array;

    /** Valida un payload sin publicarlo. */
    public function validate(array $payload): ChannelResult;

    /** Publica. Debe ser llamado solo desde el job de publicación, tras la aprobación del usuario. */
    public function publish(array $payload): ChannelResult;

    public function updateStock(ChannelListing $listing, int $quantity): ChannelResult;

    public function updatePrice(ChannelListing $listing, float $price): ChannelResult;

    /** Estado actual en el canal: ['status' => ..., 'url' => ..., 'stock' => ..., 'price' => ...]. */
    public function status(ChannelListing $listing): array;
}
