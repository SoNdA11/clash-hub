<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;

/**
 * Turns an uploaded photo into a safe profile picture: a freshly encoded 256×256 WebP.
 *
 * Nothing from the original file survives except the pixels: re-encoding drops metadata (EXIF,
 * including the GPS location phones embed) and anything hidden in the file (polyglots, scripts).
 * Only JPEG, PNG and WebP are accepted, checked by their content, not their name. SVG is refused
 * because it can carry scripts.
 */
final class AvatarImage
{
    public const MAX_BYTES = 8 * 1024 * 1024;   // phone photos are often 3–6 MB
    public const SIZE = 256;
    private const MAX_SIDE = 8000;
    private const MAX_PIXELS = 30_000_000;       // guards memory against "decompression bombs"
    private const MIN_SIDE = 32;
    private const TYPES = [IMAGETYPE_JPEG => 'jpeg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];

    public static function supported(): bool
    {
        return function_exists('imagecreatefromjpeg') && function_exists('imagewebp');
    }

    /** @return string WebP bytes */
    public static function fromFile(string $path): string
    {
        if (!self::supported()) {
            throw new HttpException(503, 'Photo uploads are not available on this server.');
        }
        $size = @filesize($path);
        if ($size === false || $size === 0) {
            self::reject('The file is empty.');
        }
        if ($size > self::MAX_BYTES) {
            self::reject('The photo is too large (max 8 MB).');
        }
        $info = @getimagesize($path);
        $type = $info[2] ?? null;
        if (!$info || !isset(self::TYPES[$type])) {
            self::reject('Use a JPEG, PNG or WebP image.');
        }
        [$w, $h] = $info;
        if ($w < self::MIN_SIDE || $h < self::MIN_SIDE) {
            self::reject('The photo is too small (at least 32×32 pixels).');
        }
        if ($w > self::MAX_SIDE || $h > self::MAX_SIDE || $w * $h > self::MAX_PIXELS) {
            self::reject('The photo dimensions are too large.');
        }

        @ini_set('memory_limit', '384M');
        $src = match (self::TYPES[$type]) {
            'jpeg' => @imagecreatefromjpeg($path),
            'png' => @imagecreatefrompng($path),
            'webp' => @imagecreatefromwebp($path),
        };
        if (!$src) {
            self::reject('This image could not be read. Try another file.');
        }
        if ($type === IMAGETYPE_JPEG) {
            $src = self::applyExifOrientation($src, $path);
        }

        // Centre square crop, scaled to SIZE×SIZE, keeping transparency.
        $w = imagesx($src);
        $h = imagesy($src);
        $side = min($w, $h);
        $dst = imagecreatetruecolor(self::SIZE, self::SIZE);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $src, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), self::SIZE, self::SIZE, $side, $side);
        imagedestroy($src);

        ob_start();
        $ok = imagewebp($dst, null, 82);
        $bytes = (string) ob_get_clean();
        imagedestroy($dst);
        if (!$ok || $bytes === '') {
            throw new \RuntimeException('WebP encoding failed');
        }
        return $bytes;
    }

    /** Phones store photos sideways plus an "orientation" flag; apply it before the flag is dropped. */
    private static function applyExifOrientation(\GdImage $img, string $path): \GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $img;
        }
        $exif = @exif_read_data($path);
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $img;
        }
        $rotated = imagerotate($img, $angle, 0);
        if ($rotated === false) {
            return $img;
        }
        imagedestroy($img);
        return $rotated;
    }

    private static function reject(string $message): never
    {
        throw new HttpException(422, $message, ['errors' => ['photo' => $message]]);
    }
}
