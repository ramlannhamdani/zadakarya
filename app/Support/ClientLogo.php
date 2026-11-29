<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

class ClientLogo
{
    /** Salinan tampilan menghilangkan margin kosong tanpa mengubah logo asli. */
    public static function url(string $path): string
    {
        $disk = Storage::disk('public');
        $original = asset('storage/'.$path);
        if (! extension_loaded('gd') || ! $disk->exists($path)) {
            return $original;
        }

        $cached = 'clients/display/'.hash('sha256', $path.'|'.$disk->lastModified($path).'|'.$disk->size($path).'|v1').'.png';
        if ($disk->exists($cached)) {
            return asset('storage/'.$cached);
        }

        try {
            $image = @imagecreatefromstring($disk->get($path));
            if (! $image) {
                return $original;
            }

            $width = imagesx($image);
            $height = imagesy($image);
            $rgba = static function ($image, int $x, int $y): array {
                return imagecolorsforindex($image, imagecolorat($image, $x, $y));
            };
            $white = static fn (array $c): bool => $c['alpha'] < 16 && min($c['red'], $c['green'], $c['blue']) >= 246;
            // Latar putih hanya dipotong jika keempat sudutnya putih. Logo putih
            // pada latar transparan tetap dianggap sebagai bagian logo.
            $trimWhite = $white($rgba($image, 0, 0)) && $white($rgba($image, $width - 1, 0))
                && $white($rgba($image, 0, $height - 1)) && $white($rgba($image, $width - 1, $height - 1));
            $left = $width;
            $top = $height;
            $right = $bottom = -1;
            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    $color = $rgba($image, $x, $y);
                    if ($color['alpha'] >= 112 || ($trimWhite && $white($color))) {
                        continue;
                    }
                    $left = min($left, $x);
                    $top = min($top, $y);
                    $right = max($right, $x);
                    $bottom = max($bottom, $y);
                }
            }

            if ($right < 0) {
                imagedestroy($image);

                return $original;
            }

            $left = max(0, $left - 4);
            $top = max(0, $top - 4);
            $right = min($width - 1, $right + 4);
            $bottom = min($height - 1, $bottom + 4);
            $cropped = imagecrop($image, ['x' => $left, 'y' => $top, 'width' => $right - $left + 1, 'height' => $bottom - $top + 1]);
            imagedestroy($image);
            if (! $cropped) {
                return $original;
            }
            imagesavealpha($cropped, true);
            ob_start();
            imagepng($cropped);
            $contents = ob_get_clean();
            imagedestroy($cropped);
            if (! $contents || ! $disk->put($cached, $contents)) {
                return $original;
            }

            return asset('storage/'.$cached);
        } catch (\Throwable) {
            // Halaman tetap bisa dibuka jika cache gambar tidak dapat ditulis.
            return $original;
        }
    }
}
