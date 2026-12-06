<?php

namespace App\Enums;

use Illuminate\Foundation\Application;

/**
 * What happens when a tenant table is queried with no organization entered.
 *
 * The condition is a bug in every environment; what differs is who is standing
 * in front of it. Development and the test suite want it to stop the world.
 * Production wants the alert without the outage — the query was already
 * returning nothing before the guard existed, so raising there converts a quiet
 * bug into a visible one *for the customer*, which is a worse trade than the
 * silence it replaces.
 */
enum MissingTenantAction
{
    /** No guard at all. */
    case Ignore;

    /** Report to Flare and let the query run — it comes back empty, as it did before. */
    case Report;

    /** Raise MissingTenantException. */
    case Throw;

    /**
     * The action for the process now running.
     *
     * The split is by audience rather than by environment, which is why this is
     * not simply `isProduction()`. `artisan tinker` is production by
     * environment and development by audience: a person is at the prompt, an
     * empty collection is a wrong answer they will read as the state of the
     * database and act on, and a report goes to the one reader already looking
     * at the screen. The argument for `Report` — that raising turns a quiet bug
     * into a 500 — has no customer here to spend it on. Flare 9251216 is one of
     * those sessions, filed as a production error against nothing.
     *
     * `runningConsoleCommand()` and not `runningInConsole()`: the scheduler and
     * the queue worker are console too, and there somebody *is* waiting on the
     * far end of the work, so raising costs them the job rather than a re-typed
     * line.
     */
    public static function forProcess(Application $app): self
    {
        if (! $app->isProduction()) {
            return self::Throw;
        }

        return $app->runningConsoleCommand('tinker')
            ? self::Throw
            : self::Report;
    }
}
