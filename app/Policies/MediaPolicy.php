<?php

namespace App\Policies;

use App\Models\Interaction;
use App\Models\Media;
use App\Models\User;

class MediaPolicy
{
    /**
     * Serve a file.
     *
     * The disk is private and the only door is `media.show`, so this check is
     * what separates one organization's media from another's at the HTTP layer.
     *
     * RLS blocks earlier: `media` has the `tenant_isolation` policy, and route
     * model binding does not even find another tenant's row — the request dies
     * as a 404. The explicit check exists because you do not rest an
     * authorization on another layer's side effect: if one day the route starts
     * receiving the model by another path (an id coming from a job, a manual
     * bind), this is where the rule stays written.
     */
    public function view(User $user, Media $media): bool
    {
        if (! $user->actsFor($media->organization_id)) {
            return false;
        }

        // A message's attachment is as visible as the conversation it is in,
        // and a colleague thread is its owner's alone (CustomerPolicy) — and
        // then as visible as the message's words: the ids are sequential, so
        // the timeline leaving the file out would only be a courtesy.
        if ($media->model_type === (new Interaction)->getMorphClass()) {
            $message = Interaction::with('customer')->find($media->model_id);

            return $message?->customer !== null
                && $user->can('view', $message->customer)
                && $message->textVisibleTo($user);
        }

        return true;
    }
}
