<?php

return [

    'image_disk' => env('CATALOG_IMAGE_DISK', 'public'),

    // Límites pensados para el más estricto de los canales: Falabella exige
    // 500x500 a 2000x2000 px y máximo 8 imágenes; Mercado Libre admite hasta 12.
    'images' => [
        'min_side' => 500,
        'max_side' => 2000,
        'max_per_product' => 60, // un producto con muchos colores junta las fotos de todos
        'max_kb' => 8192,
        'jpeg_quality' => 88,
    ],

    'genders' => ['niña' => 'Niña', 'niño' => 'Niño', 'unisex' => 'Unisex'],
    'age_groups' => ['recien_nacido' => 'Recién nacido', 'bebe' => 'Bebé', 'ninos' => 'Niños'],
    'statuses' => ['draft' => 'Borrador', 'active' => 'Activo', 'archived' => 'Archivado'],
];
