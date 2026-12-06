<?php

namespace App\Http\Middleware;

use App\Support\Superadmin\SupportSession;
use App\Support\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetCurrentOrganization
{
    public function handle(Request $request, Closure $next): Response
    {
        // Support mode changes *which organization the request is for*, and
        // nothing else — the agent stays signed in as themselves, so anything
        // written carries their own user_id. `organizationId()` re-checks the
        // gate and the time-box, so an expired or revoked visit falls back to
        // the agent's own organization here rather than anywhere else.
        $organizationId = ($request->hasSession() ? SupportSession::organizationId() : null)
            ?? $request->user()?->organization_id;

        // By id, not through the relation: `organizations` is under RLS and
        // $user->organization before set_config would come back null.
        Tenancy::useId($organizationId);

        return $next($request);
    }
}
