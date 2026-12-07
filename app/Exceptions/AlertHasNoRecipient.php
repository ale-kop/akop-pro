<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Reported — never thrown — when an alert meant for an organization's
 * administrators has nobody to go to.
 *
 * The token and silence alerts exist to announce an outage the customer cannot
 * see coming. An alert that reaches nobody *is* that outage, only quieter: the
 * token expires, the line goes dark, and the one mail that would have said so
 * was never sent. With e-mail optional and worth something only once verified
 * (`User::mailableAddress()`), an organization whose administrators have no
 * verified address is an ordinary state, not a corrupt one — so it is
 * logged as an error, for somebody at AKOP Pro to reach them another way.
 */
class AlertHasNoRecipient extends RuntimeException
{
    public static function forOrganization(string $alert, int $organizationId): self
    {
        return new self(
            "The {$alert} alert for organization #{$organizationId} reached nobody: none of its administrators "
            .'has a verified e-mail address. Reach them another way — this alert is the only warning they get.'
        );
    }
}
