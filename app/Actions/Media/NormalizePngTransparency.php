<?php

namespace App\Actions\Media;

use Illuminate\Http\UploadedFile;

/**
 * Works around a bug in `spatie/image`'s GD driver (v3.9.4, the only driver
 * available here — no Imagick extension installed): resizing a palette-based
 * (indexed) transparent PNG turns the transparent area solid black.
 *
 * `GdDriver::modify()` — the primitive under every resize, including the
 * `thumb` conversion `HasAvatar` generates — reads the transparent color's
 * RGBA off the *new*, blank canvas (`imagecolorsforindex($newImage, ...)`)
 * instead of off the source image. On a blank truecolor canvas that index
 * means nothing, and the lookup resolves to opaque black instead of
 * transparent. Traced by hand: a truecolor (32-bit RGBA) PNG resizes fine —
 * only the indexed/GIF-style transparency case hits the bad branch.
 *
 * Converting the palette to true color before MediaLibrary ever touches the
 * file sidesteps the bug entirely: `imagecolortransparent()` then reports
 * none, so `modify()` takes the other, correct branch instead.
 */
class NormalizePngTransparency
{
    public function handle(UploadedFile $file): UploadedFile
    {
        if ($file->getMimeType() !== 'image/png') {
            return $file;
        }

        $image = @imagecreatefrompng($file->getRealPath());

        if ($image === false || imageistruecolor($image)) {
            return $file;
        }

        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagepng($image, $file->getRealPath());

        return $file;
    }
}
