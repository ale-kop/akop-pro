<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\NoticeSend;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Where the button of a WhatsApp notice lands: `/aviso/{send}`.
 *
 * **No `auth` on the route, and that is the design.** A guest has no tenant, so
 * nothing about the send can be read for them: they get the same redirect for
 * any id, and nothing is read or written in the database. It also means a
 * person who has never signed in on this browser is asked to sign in, rather
 * than being told by the `AuthenticationException` handler that a session they
 * never had expired.
 *
 * The sign-in returns here (`redirect()->guest()`), and then the row decides:
 * it must be this person's, or it is a 404, so a forwarded link opens nothing.
 * What the customer's panel shows is still decided there, by its own policy.
 *
 * The first open is the measurement (`opened_at`), written by the recipient
 * only. A guest who gives up exists only in the log line, which keeps 14 days;
 * docs-and-specs/proactive-notices.md says what that can and cannot answer.
 */
class NoticeLinkController extends Controller
{
    /** Set when a guest arrives, read back after the sign-in brings them here again. */
    private const CAME_AS_GUEST = 'notice_link_guest';

    /**
     * Meta fetches a button's address by itself, several times in the same
     * second, the moment the message goes out. Counted, every notice would look
     * like somebody stopping at the login.
     */
    private const META_CRAWLER = 'facebookexternalhit';

    public function __invoke(Request $request, int $send): RedirectResponse
    {
        if (str_contains((string) $request->userAgent(), self::META_CRAWLER)) {
            return redirect()->route('login.create');
        }

        $user = auth()->user();

        Log::info('Notice link opened', ['send' => $send, 'signed_in' => $user !== null, 'user_id' => $user?->id]);

        if (! $user) {
            session()->put(self::CAME_AS_GUEST, $send);

            return redirect()->guest(route('login.create'))->with('status', 'Entre para ver o aviso.');
        }

        $row = NoticeSend::find($send);

        abort_unless($row && $row->user_id === $user->id, 404);

        $cameAsGuest = session()->pull(self::CAME_AS_GUEST) === $send;

        if (! $row->opened_at) {
            $row->update(['opened_at' => now(), 'opened_after_login' => $cameAsGuest]);
        }

        // Through the customer scope: gone, or a colleague thread with no
        // customer page to act on, is the person's home.
        return $row->customer_id && Customer::whereKey($row->customer_id)->exists()
            ? redirect()->route('customers.show', $row->customer_id)
            : redirect()->route('profile.show', $user);
    }
}
