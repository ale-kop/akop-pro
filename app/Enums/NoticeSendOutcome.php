<?php

namespace App\Enums;

/**
 * How an attempt to send a proactive notice ended, as far as we can know.
 *
 * `Accepted` is Meta taking the message, **not** the phone receiving it: delivery
 * is not tracked on the assistant's number. `Unknown` is the honest third answer:
 * the connection failed with the request possibly already at Meta.
 */
enum NoticeSendOutcome: string
{
    /** Written before the request, so a process killed mid-send leaves a trace. */
    case Pending = 'pending';

    case Accepted = 'accepted';

    /** Meta answered with an error. Nothing was sent. */
    case Refused = 'refused';

    /** It failed in a way that cannot say whether the message left. */
    case Unknown = 'unknown';
}
