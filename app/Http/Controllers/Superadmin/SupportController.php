<?php

namespace App\Http\Controllers\Superadmin;

use App\Enums\SupportAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Superadmin\EnterOrganizationRequest;
use App\Services\SupportConsoleService;
use App\Support\Superadmin\SupportSession;
use Illuminate\Http\Request;

/**
 * Entering, leaving, and unlocking edits inside a customer's organization.
 *
 * Three separate acts because they are three separate lines in the record.
 * "Somebody looked" and "somebody changed something" are different facts, and a
 * console that could not tell them apart would make the log almost worthless —
 * most support is looking.
 *
 * No `$this->authorize()`: `EnsureSuperadmin` runs on the whole group, and
 * entering additionally sits behind `password.confirm`. The rest of the visit
 * is policed on every request by `GuardSupportSession`, not from here.
 */
class SupportController extends Controller
{
    public function __construct(
        private readonly SupportConsoleService $console,
    ) {}

    /**
     * Enter an organization.
     *
     * The password is confirmed by the request, per entry rather than per
     * session — see `EnterOrganizationRequest` for why not the framework's
     * `password.confirm`.
     *
     * The name is resolved through the console's SECURITY DEFINER function and
     * carried into the session, because everything after this runs *inside* the
     * tenant — and reading the organization back from there would work, right
     * up until an agent whose visit expired mid-request saw a blank banner.
     */
    public function store(EnterOrganizationRequest $request, int $organizationId)
    {
        $organization = $this->console->organization($organizationId, now()->startOfMonth(), now()->addMonth());

        abort_unless($organization, 404);

        SupportSession::start($organization->id, $organization->name);
        SupportSession::record(SupportAction::Enter, $request);

        // The customer list and not the agent's own profile: the profile would
        // render the agent's row — which is in AKOP's organization, not this
        // one — and read as though support had somehow become a member here.
        // The list is what somebody entering to help actually came to see.
        return redirect()->route('customers.index');
    }

    /**
     * Leave. Recorded before the session is cleared, or the line would have no
     * organization on it.
     */
    public function destroy(Request $request)
    {
        SupportSession::record(SupportAction::Exit, $request);
        SupportSession::stop();

        return redirect()->route('superadmin.index');
    }

    /**
     * Unlock editing for the rest of the visit.
     *
     * Deliberately not reversible from the UI: switching back to read-only
     * would suggest the visit is safe again, when what the record shows is that
     * writing was available from this moment. Leaving and re-entering is the
     * honest way to go back to reading, and it writes both lines.
     */
    public function writes(Request $request)
    {
        abort_unless(SupportSession::isActive(), 404);

        SupportSession::allowWrites();
        SupportSession::record(SupportAction::AllowWrites, $request);

        return back();
    }
}
