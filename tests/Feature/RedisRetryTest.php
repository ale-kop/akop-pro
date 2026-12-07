<?php

namespace Tests\Feature;

use Illuminate\Redis\Connectors\PredisConnector;
use PHPUnit\Framework\Attributes\DataProvider;
use Predis\Connection\ConnectionException;
use Predis\Retry\Retry;
use Tests\TestCase;

/**
 * A dropped Redis connection is reconnected, not reported.
 *
 * The worker's own poll loop — `illuminate:queue:restart`, the paused checks,
 * the pulse — runs *outside* everything that catches a job's exceptions, so a
 * Redis blip lasting one round trip does not fail a job: it ends the process.
 * Supervisor starts another one, which is the right outcome for an outage and
 * an expensive way to survive a hiccup, and either way it arrives in the log as
 * an application error nobody can act on.
 *
 * What made that reachable is that the retry policy `config/database.php`
 * states was addressed to the wrong client. `max_retries` and `backoff_*` are
 * phpredis's keys; production runs Predis, which reads none of them and, with
 * no `retry` key naming a strategy, retries nothing at all. The settings were
 * present, plausible and inert — which is why this asserts the client's
 * *resolved* behaviour rather than the presence of the config that produces
 * it.
 */
class RedisRetryTest extends TestCase
{
    /**
     * Both connections, because they are separate clients: the queue works
     * through `default` and the cache — which the worker reads on every pass —
     * through `cache`.
     *
     * @return array<string, array{0: string}>
     */
    public static function connections(): array
    {
        return [
            'default' => ['default'],
            'cache' => ['cache'],
        ];
    }

    #[DataProvider('connections')]
    public function test_predis_retries_a_connection_that_went_away(string $name): void
    {
        $client = (new PredisConnector)->connect(
            config("database.redis.{$name}"),
            config('database.redis.options'),
        )->client();

        $retry = $client->getConnection()->getParameters()->retry;

        $this->assertInstanceOf(Retry::class, $retry);
        $this->assertGreaterThan(0, $retry->getRetries());
    }

    /**
     * The wait is capped, and it is in the unit Predis sleeps in.
     *
     * Sampled rather than called once, because the strategy is jittered: any
     * single draw may be near zero by design, so a floor asserted on one call
     * is a test that fails on its own randomness. What is actually being held
     * is the pair of numbers — a cap that is not a cap is a worker asleep
     * instead of draining its lane, and a `base` copied across from phpredis's
     * milliseconds is a backoff a thousand times shorter than it reads, which
     * is the same as none against a server that is restarting.
     */
    public function test_the_backoff_is_capped_and_measured_in_microseconds(): void
    {
        $client = (new PredisConnector)->connect(
            config('database.redis.default'),
            config('database.redis.options'),
        )->client();

        $strategy = $client->getConnection()->getParameters()->retry->getStrategy();

        $draws = array_map(fn () => $strategy->compute(5), range(1, 200));

        $this->assertLessThanOrEqual(1_000_000, max($draws));
        $this->assertGreaterThan(1_000, max($draws));
    }

    /**
     * The exception seen in production is one the retry actually catches.
     *
     * `Retry` decides by class list, so a strategy configured with a list of
     * its own that left this out would pass every other assertion here and
     * change nothing about the failure it exists for.
     */
    public function test_a_lost_connection_is_what_it_retries(): void
    {
        $client = (new PredisConnector)->connect(
            config('database.redis.default'),
            config('database.redis.options'),
        )->client();

        $connection = $client->getConnection();
        $attempts = 0;

        $result = $connection->getParameters()->retry->callWithRetry(
            function () use ($connection, &$attempts) {
                if (++$attempts < 2) {
                    throw new ConnectionException(
                        $connection,
                        'Stream is already at the end [tcp://127.0.0.1:6379]',
                    );
                }

                return 'PONG';
            },
        );

        $this->assertSame('PONG', $result);
        $this->assertSame(2, $attempts);
    }
}
