<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Spatie\MediaLibrary\MediaCollections\Models\Media as BaseMedia;

/**
 * The app's media model — registered in `config/media-library.php`.
 *
 * It exists for one reason only: `BelongsToOrganization`. That is what stamps
 * `organization_id` on INSERT (from the current tenant) and applies the global
 * scope on read, the same way it does on `customers` or `interactions`. Without
 * it, the row would be born with no organization and `media`'s RLS policy would
 * make it invisible to everyone — including whoever just uploaded the file.
 *
 * `$fillable` is left out on purpose, against the project's general rule: what
 * fills the row is MediaLibrary itself, with a set of attributes that is an
 * internal detail of the package and changes between versions. No request gets
 * here through `fill()` — the path is always `addMediaFromRequest()`, which
 * builds the model on its own.
 */
class Media extends BaseMedia
{
    use BelongsToOrganization;

    /**
     * The one way to spell a link to this file, because `media.show` tells the
     * browser to keep the answer for a year.
     *
     * The id alone does not name the bytes. Rebuilding the database restarts
     * the ids, so after the 2026-10-22 rebuild `/media/1` was a different
     * file, and a browser that had seen the old one kept drawing it: the
     * `<img>` came from its cache while the customer's real image opened on a
     * click. The uuid is what changes with the file, so a URL carrying it
     * cannot be answered with another file's bytes.
     */
    public function showUrl(?string $conversion = null): string
    {
        return route('media.show', array_filter([
            'media' => $this->getKey(),
            'conversion' => $conversion,
            'v' => $this->uuid,
        ]));
    }
}
