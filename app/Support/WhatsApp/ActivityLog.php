<?php

namespace App\Support\WhatsApp;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Session;

/**
 * Record of the calls made to the Graph API, kept in the session.
 *
 * It exists for the App Review video evidence: the reviewer needs to see the
 * endpoint called, the payload and Meta's raw response on the app's own screen,
 * without opening the console. It is not message storage — only the trail of the
 * current session's calls.
 */
class ActivityLog
{
    private const SESSION_KEY = 'whatsapp.activity';

    private const LIMIT = 20;

    public static function all(): Collection
    {
        return collect(Session::get(self::SESSION_KEY, []));
    }

    public static function record(string $label, string $endpoint, array $payload, array $response, bool $ok = true): void
    {
        // Nothing to record for outside a request. The log exists to be read on
        // the App Review screen, and a queue worker or a scheduled command has
        // no screen and no session — writing there would spend a session file
        // per job on something nobody can ever open. `isStarted()` and not
        // `runningInConsole()`: the latter is true under PHPUnit too, which
        // would silently blank the log in the very tests that assert it.
        if (! Session::isStarted()) {
            return;
        }

        $entries = self::all()
            ->prepend([
                'label' => $label,
                'endpoint' => $endpoint,
                'payload' => $payload,
                'response' => $response,
                'ok' => $ok,
                'at' => now()->format('H:i:s'),
            ])
            ->take(self::LIMIT)
            ->values()
            ->all();

        Session::put(self::SESSION_KEY, $entries);
    }

    public static function clear(): void
    {
        Session::forget(self::SESSION_KEY);
    }
}
