<?php

namespace App\Providers;

use App\Enums\MissingTenantAction;
use App\Models\User;
use App\Support\QueuePulse;
use App\Support\Tenancy;
use App\Support\Usage\Measured;
use Carbon\Carbon;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Default binding so BelongsToOrganization global scope never throws
        // "Target class does not exist" before the middleware sets the real org.
        // SetCurrentOrganization middleware overwrites this with the actual org.
        $this->app->instance('currentOrganization', null);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Carbon::setLocale('pt_BR');
        // setlocale(LC_TIME, config('app.locale'));
        Carbon::setLocale(config('app.locale'));
        Model::shouldBeStrict(! $this->app->isProduction());

        // Who asked travels with the jobs a signed-in person dispatches, so a
        // usage row written by the worker still names them.
        Measured::carryIntoJobs();

        // The other invariant that fails in silence — but unlike strict mode,
        // this one stays on in production, reporting instead of raising.
        //
        // The value of the guard is the *alert*; raising is only how development
        // delivers it. In production the query was already coming back empty
        // before the guard existed, so raising there would turn a quiet bug into
        // a 500 for the customer — worse than the silence it replaces — while
        // reporting leaves behaviour untouched and still tells us. Which of the
        // two the running process gets is `forProcess()`'s to decide, and it
        // reads the audience rather than the environment.
        Tenancy::onMissingTenant(MissingTenantAction::forProcess($this->app));

        $this->registerWhatsAppClient();
        $this->registerLinkedDeviceClient();
        $this->registerSuperadminGate();
        $this->registerAiRateLimiters();
        $this->registerQueuePulse();
        $this->registerTenantFailSafe();
    }

    /**
     * The worker never starts a job standing inside the previous one's tenant.
     *
     * Every job enters and leaves through `Tenancy::runFor()`, so this catches
     * nothing that is written correctly — which is the point. It is the net
     * under a job that returns by a path nobody wrote a `finally` for, and it
     * turns "the next company's job reads this company's rows" into the failure
     * the rest of the system already handles.
     *
     * **`Looping` and not `after`/`failing`/`exceptionOccurred`.** Those fire
     * around *a job*, and a job is not always the outermost thing running: under
     * the `sync` connection — the test suite, and any inline dispatch — a job
     * runs nested inside its caller's tenant, so clearing there would destroy
     * the tenant the caller is still standing in. That is exactly the bug
     * `runFor` exists to stop, reintroduced by the safety net. `Looping` fires
     * between jobs on a real worker, where "no tenant" is the only correct
     * answer and nothing is nested inside it.
     *
     * The read is a container lookup and the write only happens when something
     * actually leaked, so an idle worker pays nothing: `Looping` also fires on
     * the passes where the queue is empty (see `registerQueuePulse`), and an
     * unconditional `forget()` here would be a `set_config` round trip to
     * PostgreSQL several times a second, forever.
     */
    private function registerTenantFailSafe(): void
    {
        Queue::looping(function (): void {
            if (Tenancy::current() === null) {
                return;
            }

            // An unreachable database must not take the worker down; the job
            // about to be reserved will fail on its own terms and be retried.
            rescue(fn () => Tenancy::forget(), report: false);
        });
    }

    /**
     * The worker's sign of life, written from inside the worker's own loop.
     *
     * `Looping` fires on every pass of `queue:work`'s daemon loop, including the
     * passes where the queue is empty and it is about to sleep. That is what
     * makes it a *liveness* signal: it stops when the process stops, not when
     * the work runs out. A heartbeat dispatched as a scheduled job would have
     * measured cron and the worker together, and reported both as broken
     * whenever either one was.
     *
     * **The listener must never return `false`.** `daemonShouldRun()` dispatches
     * this through `until()` and reads a `false` as "pause this worker" — a
     * monitoring hook that stopped the thing it monitors. The closure returns
     * void, and `rescue()` returns null on failure, so neither path can say it.
     *
     * `rescue()` for the reason the middleware has one: an unreachable cache
     * must not take the worker down with it. The cost of the beat itself is two
     * Redis commands per loop, which against `--sleep=3` is well under one per
     * second, on a connection the queue driver is already using.
     */
    private function registerQueuePulse(): void
    {
        Queue::looping(function () {
            rescue(function (): void {
                $pulse = $this->app->make(QueuePulse::class);

                if ($pulse->isWatched()) {
                    $pulse->beat();
                }
            });
        });
    }

    /**
     * AKOP Pro's support role, as a gate rather than a role check scattered
     * around: `$user->can('superadmin')` in a controller, `@can('superadmin')`
     * in a view, `EnsureSuperadmin` on the routes.
     *
     * Deliberately **not** a `Gate::before` returning true. That form would
     * grant every ability in the app — including the policies that keep one
     * organization out of another's records — to a session that is supposed to
     * be looking, not editing at will. Support acts by entering an
     * organization, where the ordinary policies then apply as they do for
     * anybody else; it does not act by outranking them.
     */
    private function registerSuperadminGate(): void
    {
        Gate::define('superadmin', fn (User $user) => $user->isSuperadmin());
    }

    /**
     * Graph API client (WhatsApp Cloud API). With no token it uses the app token
     * configured in services.whatsapp.token — the test-assets one, used for the
     * App Review evidence. With a token it operates on behalf of a customer
     * connected through Embedded Signup.
     */
    /**
     * The direct-connection sidecar's control port, on loopback. A pairing waits for the
     * phone-facing code and an unlink for the server's answer, so the timeout
     * is a minute; a sidecar that is not listening fails in two seconds.
     * Signing and checking the answer's signature are `Sidecar`'s.
     */
    private function registerLinkedDeviceClient(): void
    {
        // Public reads of the reference project (`akop:protocol-upstream`):
        // anonymous, well inside GitHub's 60 requests an hour.
        Http::macro('github', fn () => Http::baseUrl('https://api.github.com')
            ->withHeaders(['Accept' => 'application/vnd.github+json', 'User-Agent' => 'akop-pro'])
            ->connectTimeout(5)
            ->timeout(30));

        Http::macro('linkedDevice', fn () => Http::baseUrl(config('akop.direct.control_url'))
            ->acceptJson()
            ->connectTimeout(2)
            ->timeout(60));
    }

    private function registerWhatsAppClient(): void
    {
        Http::macro('whatsapp', function (?string $token = null) {
            $config = config('services.whatsapp');

            $client = Http::baseUrl($config['graph_url'].'/'.$config['graph_version'])
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(30);

            // Endpoints de OAuth (/oauth/access_token, /debug_token) autenticam
            // por query string — recebem string vazia e ficam sem Bearer.
            $resolved = $token ?? $config['token'];

            return filled($resolved) ? $client->withToken($resolved) : $client;
        });
    }

    /**
     * Ceilings on the endpoints that spend AKOP's money per request.
     *
     * Every one of them is authenticated, so this is a **cost control and not
     * an authentication control** — it does not make a stranger's request fail,
     * it makes a legitimate caller's thousandth request fail. The case it is
     * actually for is a session that leaks: a remember-me cookie outlives the
     * browser, so whoever holds one holds it until somebody revokes it
     * (`RevokeSessions`), and a loop on an account nobody is watching is an
     * unbounded bill.
     *
     * **Keyed by user id, never by IP.** These are salespeople, and a whole
     * office behind one address is one IP — an IP key would throttle the team
     * while leaving the leaked-credential case exactly where it was, which is
     * the one shape of this that matters. The `ip()` fallback is unreachable
     * behind `auth` and exists so a route moved out from behind
     * them fails closed rather than sharing one global bucket.
     *
     * **The daily ceiling is the half that does the work.** An hourly limit
     * alone still permits 720 analyses a day on a stolen session; what stops that
     * is a number that does not reset every hour. The hourly one is there to
     * make a runaway *visible* the first time somebody hits it rather than at
     * midnight.
     *
     * The numbers are a human's pace with headroom, not a measured capacity:
     * nobody presses "Avaliar" twenty times an hour on purpose. They are deliberately not env vars — what a person can plausibly
     * click is not a fact about the environment, and staging permitting more
     * than production would make a rehearsal prove nothing. Raise them when
     * somebody legitimate complains; that complaint is data and a guess is not.
     */
    private function registerAiRateLimiters(): void
    {
        // The two buttons on the customer screen, in one bucket rather than
        // two: they are the same act from the salesperson's side — "tell me
        // about this person" — and two separate allowances would let somebody
        // hit the combined ceiling of both while neither is exhausted.
        RateLimiter::for('ai-analysis', fn (Request $request) => [
            Limit::perHour(20)->by($this->rateLimitKey($request)),
            Limit::perDay(100)->by($this->rateLimitKey($request)),
        ]);
    }

    /**
     * Whose allowance this request spends.
     *
     * The same key is handed to both windows of a limiter on purpose: `Limit`
     * appends its own `attempts:N:decay:M` to whatever it is given, so the
     * hourly and daily counters stay separate without this having to say so.
     * `AiSpendLimitTest` pins that, because the design leans on it and losing
     * it would be silent — a daily ceiling sharing the hourly one's counter
     * still answers 429 under load while no longer bounding a day.
     *
     * Prefixed because `RateLimiter` keys are strings in one shared cache: a
     * bare id would collide with anything else that ever keys by one, and a
     * future limiter keyed by organization would share a bucket with this one
     * on small numbers.
     */
    private function rateLimitKey(Request $request): string
    {
        return $request->user()
            ? 'user:'.$request->user()->getKey()
            : 'ip:'.$request->ip();
    }
}
