<?php

namespace App\Http\Controllers\Auth\Concerns;

use App\Models\User;

/**
 * Where a granted sign-in sends the browser: the page that asked for it, or
 * the home.
 *
 * A guest who opens a link into the app — a WhatsApp notice pointing at one
 * customer, say — is sent to the login page by `redirect()->guest()` in
 * `bootstrap/app.php`, which keeps the URL they wanted in the session. Every
 * way in has to return there. Sending everybody to the home made a notice's
 * link land on the wrong screen whenever the session had lapsed, leaving the
 * person to find the customer again by hand.
 *
 * `intended()` pulls the URL out of the session as it reads it, so it is used
 * once and only by the step that actually grants the session — never by a step
 * that hands over to another one (the hardened mode's password form, the
 * handset challenge), which would spend it before anybody was signed in.
 */
trait ReturnsToTheRequestedPage
{
    private function afterSignIn(User $user): string
    {
        return redirect()->intended(route('profile.show', $user))->getTargetUrl();
    }
}
