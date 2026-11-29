<?php

namespace Tests\Feature;

use App\Support\ClientLogo;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ClientLogoTest extends TestCase
{
    public function test_display_copy_trims_white_and_transparent_margins_and_preserves_original(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('GD diperlukan untuk normalisasi logo.');
        }
        Storage::fake('public');

        foreach ([false, true] as $transparent) {
            $image = imagecreatetruecolor(240, 180);
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefill($image, 0, 0, imagecolorallocatealpha($image, 255, 255, 255, $transparent ? 127 : 0));
            // Logo putih pada transparansi juga harus tetap terlihat utuh.
            $ink = imagecolorallocatealpha($image, $transparent ? 255 : 108, $transparent ? 255 : 16, $transparent ? 255 : 5, 0);
            imagefilledrectangle($image, 80, 50, 119, 109, $ink);
            ob_start();
            imagepng($image);
            $original = ob_get_clean();
            imagedestroy($image);
            $path = 'clients/source-'.(int) $transparent.'.png';
            Storage::disk('public')->put($path, $original);

            $url = ClientLogo::url($path);
            $this->assertStringContainsString('/storage/clients/display/', $url);
            $cached = 'clients/display/'.basename($url);
            $size = getimagesizefromstring(Storage::disk('public')->get($cached));
            $this->assertSame([48, 68], array_slice($size, 0, 2));
            $this->assertSame($original, Storage::disk('public')->get($path));
            $this->assertSame($url, ClientLogo::url($path));
        }
    }

    public function test_missing_or_invalid_images_fall_back_to_original_url(): void
    {
        Storage::fake('public');
        $this->assertSame(asset('storage/clients/missing.png'), ClientLogo::url('clients/missing.png'));
        Storage::disk('public')->put('clients/invalid.png', 'bukan gambar');
        $this->assertSame(asset('storage/clients/invalid.png'), ClientLogo::url('clients/invalid.png'));
    }
}
