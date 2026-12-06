<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * A model's identity image — the salesperson's photo, the organization's mark.
 * An `avatar` single-file collection and a `thumb` conversion.
 *
 * The conversion is `nonQueued()` because it is the only image that appears
 * immediately after the upload: queueing would render the old avatar (or
 * nothing) until the worker ran. It is at most 240×240 from a file of at most 2 MB — it
 * fits inside the request cycle.
 *
 * `avatarUrl()` returns null when there is no image, rather than an external
 * service URL: the caller falls back to the initials, which the app already
 * draws everywhere and which leak the user's name to no third party.
 */
trait HasAvatar
{
    /**
     * Brings `InteractsWithMedia` along: whoever has an avatar has media, so the
     * model only needs `use HasAvatar` + `implements HasMedia`. The two
     * definitions below share their names with the ones in the trait used here —
     * and the external trait's lose, which is exactly what we want.
     */
    use InteractsWithMedia;

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('avatar')->singleFile();
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        // Without this, every conversion defaults to `.jpg` (MediaLibrary's
        // own default, set in `Conversion::__construct()`) regardless of the
        // source format — a transparent PNG would lose its alpha channel on
        // every resize, and JPEG has no way to represent what was there
        // instead. `keepOriginalImageFormat()` is what makes a PNG avatar
        // stay a PNG.
        // 240 and not 120: an organization's logo may be wide, and the header
        // shows it at a fixed height — a 4:1 mark fitted into 120px comes out
        // 30px tall, soft on any dense screen.
        $this->addMediaConversion('thumb')
            ->width(240)
            ->height(240)
            ->keepOriginalImageFormat()
            ->nonQueued();
    }

    public function avatarUrl(): ?string
    {
        $media = $this->getFirstMedia('avatar');

        return $media?->showUrl('thumb');
    }

    /**
     * The initials that stand in for the avatar when there is no image.
     */
    public function initials(): string
    {
        return mb_strtoupper(mb_substr($this->name ?? '?', 0, 1));
    }

    /**
     * `avatarUrl()` reads the `media` relation. In a list that is a classic N+1,
     * and strict mode does not catch it: `Model::preventLazyLoading()` only arms
     * the guard when the query hydrates more than one row (see CLAUDE.md). Every
     * query that will render an avatar goes through here.
     */
    public function scopeWithAvatar(Builder $query): void
    {
        $query->with('media');
    }
}
