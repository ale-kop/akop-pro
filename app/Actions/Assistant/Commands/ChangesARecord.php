<?php

namespace App\Actions\Assistant\Commands;

use App\Support\Assistant\Written;

/**
 * A read that may have changed something on its way to an answer.
 *
 * **Not a {@see WriteCommand}, and the difference is what gets interpreted.** A
 * write command turns free text into a new record, which is why it drafts,
 * states the draft back and waits. A command here changes a record the
 * salesperson has already been shown — ticking off one of the entries it just
 * listed by number — so there is nothing to have misread and nothing to confirm.
 *
 * What it still owes is the record, because `desfazer` is the safety net for
 * both kinds and it can only reach what it is told about.
 */
interface ChangesARecord
{
    /**
     * What this command's last answer changed, if it changed anything.
     *
     * Read straight after `handle()` on the same instance, like
     * {@see OffersAWrite::offered()}.
     */
    public function wrote(): ?Written;
}
