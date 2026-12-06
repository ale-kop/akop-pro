<?php

namespace App\Http\Controllers;

use App\Enums\CalendarScope;
use App\Support\Week;
use App\View\Components\Calendar\Board;
use Illuminate\Http\Request;

/**
 * The week as a board of dated commitments.
 *
 * The dashboard's "Tarefas da semana" has linked here since it was written; the
 * link pointed at `#` until this existed.
 *
 * Both the week and the scope arrive as `filter[…]`, which is not decoration:
 * that is the prefix `execute-filters.js` serialises and mirrors into the
 * address bar, so a week somebody navigated to is a URL they can send to
 * somebody else.
 */
class CalendarController extends Controller
{
    public function index(Request $request)
    {
        $week = Week::containing($request->input('filter.week'));
        $scope = CalendarScope::fromRequest($request->input('filter.scope'));

        if ($request->wantsJson()) {
            return response()->json([
                'updatableSlots' => [Board::slot($request->user(), $week, $scope)],
            ]);
        }

        return view('calendar.index', [
            'week' => $week,
            'scope' => $scope,
            'days' => Board::query($request->user(), $week, $scope),
        ]);
    }
}
