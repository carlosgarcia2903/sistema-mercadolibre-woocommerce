<?php

namespace App\Services\Channels;

use XMLWriter;

/**
 * Cuerpos XML de las APIs de catálogo de Falabella (ProductCreate, ProductUpdate, Image,
 * UpdateStock). Los nombres de campo y su orden siguen la documentación oficial
 * (developers.falabella.com); XMLWriter escapa todos los valores.
 */
class FalabellaXmlBuilder
{
    /**
     * Especificación de cada producto (una por SKU; las variantes comparten `parent_sku`):
     *  seller_sku, parent_sku?, name, category_id, description (HTML permitido), brand, ean?,
     *  price, special_price?, special_from?, special_to?, stock, active, condition,
     *  package{height,width,length,weight}, variation_attributes{FeedName: valor},
     *  attributes{FeedName: valor}, operator_code.
     */
    public function products(array $products): string
    {
        return $this->document(function (XMLWriter $x) use ($products) {
            foreach ($products as $p) {
                $x->startElement('Product');
                $this->el($x, 'SellerSku', $p['seller_sku']);
                $this->el($x, 'ParentSku', $p['parent_sku'] ?? null);
                $this->el($x, 'Name', $p['name']);
                $this->el($x, 'PrimaryCategory', $p['category_id']);
                $this->cdata($x, 'Description', (string) $p['description']);
                $this->el($x, 'Brand', $p['brand']);
                $this->el($x, 'ProductId', $p['ean'] ?? null);

                // Atributos que generan variación (talla, color…) van a nivel de Product, no en ProductData.
                foreach (($p['variation_attributes'] ?? []) as $feedName => $value) {
                    $this->el($x, $feedName, $value);
                }

                $x->startElement('BusinessUnits');
                $x->startElement('BusinessUnit');
                $this->el($x, 'OperatorCode', $p['operator_code']);
                $this->el($x, 'Price', $p['price']);
                if (!empty($p['special_price'])) {
                    $this->el($x, 'SpecialPrice', $p['special_price']);
                    $this->el($x, 'SpecialFromDate', $p['special_from']);
                    $this->el($x, 'SpecialToDate', $p['special_to']);
                }
                $this->el($x, 'Stock', $p['stock']);
                $this->el($x, 'Status', ($p['active'] ?? true) ? 'active' : 'inactive');
                $x->endElement(); // BusinessUnit
                $x->endElement(); // BusinessUnits

                $x->startElement('ProductData');
                $this->el($x, 'ConditionType', $p['condition'] ?? 'Nuevo');
                $this->el($x, 'PackageHeight', $p['package']['height']);
                $this->el($x, 'PackageWidth', $p['package']['width']);
                $this->el($x, 'PackageLength', $p['package']['length']);
                $this->el($x, 'PackageWeight', $p['package']['weight']);
                foreach (($p['attributes'] ?? []) as $feedName => $value) {
                    $this->el($x, $feedName, $value);
                }
                $x->endElement(); // ProductData

                $x->endElement(); // Product
            }
        });
    }

    /** Image: reemplaza TODAS las fotos del producto; la primera es la principal (máx. 8). */
    public function images(array $skuToUrls): string
    {
        return $this->document(function (XMLWriter $x) use ($skuToUrls) {
            foreach ($skuToUrls as $sku => $urls) {
                $x->startElement('ProductImage');
                $this->el($x, 'SellerSku', (string) $sku);
                $x->startElement('Images');
                foreach ($urls as $url) {
                    $this->el($x, 'Image', $url);
                }
                $x->endElement();
                $x->endElement();
            }
        });
    }

    /** UpdateStock con una sola bodega (sin GSCFacilityId/SellerWarehouseId, que no se pueden mezclar). */
    public function stock(array $skuToQuantity): string
    {
        return $this->document(function (XMLWriter $x) use ($skuToQuantity) {
            $x->startElement('Warehouse');
            foreach ($skuToQuantity as $sku => $qty) {
                $x->startElement('Stock');
                $this->el($x, 'SellerSku', (string) $sku);
                $this->el($x, 'Quantity', max(0, (int) $qty));
                $x->endElement();
            }
            $x->endElement();
        });
    }

    /** ProductUpdate solo de precio: solo se actualizan los campos enviados. */
    public function prices(array $skuToPrice, string $operatorCode): string
    {
        return $this->document(function (XMLWriter $x) use ($skuToPrice, $operatorCode) {
            foreach ($skuToPrice as $sku => $price) {
                $x->startElement('Product');
                $this->el($x, 'SellerSku', (string) $sku);
                $x->startElement('BusinessUnits');
                $x->startElement('BusinessUnit');
                $this->el($x, 'OperatorCode', $operatorCode);
                $this->el($x, 'Price', (int) round($price));
                $x->endElement();
                $x->endElement();
                $x->endElement();
            }
        });
    }

    protected function document(callable $fill): string
    {
        $x = new XMLWriter();
        $x->openMemory();
        $x->setIndent(true);
        $x->startDocument('1.0', 'UTF-8');
        $x->startElement('Request');
        $fill($x);
        $x->endElement();
        $x->endDocument();

        return $x->outputMemory();
    }

    /** Elemento de texto; los valores vacíos se omiten (Falabella ignora los campos vacíos). */
    protected function el(XMLWriter $x, string $name, mixed $value): void
    {
        if ($value === null || $value === '') {
            return;
        }
        $x->writeElement($name, $this->clean((string) $value));
    }

    /** La descripción admite HTML limitado y debe ir en CDATA; un «]]>» interno se parte para no cerrarlo. */
    protected function cdata(XMLWriter $x, string $name, string $value): void
    {
        $x->startElement($name);
        $x->writeCdata(str_replace(']]>', ']]]]><![CDATA[>', $this->clean($value)));
        $x->endElement();
    }

    /** XML 1.0 no admite caracteres de control: se quitan (copiar y pegar suele traerlos). */
    protected function clean(string $value): string
    {
        return preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '';
    }
}
