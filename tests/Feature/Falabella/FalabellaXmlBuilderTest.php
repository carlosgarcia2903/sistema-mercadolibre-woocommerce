<?php

namespace Tests\Feature\Falabella;

use App\Services\Channels\FalabellaXmlBuilder;
use SimpleXMLElement;
use Tests\TestCase;

class FalabellaXmlBuilderTest extends TestCase
{
    protected function xml(string $xml): SimpleXMLElement
    {
        return simplexml_load_string($xml);
    }

    protected function spec(array $override = []): array
    {
        return array_replace_recursive([
            'seller_sku' => 'SKU1', 'parent_sku' => null, 'name' => 'Body', 'category_id' => '811',
            'description' => '<p>Body suave</p>', 'brand' => 'GENERICO', 'ean' => null, 'operator_code' => 'facl',
            'price' => 9990, 'stock' => 5, 'active' => true, 'condition' => 'Nuevo',
            'package' => ['height' => 10, 'width' => 20, 'length' => 30, 'weight' => 0.5],
            'variation_attributes' => [], 'attributes' => [],
        ], $override);
    }

    public function test_product_xml_follows_the_documented_structure_and_order(): void
    {
        $xml = (new FalabellaXmlBuilder())->products([$this->spec(['variation_attributes' => ['Talla' => '3-6 meses'], 'attributes' => ['Material' => 'Algodón']])]);
        $p = $this->xml($xml)->Product;

        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $xml);
        $this->assertSame('Request', $this->xml($xml)->getName());
        $this->assertSame(
            ['SellerSku', 'Name', 'PrimaryCategory', 'Description', 'Brand', 'Talla', 'BusinessUnits', 'ProductData'],
            array_map(fn ($c) => $c->getName(), iterator_to_array($p->children(), false))
        );
        $this->assertSame('facl', (string) $p->BusinessUnits->BusinessUnit->OperatorCode);
        $this->assertSame('9990', (string) $p->BusinessUnits->BusinessUnit->Price);
        $this->assertSame('5', (string) $p->BusinessUnits->BusinessUnit->Stock);
        $this->assertSame('active', (string) $p->BusinessUnits->BusinessUnit->Status);
        $this->assertSame('Nuevo', (string) $p->ProductData->ConditionType);
        $this->assertSame('0.5', (string) $p->ProductData->PackageWeight);
        $this->assertSame('Algodón', (string) $p->ProductData->Material);   // atributo común → ProductData
        $this->assertSame('3-6 meses', (string) $p->Talla);                   // variación → nivel Product
        $this->assertCount(0, $p->ProductData->Talla);
    }

    public function test_empty_optional_fields_are_omitted_and_special_price_needs_dates(): void
    {
        $xml = $this->xml((new FalabellaXmlBuilder())->products([$this->spec()]));
        $this->assertCount(0, $xml->Product->ParentSku);
        $this->assertCount(0, $xml->Product->ProductId);
        $this->assertCount(0, $xml->Product->BusinessUnits->BusinessUnit->SpecialPrice);

        $with = $this->xml((new FalabellaXmlBuilder())->products([$this->spec([
            'ean' => '7801234567890', 'parent_sku' => 'SKU1', 'special_price' => 7990,
            'special_from' => '2026-12-01 00:00:00', 'special_to' => '2026-12-31 23:59:59', 'active' => false,
        ])]));
        $bu = $with->Product->BusinessUnits->BusinessUnit;
        $this->assertSame('7801234567890', (string) $with->Product->ProductId);
        $this->assertSame('SKU1', (string) $with->Product->ParentSku);
        $this->assertSame('7990', (string) $bu->SpecialPrice);
        $this->assertSame('2026-12-01 00:00:00', (string) $bu->SpecialFromDate);
        $this->assertSame('inactive', (string) $bu->Status);
    }

    public function test_variations_share_the_parent_sku_in_one_request(): void
    {
        $xml = $this->xml((new FalabellaXmlBuilder())->products([
            $this->spec(['seller_sku' => 'SKU1', 'parent_sku' => 'SKU1', 'variation_attributes' => ['Talla' => '0-3 meses']]),
            $this->spec(['seller_sku' => 'SKU2', 'parent_sku' => 'SKU1', 'variation_attributes' => ['Talla' => '3-6 meses']]),
        ]));

        $this->assertCount(2, $xml->Product);
        $this->assertSame(['SKU1', 'SKU1'], [(string) $xml->Product[0]->ParentSku, (string) $xml->Product[1]->ParentSku]);
        $this->assertSame('SKU2', (string) $xml->Product[1]->SellerSku);
    }

    public function test_values_are_escaped_and_the_description_keeps_its_html_in_cdata(): void
    {
        $raw = '<p>Cómodo & <b>suave</b></p>';
        $xml = (new FalabellaXmlBuilder())->products([$this->spec(['name' => 'Body "Bebé" <3 & más', 'description' => $raw])]);
        $p = $this->xml($xml)->Product;

        $this->assertSame('Body "Bebé" <3 & más', (string) $p->Name);
        $this->assertSame($raw, (string) $p->Description);
        $this->assertStringContainsString('<![CDATA[', $xml);
        $this->assertStringContainsString('&lt;3 &amp; más', $xml);
    }

    public function test_a_cdata_terminator_inside_the_description_cannot_break_the_xml(): void
    {
        $raw = 'texto ]]> más texto <b>x</b>';
        $p = $this->xml((new FalabellaXmlBuilder())->products([$this->spec(['description' => $raw])]))->Product;

        $this->assertSame($raw, (string) $p->Description);
    }

    public function test_control_characters_are_stripped_so_the_xml_stays_valid(): void
    {
        $xml = (new FalabellaXmlBuilder())->products([$this->spec(['name' => "Body\x00\x08 suave\x0B", 'description' => "Hola\x1F mundo"])]);
        $p = $this->xml($xml)->Product;

        $this->assertSame('Body suave', (string) $p->Name);
        $this->assertSame('Hola mundo', (string) $p->Description);
    }

    public function test_image_stock_and_price_bodies(): void
    {
        $b = new FalabellaXmlBuilder();

        $img = $this->xml($b->images(['SKU1' => ['https://x.cl/1.jpg', 'https://x.cl/2.jpg']]));
        $this->assertSame('SKU1', (string) $img->ProductImage->SellerSku);
        $this->assertSame(['https://x.cl/1.jpg', 'https://x.cl/2.jpg'], array_map('strval', iterator_to_array($img->ProductImage->Images->Image, false)));

        $stock = $this->xml($b->stock(['SKU1' => 7, 'SKU2' => -3]));
        $this->assertSame('Warehouse', $stock->Warehouse->getName());
        $this->assertSame(['7', '0'], [(string) $stock->Warehouse->Stock[0]->Quantity, (string) $stock->Warehouse->Stock[1]->Quantity]);
        $this->assertCount(0, $stock->Warehouse->Stock[0]->GSCFacilityId);  // una sola bodega: sin ids de bodega

        $price = $this->xml($b->prices(['SKU1' => 10990.4], 'facl'));
        $this->assertSame('10990', (string) $price->Product->BusinessUnits->BusinessUnit->Price);
        $this->assertSame('facl', (string) $price->Product->BusinessUnits->BusinessUnit->OperatorCode);
        $this->assertCount(0, $price->Product->Name);   // solo se envía lo que cambia
    }
}
