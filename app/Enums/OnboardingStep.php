<?php

namespace App\Enums;

/**
 * Where a WhatsApp sign-up conversation has got to.
 *
 * The values are English because nothing outside the database reads them — the
 * script the salesperson actually sees lives in `AdvanceWhatsappOnboarding`,
 * in pt-BR like every other string a user reads. `AssistantIntent` is
 * pt-BR for the opposite reason: those values *are* the contract with a
 * language model.
 *
 * One question since 2026-10-23 (README, "Sign-up over WhatsApp"): a row
 * is waiting for a name or it is done.
 */
enum OnboardingStep: string
{
    /**
     * The one question the script asks. A sign-up is the handset and a name:
     * the address that used to follow is optional contact data now, added from
     * the profile if ever, and the business-number question separated nothing
     * once the line connected had to be the login handset anyway.
     */
    case AwaitingName = 'awaiting_name';

    case Completed = 'completed';

    public function isComplete(): bool
    {
        return $this === self::Completed;
    }

    /**
     * Null when the column holds something this version does not know — the
     * same treatment `WhatsappSignupSession::event()` gives Meta's vocabulary,
     * and for a related reason: a row written by a newer deploy must not throw
     * in an older one mid-rollout.
     */
    public static function tryFromValue(?string $value): ?self
    {
        return $value === null ? null : self::tryFrom($value);
    }
}
