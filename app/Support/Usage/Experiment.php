<?php

namespace App\Support\Usage;

use Illuminate\Support\Facades\Context;

/**
 * Marks every model call made inside a callback as part of one experiment run.
 *
 * A separate key from {@see Measured} on purpose. The services wrap their own
 * call in `Measured::as()`, and the innermost feature wins — so an experiment
 * expressed as a feature would be overwritten by `recommendation` the moment
 * the recommendation's own code ran. This key is set once around the run and
 * nothing inside replaces it, so the row keeps the real feature (what the call
 * was for) and gains the run (why it was made).
 *
 * Hidden context: it rides along like the feature does, but stays out of the
 * log lines Laravel decorates with ordinary context.
 */
final class Experiment
{
    public const CONTEXT_KEY = 'usage_experiment';

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function as(string $run, callable $callback): mixed
    {
        $previous = Context::getHidden(self::CONTEXT_KEY);

        Context::addHidden(self::CONTEXT_KEY, $run);

        try {
            return $callback();
        } finally {
            $previous === null
                ? Context::forgetHidden(self::CONTEXT_KEY)
                : Context::addHidden(self::CONTEXT_KEY, $previous);
        }
    }

    public static function current(): ?string
    {
        $run = Context::getHidden(self::CONTEXT_KEY);

        return is_string($run) && $run !== '' ? $run : null;
    }
}
