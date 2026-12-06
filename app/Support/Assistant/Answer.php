<?php

namespace App\Support\Assistant;

use App\Enums\AssistantIntent;
use App\Models\Customer;

/**
 * One reply, on its way out.
 *
 * Five things travel together because they are decided together and written
 * together: the text, the intent it answers, an offer it may be making, the
 * customer it was about, and the record it just wrote. The customer is what
 * lets the *next* message say "e o telefone?" and be understood; the record is
 * what lets it say "desfazer". Both are stored on the outbound row and read
 * back by `AssistantMessage` — `lastSubjectFor()` and `lastWriteFor()`.
 */
final class Answer
{
    public function __construct(
        public readonly string $text,
        public readonly ?AssistantIntent $intent = null,
        /** A numbered list or a write awaiting a yes — see `AssistantMessage::pendingOffer()`. */
        public readonly ?array $pending = null,
        public readonly ?Customer $customer = null,
        /** What this reply created, as `['type' => …, 'id' => …]`, for `desfazer`. */
        public readonly ?array $wrote = null,
    ) {}
}
