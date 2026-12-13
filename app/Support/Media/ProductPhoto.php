<?php

namespace App\Support\Media;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Product pictures. Every upload is decoded and re-encoded as a small JPEG (so nothing but pixels is ever stored — no
 * scripts, no GPS data) on the PRIVATE disk under the business's own folder, and only served through a signed-in,
 * business-checked route. Several products may point at one file (the demo sample pictures do), so a file is removed
 * only when nothing points at it any more.
 */
final class ProductPhoto
{
    public const MAX_EDGE = 900;

    private const DISK = 'local';

    private const TABLES = ['items', 'ornament_products'];

    /** Re-encode and save; returns the path to store on the product. */
    public static function store(string $bytes, int $businessId, ?string $name = null): string
    {
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            throw new InvalidArgumentException('not_an_image');
        }
        $source = self::upright($source, $bytes);
        [$w, $h] = [imagesx($source), imagesy($source)];
        $k = min(1, self::MAX_EDGE / max($w, $h));
        [$tw, $th] = [max(1, (int) round($w * $k)), max(1, (int) round($h * $k))];

        $canvas = imagecreatetruecolor($tw, $th);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));   // transparent PNGs become white, not black
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $tw, $th, $w, $h);
        ob_start();
        imagejpeg($canvas, null, 82);
        $jpeg = (string) ob_get_clean();

        $path = "products/{$businessId}/".($name ?? Str::random(32)).'.jpg';
        Storage::disk(self::DISK)->put($path, $jpeg);

        return $path;
    }

    /** Point a product (already checked to belong to $businessId) at a new picture, or at none. */
    public static function assign(string $table, int $id, int $businessId, ?string $path): void
    {
        if (! in_array($table, self::TABLES, true)) {
            throw new InvalidArgumentException('table');
        }
        $row = DB::table($table)->where('business_id', $businessId)->where('id', $id);
        $old = (clone $row)->value('photo_path');
        $row->update(['photo_path' => $path, 'updated_at' => now()]);

        if ($old !== null && $old !== $path && ! self::inUse($old)) {
            Storage::disk(self::DISK)->delete($old);
        }
    }

    /** The URL a screen shows; `v` changes with the picture so the browser never shows the old one. */
    public static function url(string $route, int $id, ?string $path): ?string
    {
        return $path === null ? null : route($route, ['id' => $id, 'v' => substr(sha1($path), 0, 8)]);
    }

    public static function response(?string $path)
    {
        abort_unless($path !== null && Storage::disk(self::DISK)->exists($path), 404);

        return Storage::disk(self::DISK)->response($path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    private static function inUse(string $path): bool
    {
        foreach (self::TABLES as $table) {
            if (DB::table($table)->where('photo_path', $path)->exists()) {
                return true;
            }
        }

        return false;
    }

    /** Phone cameras store the picture sideways and say so in EXIF; turn it the right way up before EXIF is dropped. */
    private static function upright(\GdImage $image, string $bytes): \GdImage
    {
        if (! function_exists('exif_read_data') || ! str_starts_with($bytes, "\xFF\xD8")) {
            return $image;
        }
        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));
        $angle = [3 => 180, 6 => -90, 8 => 90][(int) ($exif['Orientation'] ?? 1)] ?? 0;

        return $angle === 0 ? $image : imagerotate($image, $angle, 0);
    }
}
