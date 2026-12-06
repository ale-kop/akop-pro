<?php

namespace App\Actions\Media;

use Illuminate\Http\UploadedFile;
use Spatie\MediaLibrary\HasMedia;

/**
 * Applies a model's avatar change — the same flow for the salesperson and for
 * the organization, which is where the two screens converge.
 *
 * The collection is `singleFile()`, so `addMedia` already replaces the previous
 * file: clearing first would open a window where the model is needlessly without
 * an image (and one extra delete if the upload failed right after).
 *
 * Returns whether anything changed. The caller uses that to decide whether a
 * reload is worth it — the avatar appears in the header, which is not an
 * updatable slot.
 */
class SyncAvatar
{
    public function __construct(private readonly NormalizePngTransparency $normalizePngTransparency) {}

    public function handle(HasMedia $model, ?UploadedFile $file, bool $remove = false): bool
    {
        if ($file) {
            $model->addMedia($this->normalizePngTransparency->handle($file))->toMediaCollection('avatar');

            return true;
        }

        if ($remove && $model->getFirstMedia('avatar')) {
            $model->clearMediaCollection('avatar');

            return true;
        }

        return false;
    }
}
