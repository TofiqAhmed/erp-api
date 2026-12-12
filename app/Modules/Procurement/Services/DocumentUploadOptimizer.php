<?php

namespace App\Modules\Procurement\Services;

use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DocumentUploadOptimizer
{
    /**
     * Large enough that small print on a scanned page stays readable.
     */
    private const MAX_DIMENSION = 2000;

    private const JPEG_QUALITY = 82;

    private const IMAGE_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /**
     * Store the uploaded file on the given disk, re-encoding pictures to a
     * smaller JPEG when that really saves space. PDFs and Word files are kept
     * exactly as uploaded.
     *
     * @return array{path: string, mime_type: string, size: int, original_name: string}
     */
    public function store(UploadedFile $file, string $directory, string $disk = 'public'): array
    {
        $originalName = $file->getClientOriginalName();
        $mimeType = $file->getMimeType();

        if (in_array($mimeType, self::IMAGE_MIME_TYPES, true)) {
            return $this->storeOptimizedImage($file, $directory, $originalName, $mimeType, $disk);
        }

        return $this->storeAsUploaded($file, $directory, $originalName, $mimeType, $disk);
    }

    /**
     * A profile picture: cropped to the centre square (the browser has
     * already framed it), shrunk to $side px and kept as a JPEG.
     *
     * @return array{path: string, size: int}
     */
    public function storeSquarePhoto(UploadedFile $file, string $directory, string $disk = 'local', int $side = 600): array
    {
        $path = $file->getRealPath();
        $source = match ($file->getMimeType()) {
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => @imagecreatefromwebp($path),
            default => @imagecreatefromjpeg($path),
        };
        abort_if($source === false, 422, 'The picture could not be read.');

        if ($file->getMimeType() === 'image/jpeg') {
            $source = $this->uprightFromCamera($source, $path);
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $edge = min($width, $height);
        $target = min($side, $edge);

        $canvas = imagecreatetruecolor($target, $target);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, intdiv($width - $edge, 2), intdiv($height - $edge, 2), $target, $target, $edge, $edge);
        imagedestroy($source);

        $contents = $this->encode($canvas);
        $stored = $directory.'/'.Str::random(40).'.jpg';
        Storage::disk($disk)->put($stored, $contents);

        return ['path' => $stored, 'size' => strlen($contents)];
    }

    /**
     * @return array{path: string, mime_type: string, size: int, original_name: string}
     */
    private function storeAsUploaded(UploadedFile $file, string $directory, string $originalName, string $mimeType, string $disk): array
    {
        return [
            'path' => $file->store($directory, $disk),
            'mime_type' => $mimeType,
            'size' => $file->getSize(),
            'original_name' => $originalName,
        ];
    }

    /**
     * @return array{path: string, mime_type: string, size: int, original_name: string}
     */
    private function storeOptimizedImage(UploadedFile $file, string $directory, string $originalName, string $mimeType, string $disk): array
    {
        $source = match ($mimeType) {
            'image/png' => @imagecreatefrompng($file->getRealPath()),
            'image/webp' => @imagecreatefromwebp($file->getRealPath()),
            default => @imagecreatefromjpeg($file->getRealPath()),
        };

        if ($source === false) {
            return $this->storeAsUploaded($file, $directory, $originalName, $mimeType, $disk);
        }

        $upright = $mimeType === 'image/jpeg' ? $this->uprightFromCamera($source, $file->getRealPath()) : $source;
        if ($upright !== $source) {
            imagedestroy($source);
        }
        $flat = $this->onWhite($upright);
        $contents = $this->encode($flat);

        // Already small (or tiny): keep the original rather than make it bigger.
        if (strlen($contents) >= $file->getSize()) {
            return $this->storeAsUploaded($file, $directory, $originalName, $mimeType, $disk);
        }

        $path = $directory.'/'.Str::random(40).'.jpg';
        Storage::disk($disk)->put($path, $contents);

        return [
            'path' => $path,
            'mime_type' => 'image/jpeg',
            'size' => strlen($contents),
            // The file is a JPEG now, so the name must say so.
            'original_name' => pathinfo($originalName, PATHINFO_FILENAME).'.jpg',
        ];
    }

    /**
     * Phones store a photo sideways and note the turn in EXIF; without applying
     * it the picture would end up rotated.
     */
    private function uprightFromCamera(GdImage $image, string $path): GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }

        $orientation = @exif_read_data($path)['Orientation'] ?? 1;
        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        return $angle === 0 ? $image : (imagerotate($image, $angle, 0) ?: $image);
    }

    /**
     * Shrinks it to the size limit (never enlarges) and puts it on white, as
     * JPEG has no see-through areas (a PNG's would turn black).
     */
    private function onWhite(GdImage $image): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, self::MAX_DIMENSION / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
        imagedestroy($image);

        return $canvas;
    }

    private function encode(GdImage $image): string
    {
        ob_start();
        imagejpeg($image, null, self::JPEG_QUALITY);
        $contents = (string) ob_get_clean();
        imagedestroy($image);

        return $contents;
    }
}
