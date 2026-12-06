<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Services\SupportAuditService;
use App\Services\SupportConsoleService;
use Illuminate\Http\Request;

/**
 * The support record, read as visits.
 *
 * Reading it is not itself logged, and that is deliberate rather than an
 * oversight: this page is outside any visit, and a log that recorded people
 * looking at the log would fill with the act of auditing rather than with what
 * was audited.
 *
 * No `$this->authorize()`: `EnsureSuperadmin` runs on the whole group.
 */
class AuditController extends Controller
{
    public function __construct(
        private readonly SupportAuditService $audit,
        private readonly SupportConsoleService $console,
    ) {}

    public function index(Request $request)
    {
        $organizationId = $request->integer('organizacao') ?: null;

        $retentionMonths = (int) config('akop.audit_retention_months');

        return view('superadmin.audit', [
            'visits' => $this->audit->visits($organizationId),
            'summary' => $this->audit->summary($organizationId),
            // Stated on screen because the totals above cannot state it.
            // `summary()` counts what is left, so after the first purge "12
            // visitas" becomes "3" and an untouched month becomes
            // indistinguishable from a forgotten one. The window is the
            // difference, and only the page can say it.
            'retentionMonths' => $retentionMonths,
            'retainedSince' => now()->subMonths($retentionMonths)->startOfDay(),
            // Only to name the filter on screen. The log carries the
            // organization's name as text of its own, so this is never what the
            // rows are read from — a filter for an organization deleted since
            // still shows its visits.
            'organization' => $organizationId
                ? $this->console->organization($organizationId, now()->startOfMonth(), now()->addMonth())
                : null,
        ]);
    }
}
