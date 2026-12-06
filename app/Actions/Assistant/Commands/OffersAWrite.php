<?php

namespace App\Actions\Assistant\Commands;

use App\Support\Assistant\Draft;

/**
 * A read that ends by offering to write something.
 *
 * The recommendation is the first: having said what to do, the next thing
 * somebody wants is that on their agenda, and asking them to retype it as
 * "tarefa do Marcos: …" is asking them to do the work twice.
 *
 * **The offer goes through the machinery that already exists**, and none of it
 * is duplicated here. What the command hands back is an ordinary `Draft`, built
 * by the same `WriteCommand` that builds one from a typed message — so the
 * title is truncated the same way, a date inside it is read by the same parser,
 * and the yes that accepts it is the same yes, answered by
 * `HandleAssistantCommand::answeredPendingWrite()`, re-resolving the customer
 * and re-checking the policy exactly as it does for a write somebody typed.
 * `desfazer` takes it back like any other.
 *
 * The alternative was a reply that says "quer que eu abra?" and a second intent
 * to catch the answer — a second write path, reachable only from here, with its
 * own idea of what a yes means.
 */
interface OffersAWrite
{
    /**
     * The draft this command's last answer offered, if it offered one.
     *
     * Read straight after `handle()` on the same instance, which is what the
     * container hands out per resolution.
     */
    public function offered(): ?Draft;
}
