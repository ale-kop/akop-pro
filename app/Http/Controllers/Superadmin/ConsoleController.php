<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Services\SupportConsoleService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The support console: what every organization consumed, and what it cost.
 *
 * No `$this->authorize()` in any action — `EnsureSuperadmin` runs on the whole
 * route group, and a per-action check would be the second-best place to
 * discover the group had lost its middleware.
 *
 * No route model binding on the organization either, and that is not an
 * oversight: `organizations` is under RLS, so binding would resolve only the
 * support agent's *own* organization and answer 404 for every other one. The id
 * arrives as an integer and everything about it is read through the SECURITY
 * DEFINER function — the same door, and the only one.
 */
class ConsoleController extends Controller
{
    public function __construct(
        private readonly SupportConsoleService $console,
    ) {}

    public function index(Request $request)
    {
        [$from, $to] = $this->month($request);

        return view('superadmin.index', [
            'organizations' => $this->console->organizations($from, $to),
            'month' => $from,
            // `config('app.locale')` is still `en`, so the month name is asked
            // of Carbon per instance rather than globally — the alternative
            // would be switching the whole app's locale for one heading.
            'monthLabel' => $from->copy()->locale('pt_BR')->isoFormat('MMMM [de] YYYY'),
        ]);
    }

    public function show(Request $request, int $organizationId)
    {
        [$from, $to] = $this->month($request);

        $organization = $this->console->organization($organizationId, $from, $to);

        abort_unless($organization, 404);

        return view('superadmin.organization', [
            'organization' => $organization,
            'byPayer' => $this->console->features($organizationId, $from, $to),
            'month' => $from,
            // `config('app.locale')` is still `en`, so the month name is asked
            // of Carbon per instance rather than globally — the alternative
            // would be switching the whole app's locale for one heading.
            'monthLabel' => $from->copy()->locale('pt_BR')->isoFormat('MMMM [de] YYYY'),
        ]);
    }

    /**
     * The reported month, as a naive wall-clock half-open range.
     *
     * Half-open (`>= from`, `< to`) rather than `whereBetween`: a message sent
     * at 23:59:59.4 on the last day of the month belongs to that month, and an
     * inclusive upper bound of `23:59:59` silently drops it. It is one row a
     * month at worst, which is exactly the kind of discrepancy nobody ever
     * finds the cause of.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function month(Request $request): array
    {
        // Anything unparseable falls back to the current month rather than
        // erroring: the parameter comes from a link in this page's own header,
        // and a typo in a URL is not worth a 500 on a support screen.
        $from = rescue(
            fn () => Carbon::createFromFormat('Y-m', (string) $request->query('mes'))->startOfMonth(),
            fn () => now()->startOfMonth(),
            report: false,
        );

        return [$from, $from->copy()->addMonth()];
    }
}
