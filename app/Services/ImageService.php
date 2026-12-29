<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductImage;
use App\Models\PublisherConversation;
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

    public function store(Product $product, UploadedFile $file, ?string $color = null): ProductImage
    {
        $cfg = config('catalog.images');

        if ($product->images()->count() >= $cfg['max_per_product']) {
            $this->fail("Máximo {$cfg['max_per_product']} fotos por producto.");
        }

        $img = $this->normalize($file);

        $path = $this->fileName($product, $color);
        $this->disk()->put($path, $img['jpeg'], 'public');

        return $product->images()->create([
            'path' => $path,
            'color' => $color,
            'alt_text' => $color ? "{$product->name} color {$color}" : null,
            'sort_order' => (int) $product->images()->max('sort_order') + 1,
            'width' => $img['width'],
            'height' => $img['height'],
        ]);
    }

    /** Nombre del archivo con producto y color: ayuda a que la foto aparezca en búsquedas. */
    protected function fileName(Product $product, ?string $color): string
    {
        $name = $color ? Str::limit($product->slug ?: Str::slug($product->name), 80, '') . '-' . Str::slug($color) . '-' . Str::lower(Str::random(6)) : (string) Str::uuid();

        return "catalog/{$product->id}/{$name}.jpg";
    }

    /** Asigna el color de una foto, renombra el archivo y completa el texto alternativo si estaba vacío. */
    public function setColor(Product $product, ProductImage $image, ?string $color): void
    {
        $generated = $image->color ? "{$product->name} color {$image->color}" : null;
        $changes = ['color' => $color];
        if (!$image->alt_text || $image->alt_text === $generated) {
            $changes['alt_text'] = $color ? "{$product->name} color {$color}" : null;
        }
        if ($color && $this->disk()->exists($image->path)) {
            $path = $this->fileName($product, $color);
            $this->disk()->move($image->path, $path);
            $changes['path'] = $path;
        }
        $image->update($changes);
    }

    /**
     * Valida y normaliza una foto subida: JPG sobre fondo blanco, rotación EXIF
     * aplicada, sin metadatos y reducida a `max_side`. `$minSide` null usa el mínimo
     * del catálogo (500 px, exigido por Falabella y Mercado Libre).
     *
     * @return array{jpeg: string, width: int, height: int}
     */
    public function normalize(UploadedFile $file, ?int $minSide = null): array
    {
        $cfg = config('catalog.images');
        $minSide ??= $cfg['min_side'];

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

        if (min($width, $height) < $minSide) {
            $this->fail("«{$file->getClientOriginalName()}» mide {$width}x{$height} px; el mínimo es {$minSide}x{$minSide}.");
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

        return ['jpeg' => $jpeg, 'width' => $width, 'height' => $height];
    }

    /**
     * Foto adjunta a una conversación del publicador. Se normaliza igual que las del
     * catálogo pero con un mínimo bajo (200 px): a Claude le sirve cualquier foto
     * nítida, aunque no cumpla lo que exigen los canales para publicar.
     */
    public function storeChatImage(PublisherConversation $conversation, UploadedFile $file, int $minSide = 200): string
    {
        $img = $this->normalize($file, $minSide);
        $path = "publisher/{$conversation->id}/" . Str::uuid() . '.jpg';
        $this->disk()->put($path, $img['jpeg'], 'public');

        return $path;
    }

    /**
     * Pasa una foto del chat al catálogo del producto. Aquí sí rige el mínimo de los
     * canales (500 px): una foto chica sirvió para que Claude mirara, pero no se publica.
     */
    public function adoptChatImage(Product $product, string $path): ProductImage
    {
        $cfg = config('catalog.images');
        $raw = $this->disk()->get($path);
        $info = @getimagesizefromstring($raw);

        if (!$info) {
            $this->fail('No se pudo leer una de las fotos de la conversación.');
        }
        if (min($info[0], $info[1]) < $cfg['min_side']) {
            $this->fail("Una foto mide {$info[0]}x{$info[1]} px; para publicar se necesitan al menos {$cfg['min_side']}x{$cfg['min_side']}. Sube una de mejor calidad en el chat.");
        }
        if ($product->images()->count() >= $cfg['max_per_product']) {
            $this->fail("Máximo {$cfg['max_per_product']} fotos por producto.");
        }

        $target = "catalog/{$product->id}/" . Str::uuid() . '.jpg';
        $this->disk()->put($target, $raw, 'public');

        return $product->images()->create([
            'path' => $target,
            'sort_order' => (int) $product->images()->max('sort_order') + 1,
            'width' => $info[0],
            'height' => $info[1],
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
