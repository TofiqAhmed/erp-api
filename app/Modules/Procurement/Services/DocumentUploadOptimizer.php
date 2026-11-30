<?php

namespace App\Modules\Procurement\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DocumentUploadOptimizer
{
    private const MAX_DIMENSION = 1920;

    private const JPEG_QUALITY = 80;

    private const IMAGE_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /**
     * Store the uploaded file, re-encoding images to a smaller JPEG when possible.
     *
     * @return array{path: string, mime_type: string, size: int, original_name: string}
     */
    public function store(UploadedFile $file, string $directory): array
    {
        $originalName = $file->getClientOriginalName();
        $mimeType = $file->getMimeType();

        if (in_array($mimeType, self::IMAGE_MIME_TYPES, true)) {
            return $this->storeOptimizedImage($file, $directory, $originalName, $mimeType);
        }

        $path = $file->store($directory, 'public');

        return [
            'path' => $path,
            'mime_type' => $mimeType,
            'size' => $file->getSize(),
            'original_name' => $originalName,
        ];
    }

    /**
     * @return array{path: string, mime_type: string, size: int, original_name: string}
     */
    private function storeOptimizedImage(UploadedFile $file, string $directory, string $originalName, string $mimeType): array
    {
        $source = match ($mimeType) {
            'image/png' => imagecreatefrompng($file->getRealPath()),
            'image/webp' => imagecreatefromwebp($file->getRealPath()),
            default => imagecreatefromjpeg($file->getRealPath()),
        };

        if ($source === false) {
            $path = $file->store($directory, 'public');

            return [
                'path' => $path,
                'mime_type' => $mimeType,
                'size' => $file->getSize(),
                'original_name' => $originalName,
            ];
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, self::MAX_DIMENSION / max($width, $height));
        $targetWidth = (int) round($width * $scale);
        $targetHeight = (int) round($height * $scale);

        $resized = imagescale($source, $targetWidth, $targetHeight);
        imagedestroy($source);

        ob_start();
        imagejpeg($resized, null, self::JPEG_QUALITY);
        $contents = ob_get_clean();
        imagedestroy($resized);

        $path = $directory.'/'.Str::random(40).'.jpg';
        Storage::disk('public')->put($path, $contents);

        return [
            'path' => $path,
            'mime_type' => 'image/jpeg',
            'size' => strlen($contents),
            'original_name' => $originalName,
        ];
    }
}
