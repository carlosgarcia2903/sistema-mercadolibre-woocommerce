<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ImageService
{
    public function disk()
    {
        return Storage::disk(config('catalog.image_disk'));
    }

    public function store(Product $product, UploadedFile $file): ProductImage
    {
        $cfg = config('catalog.images');

        if ($product->images()->count() >= $cfg['max_per_product']) {
            $this->fail("Máximo {$cfg['max_per_product']} fotos por producto.");
        }

        $raw = @file_get_contents($file->getRealPath());
        $info = $raw !== false ? @getimagesizefromstring($raw) : false;
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            $this->fail("«{$file->getClientOriginalName()}» no es una imagen JPG, PNG o WebP válida.");
        }

        $image = @imagecreatefromstring($raw);
        if (!$image) {
            $this->fail("No se pudo leer «{$file->getClientOriginalName()}».");
        }

        $image = $this->applyExifOrientation($image, $info[2], $file->getRealPath());
        $width = imagesx($image);
        $height = imagesy($image);

        if (min($width, $height) < $cfg['min_side']) {
            $this->fail("«{$file->getClientOriginalName()}» mide {$width}x{$height} px; el mínimo es {$cfg['min_side']}x{$cfg['min_side']} (lo exigen Falabella y Mercado Libre).");
        }

        if (max($width, $height) > $cfg['max_side']) {
            $scale = $cfg['max_side'] / max($width, $height);
            $resized = imagecreatetruecolor((int) round($width * $scale), (int) round($height * $scale));
            imagecopyresampled($resized, $image, 0, 0, 0, 0, imagesx($resized), imagesy($resized), $width, $height);
            $image = $resized;
            $width = imagesx($image);
            $height = imagesy($image);
        }

        // Siempre JPG sobre fondo blanco: formato aceptado por todos los canales,
        // sin metadatos EXIF (ubicación, cámara) y sin transparencias que se vean negras.
        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopy($canvas, $image, 0, 0, 0, 0, $width, $height);

        ob_start();
        imagejpeg($canvas, null, $cfg['jpeg_quality']);
        $jpeg = ob_get_clean();

        $path = "catalog/{$product->id}/" . Str::uuid() . '.jpg';
        $this->disk()->put($path, $jpeg, 'public');

        return $product->images()->create([
            'path' => $path,
            'sort_order' => (int) $product->images()->max('sort_order') + 1,
            'width' => $width,
            'height' => $height,
        ]);
    }

    public function delete(ProductImage $image): void
    {
        $this->disk()->delete($image->path);
        $image->delete();
    }

    public function deleteAll(Product $product): void
    {
        foreach ($product->images as $image) {
            $this->delete($image);
        }
    }

    protected function applyExifOrientation($image, int $type, string $path)
    {
        if ($type !== IMAGETYPE_JPEG || !function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($path);
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        return $angle ? (imagerotate($image, $angle, 0) ?: $image) : $image;
    }

    protected function fail(string $message): never
    {
        throw ValidationException::withMessages(['images' => $message]);
    }
}
