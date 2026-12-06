<?php

namespace Tests\Feature;

use App\Actions\Media\NormalizePngTransparency;
use Illuminate\Http\UploadedFile;
use Spatie\Image\Image;
use Tests\TestCase;

/**
 * Isolates the fix from `AvatarTest`'s end-to-end regression test, which goes
 * through the real upload endpoint and, on a machine with pngquant/optipng
 * installed, the optimizer pass can end up masking the bug on its own —
 * meaning that test alone would not reliably fail if this action were
 * removed on a box where those binaries happen to be present (this dev
 * machine included). This test drives `spatie/image` directly, the same way
 * MediaLibrary's conversion pipeline does, with no optimizer involved, so it
 * fails for the right reason regardless of what is installed.
 */
class NormalizePngTransparencyTest extends TestCase
{
    public function test_it_leaves_a_truecolor_png_untouched(): void
    {
        $file = $this->uploadedPng($this->truecolorTransparentPng());

        $normalized = app(NormalizePngTransparency::class)->handle($file);

        $this->assertSame($file->getRealPath(), $normalized->getRealPath());
        $this->assertTrue(imageistruecolor(imagecreatefrompng($normalized->getRealPath())));
    }

    public function test_it_converts_an_indexed_png_to_truecolor(): void
    {
        $file = $this->uploadedPng($this->indexedTransparentPng());
        $this->assertFalse(imageistruecolor(imagecreatefrompng($file->getRealPath())));

        $normalized = app(NormalizePngTransparency::class)->handle($file);

        $this->assertTrue(imageistruecolor(imagecreatefrompng($normalized->getRealPath())));
    }

    /**
     * The actual bug: without normalizing first, resizing an indexed
     * transparent PNG through `spatie/image` (the library MediaLibrary's
     * conversions use) turns the transparent area solid, opaque black —
     * `GdDriver::modify()` reads the transparent color off the wrong image.
     */
    public function test_an_indexed_png_resizes_correctly_only_after_normalizing(): void
    {
        $rawResizePath = tempnam(sys_get_temp_dir(), 'akop-raw-resize').'.png';
        Image::load($this->indexedTransparentPng())->width(120)->height(120)->save($rawResizePath);
        $rawCorner = imagecolorsforindex(
            $im = imagecreatefrompng($rawResizePath),
            imagecolorat($im, 1, 1),
        );

        $file = $this->uploadedPng($this->indexedTransparentPng());
        $normalized = app(NormalizePngTransparency::class)->handle($file);

        $fixedResizePath = tempnam(sys_get_temp_dir(), 'akop-fixed-resize').'.png';
        Image::load($normalized->getRealPath())->width(120)->height(120)->save($fixedResizePath);
        $fixedCorner = imagecolorsforindex(
            $im = imagecreatefrompng($fixedResizePath),
            imagecolorat($im, 1, 1),
        );

        // Everywhere: after normalizing, the corner is transparent.
        $this->assertSame(127, $fixedCorner['alpha'], 'The corner should be transparent after normalizing.');

        // Only where the bug exists. It depends on the GD build, not on its
        // version number: this dev machine's GD 2.3.3 turns the corner black,
        // the CI runner's GD 2.3.3 keeps it transparent on its own. On a build
        // without the bug there is nothing for the fix to prove necessary, and
        // asserting that the bug reproduces failed CI on its first run. Where
        // it does reproduce, it is the proof this test measures something:
        // remove the action and the assertion above goes red.
        if ($rawCorner['alpha'] !== 0) {
            return;
        }

        $this->assertSame(0, $rawCorner['red'], 'Sanity check: reproduces the known bug — opaque black.');
        $this->assertSame(0, $rawCorner['green']);
        $this->assertSame(0, $rawCorner['blue']);
    }

    private function uploadedPng(string $path): UploadedFile
    {
        return new UploadedFile($path, 'logo.png', 'image/png', null, true);
    }

    private function truecolorTransparentPng(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'akop-truecolor').'.png';

        $image = imagecreatetruecolor(40, 40);
        imagesavealpha($image, true);
        imagealphablending($image, false);
        $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
        imagefill($image, 0, 0, $transparent);
        imagealphablending($image, true);
        $red = imagecolorallocate($image, 220, 20, 20);
        imagefilledellipse($image, 20, 20, 16, 16, $red);
        imagepng($image, $path);

        return $path;
    }

    private function indexedTransparentPng(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'akop-indexed').'.png';

        $image = imagecreate(40, 40);
        $transparent = imagecolorallocate($image, 255, 0, 255);
        imagecolortransparent($image, $transparent);
        imagefill($image, 0, 0, $transparent);
        $red = imagecolorallocate($image, 220, 20, 20);
        imagefilledellipse($image, 20, 20, 16, 16, $red);
        imagepng($image, $path);

        return $path;
    }
}
