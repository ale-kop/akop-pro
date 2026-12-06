<?php

namespace App\Policies;

use App\Models\Customer;
use App\Models\FollowUpAnswer;
use App\Models\User;

class FollowUpAnswerPolicy
{
    /**
     * Answering a question about a customer is for that customer's own seller
     * — the person whose queue asked it. An administrator looking at a
     * colleague's customer has no card for them, and an answer from there
     * would quiet nothing on anybody's home while still changing the record.
     */
    public function create(User $user, Customer $customer): bool
    {
        return $customer->assigned_to === $user->getKey();
    }

    /**
     * Taking an answer back is for whoever gave it. RLS already keeps every
     * other organization out; this keeps a colleague from undoing somebody
     * else's "não fechou".
     */
    public function delete(User $user, FollowUpAnswer $answer): bool
    {
        return $answer->user_id === $user->getKey();
    }
}
