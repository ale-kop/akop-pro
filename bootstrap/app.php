<?php

use App\Http\Middleware\AuthenticateWebSession;
use App\Http\Middleware\EndRevokedSessions;
use App\Http\Middleware\GuardSupportSession;
use App\Http\Middleware\PreventJsonResponseCaching;
use App\Http\Middleware\SetCurrentOrganization;
use App\Http\Middleware\SetReferrerPolicy;
use App\Http\Middleware\WatchBackgroundWork;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Spatie\LaravelFlare\Facades\Flare;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Override the default redirect so route('login') is never called
        $middleware->redirectGuestsTo(fn () => route('login.create'));

        // Resolve the current organization from the authenticated user and
        // bind it into the container. Also sets app.organization_id in
        // PostgreSQL for the RLS safety net.
        //
        // It has to run **before** SubstituteBindings: route model binding
        // queries tables under RLS, and without app.organization_id the policy
        // returns no rows at all — every route with {number}, {member} etc. would
        // become a 404 in production. The priority list is what guarantees that
        // order; appendToGroup alone would leave the middleware after binding.
        $middleware->appendToGroup('web', SetCurrentOrganization::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, SetCurrentOrganization::class);

        // Filter/search endpoints serve HTML or JSON from the *same* URL
        // depending on the Accept header (see $request->wantsJson() usage),
        // and execute-filters.js pushes that same URL into
        // the address bar via history.replaceState. Without this, the
        // browser can serve a cached JSON response for a later real
        // navigation back to that URL (e.g. hitting "back" after opening a
        // detail page), showing raw JSON instead of the page.
        // What AKOP Pro support may do inside a customer's organization, and
        // the record of what it did. On the group and not on a route: a rule
        // listed per controller is a rule the next controller does not have.
        // After SetCurrentOrganization, so the tenant it polices is already the
        // entered one.
        $middleware->appendToGroup('web', GuardSupportSession::class);

        $middleware->appendToGroup('web', PreventJsonResponseCaching::class);

        // Neither background process can report its own death: the scheduled
        // checks only speak up when they find something, so a dead cron looks
        // exactly like a quiet week, and a worker that is not running throws
        // nothing for Flare to catch while briefings sit on `pending` forever.
        // This borrows a clock neither one owns — ordinary web traffic, reading
        // the pulse each of them writes. Two cache reads per request, and it can
        // never fail the request.
        $middleware->appendToGroup('web', WatchBackgroundWork::class);

        // Some of this app's URLs are secrets — a team invitation is a signed
        // link with the signature in the query string — and the pages rendering
        // them pull fonts from a third-party origin. Stating the referrer policy
        // keeps the full URL from travelling in a `Referer`, instead of trusting
        // every visitor's browser to default to it. See the middleware.
        $middleware->appendToGroup('web', SetReferrerPolicy::class);

        // Ends a session signed in under a password that has since changed. It
        // compares the hash stored in the session against the user's current one
        // and drops anything stale — so a password written by any path at all,
        // revoking or not, still closes the browsers that knew the old one.
        //
        // Nobody is signed out by the deploy itself: a session with no
        // `password_hash_web` gets one written rather than being dropped. Where
        // the dropped ones land is already configured — `redirectGuestsTo` above
        // feeds AuthenticateSession as well as Authenticate.
        $middleware->appendToGroup('web', AuthenticateWebSession::class);

        // The same job for an account the comparison above cannot reach: it
        // returns early when there is no password, so this ends sessions by when
        // they were signed in instead, against `users.sessions_revoked_at`. What
        // writes that column is `RevokeSessions`; see the middleware for why a
        // session with no stamp counts as old.
        $middleware->appendToGroup('web', EndRevokedSessions::class);

        /*
         * The WhatsApp webhook is called by Meta and authenticates through the
         * X-Hub-Signature-256 signature (VerifyWhatsAppWebhookSignature), so a
         * CSRF token the browser would attach is neither sent nor relevant.
         */
        $middleware->preventRequestForgery(except: [
            'whatsapp/webhook',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {

        // What actually sends anything to Flare. Installing the package,
        // publishing its config and setting FLARE_KEY do **not** report a single
        // exception without this line — the service provider wires the error
        // page and the tracer, never the reportable callback.
        //
        // It shipped missing, and the way that looked is the reason it is worth
        // a comment: `flare:test` says "key specified", the config resolves, the
        // dashboard is reachable and empty. An error tracker with nothing in it
        // reads as an application with no errors, which is the same shape of
        // silence this app now has three separate guards against.
        //
        // `ErrorReportingTest` asserts the report leaves over HTTP rather than
        // asserting this line is present, because what broke was never the
        // config — it was the belief that configuring it was enough.
        Flare::handles($exceptions);

        // Not every response reaches `SetReferrerPolicy`. Exceptions raised
        // inside the routing pipeline are converted to responses there and do
        // flow back out through the middleware — a 403 from a policy and a 422
        // from a FormRequest both keep the header. What escapes is anything that
        // unwinds past it, and the one that matters is `AuthenticationException`:
        // the redirect a guest gets, which is where somebody following a stale
        // invitation link ends up. This stamps those.
        $exceptions->respond(function (Response $response) {
            $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

            return $response;
        });

        // Not found => 404, and for an AJAX caller a message rather than a page.
        //
        // **Never `abort()` inside a render callback.** This used to end in
        // `abort(404)`, which throws a *new* NotFoundHttpException from inside
        // `Handler::renderViaCallbacks()` — where nothing catches it. It unwound
        // past the handler into PHP's fatal error handler, so every missing page
        // in production answered 500 instead of 404. Returning a response is the
        // only thing a render callback may do; `null` means "you handle it", and
        // Laravel's own renderer then draws the 404 page.
        //
        // It was invisible for the length of the app's life because the branch
        // was guarded by `config('app.debug')`: true locally and in the suite,
        // false in production, so the only environment that ran the broken line
        // was the one nobody runs tests in. `ErrorPageTest` pins debug off for
        // exactly that reason.
        //
        // ModelNotFoundException is deliberately not in this signature.
        // `Handler::prepareException()` converts it to NotFoundHttpException
        // *before* callbacks run, so listing it matches nothing — a `findOrFail()`
        // arrives here as the exception below, and is covered.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Recurso não encontrado.'], 404);
            }

            return null;
        });

        // Authorization (policy/gate) => 403
        $exceptions->render(function (AuthorizationException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Você não tem permissão para executar esta ação.'], 403);
            }

            return back()->withErrors(['auth' => 'Você não tem permissão para executar esta ação.']);
        });

        // Authentication (not logged in) => 401 or redirect to login
        //
        // The 401 also carries `redirect`: an AJAX action (data-ak-ajax) hitting
        // this mid-session doesn't get a modal with a dead "OK" button — the
        // session is gone, so `ajax-post.js` sends the browser straight to
        // `login.create` instead of just showing the error.
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            session()->flash('status', 'Sua sessão expirou. Faça login novamente.');

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Sua sessão expirou. Faça login novamente.',
                    'redirect' => route('login.create'),
                ], 401);
            }

            // Only a page the person navigated to is worth returning to after
            // signing in. An image the timeline lazy-loads after the session
            // lapsed is a `media.show` GET too, and `guest()` would keep it —
            // the next sign-in would then open a bare attachment instead of the
            // home or the screen a notice linked to. A browser without
            // `Sec-Fetch-Dest` is treated as a navigation, as before.
            if ($request->headers->get('Sec-Fetch-Dest', 'document') !== 'document') {
                return redirect()->route('login.create');
            }

            return redirect()->guest(route('login.create'));
        });

        // Validation => 422
        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->wantsJson()) {
                return response()->json([
                    'message' => collect($e->errors())->flatten()->first(),
                    'title' => 'Atenção',
                    'type' => 'warning',
                ], 422);
            }
        });

        // Expired or tampered signed URL => the invitation screen, not a bare 403.
        //
        // `ValidateSignature` throws this, and the only signed URLs in the app are
        // team invitations. A raw 403 on somebody's first contact with the product
        // tells them nothing about what to do next.
        $exceptions->render(function (InvalidSignatureException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Este convite expirou. Peça um novo ao administrador da sua equipe.',
                    'title' => 'Convite inválido',
                    'type' => 'error',
                ], 403);
            }

            return redirect()
                ->route('login.create')
                ->with('status', 'Este convite expirou ou o link está incorreto. Peça um novo ao administrador da sua equipe.');
        });

        // Throttle => 429
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Muitas requisições. Tente novamente em instantes.'], 429);
            }

            return back()->with('error', 'Muitas requisições. Tente novamente em instantes.');
        });

        // A page left open past its session => 419. `prepareException()` has
        // already turned the TokenMismatchException into an HttpException by the
        // time callbacks run, so it is recognized by what it wraps; without this
        // the generic callback below would pass on the framework's own
        // `CSRF token mismatch.` as the toast.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ($request->expectsJson() && $e->getPrevious() instanceof TokenMismatchException) {
                return response()->json([
                    'message' => 'Esta página expirou. Recarregue e tente de novo.',
                    'status' => 419,
                ], 419);
            }

            return null;
        });

        // Generic HTTP exceptions
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage() ?: 'Não foi possível concluir a ação.',
                    'status' => $e->getStatusCode(),
                ], $e->getStatusCode());
            }
        });

        // Anything else => 500, and for an AJAX caller a pt-BR message rather
        // than the framework's `Server Error` (or, with debug on, the
        // exception's own message — a developer's sentence in the customer's
        // toast). Not gated on debug, for the reason the 404 callback above
        // gives: a branch that only production runs is a branch no test sees.
        // The trace still goes to the log and to Flare; reporting happens
        // before rendering and is untouched by this.
        //
        // The exclusions are the exceptions that already carry an answer:
        // the framework renders them after the callbacks, and catching them
        // here would turn a 401, a 422 or a response somebody built on purpose
        // into a 500.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->expectsJson()
                || $e instanceof HttpExceptionInterface
                || $e instanceof HttpResponseException
                || $e instanceof AuthenticationException
                || $e instanceof ValidationException) {
                return null;
            }

            return response()->json(['message' => 'Erro interno no servidor. Tente novamente em instantes.'], 500);
        });

    })->create();
