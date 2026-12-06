<?php

namespace App\View\Components\Concerns;

/**
 * Lets a View Component render itself as an updatable slot, for the AJAX JSON
 * responses (updatableSlots).
 *
 * The component owns the slot id: declare `public const SLOT_ID` on it and pass
 * that same value to the view (`['slotId' => static::SLOT_ID]`), so the element's
 * `id` and the id returned in the JSON can never diverge. A component without
 * `SLOT_ID` blows up with "Undefined constant" on its very first render.
 *
 * The `$id` parameter is only used for the case of several ids separated by "|",
 * when the same HTML replaces more than one element on the page.
 */
trait Renderable
{
    public function toSlot(?string $id = null): array
    {
        return [
            'id' => $id ?? static::SLOT_ID,
            'content' => $this->resolveView()->with($this->data())->render(),
        ];
    }
}
