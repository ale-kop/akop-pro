<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\TestCase;

/**
 * The three numbers that have to agree across four files, in three languages.
 *
 * A job declares `$timeout` in PHP. `config/queue.php` declares `retry_after`.
 * `deploy/supervisor/akop-pro-queue.conf` declares `stopwaitsecs` and which
 * queues each worker drains, in an ini file nothing in the application ever
 * reads. Every pair below has to hold, and not one of them fails loudly when it
 * stops holding:
 *
 * - `retry_after` under a job's `$timeout` makes the broker hand a job that is
 *   still running to a second worker. Two workers, one job, both finishing:
 *   the reading runs twice and is billed twice, and nothing anywhere
 *   reports an error.
 * - `stopwaitsecs` under a job's `$timeout` means every deploy that lands
 *   mid-job SIGKILLs it. No `failed()` runs, no `failed_jobs` row is written,
 *   and the record stays on `processing` until `retry_after` releases it.
 * - a queue nobody drains is a job that sits in Redis forever. The dispatch
 *   succeeds, the screen polls, and the work never starts.
 *
 * The rule for the first one has been written in AGENTS.md and `.env.example`
 * since long before this test — which is the point. A rule that only exists as
 * prose is checked exactly as often as somebody remembers it.
 */
class QueueConfigurationTest extends TestCase
{
    /**
     * Production runs `QUEUE_CONNECTION=redis`; `database` is the framework
     * default and would be what a mistyped env falls back to, so both are held
     * to the same bar.
     *
     * This reads the **resolved** value, which means the developer's own `.env`
     * is in scope and not just the default in `config/queue.php`. That is
     * deliberate: a local `REDIS_QUEUE_RETRY_AFTER` copied from a
     * `stopwaitsecs` into the wrong setting sits below the 220-second
     * `DeliverNextStep` and passes every other check.
     *
     * What it still cannot see is the server's `.env`, which is the one that
     * bills anybody. A green suite here says the value is right *where the suite
     * ran*; production is checked on production.
     *
     * @return array<string, array{0: string}>
     */
    public static function connections(): array
    {
        return [
            'redis' => ['redis'],
            'database' => ['database'],
        ];
    }

    #[DataProvider('connections')]
    public function test_retry_after_outlasts_the_slowest_job(string $connection): void
    {
        $retryAfter = (int) config("queue.connections.{$connection}.retry_after");
        [$slowest, $timeout] = $this->slowestJob();

        $this->assertGreaterThan(
            $timeout,
            $retryAfter,
            "{$connection}'s retry_after ({$retryAfter}s) is not greater than {$slowest}'s \$timeout ({$timeout}s). "
            .'The broker would release the job to a second worker while the first is still running it.',
        );
    }

    /**
     * The lane a job runs in is what decides how long its worker must wait for
     * it, so this pairs each program with the jobs it can actually pick up
     * rather than with the slowest job in the application.
     */
    public function test_each_worker_waits_longer_than_the_slowest_job_it_can_pick_up(): void
    {
        $timeouts = $this->jobTimeouts();

        foreach ($this->programs() as $program => $config) {
            $slowest = 0;
            $slowestJob = null;

            foreach ($config['queues'] as $queue) {
                foreach ($this->jobsOn($queue) as $job) {
                    if ($timeouts[$job] > $slowest) {
                        $slowest = $timeouts[$job];
                        $slowestJob = $job;
                    }
                }
            }

            $this->assertGreaterThan(
                $slowest,
                $config['stopwaitsecs'],
                "{$program} stops waiting after {$config['stopwaitsecs']}s, but can be running {$slowestJob} "
                ."for {$slowest}s. A deploy would SIGKILL it mid-job.",
            );
        }
    }

    /**
     * The half of the lane split that the PHP cannot see. Naming a queue in a
     * job is free and silent; it only means anything if some worker is told to
     * drain it.
     */
    public function test_every_queue_a_job_dispatches_to_is_drained(): void
    {
        $drained = collect($this->programs())->flatMap(fn (array $p) => $p['queues'])->unique();

        foreach ($this->queuesInUse() as $queue) {
            $this->assertContains(
                $queue,
                $drained->all(),
                "Jobs are dispatched to the '{$queue}' queue and no worker in "
                .'deploy/supervisor/akop-pro-queue.conf drains it. They would never run.',
            );
        }
    }

    /**
     * The webhook lane exists to be free when a message arrives, which it stops
     * being the moment it is allowed to pick up an AI job that runs for minutes.
     * Asserting the whole point of the split rather than the string that
     * implements it.
     */
    public function test_the_webhook_lane_is_never_occupied_by_a_long_job(): void
    {
        $timeouts = $this->jobTimeouts();

        $dedicated = collect($this->programs())
            ->filter(fn (array $p) => $p['queues'] === ['webhooks']);

        $this->assertNotEmpty(
            $dedicated,
            'No worker is dedicated to the webhooks queue, so an inbound message can still '
            .'wait behind a model call. Priority ordering alone does not help a busy worker.',
        );

        foreach ($this->jobsOn('webhooks') as $job) {
            $this->assertLessThanOrEqual(
                60,
                $timeouts[$job],
                "{$job} runs in the webhooks lane for up to {$timeouts[$job]}s. That lane is the one "
                .'a customer waits on; long work belongs on default.',
            );
        }
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function slowestJob(): array
    {
        $timeouts = $this->jobTimeouts();
        $slowest = array_search(max($timeouts), $timeouts, true);

        return [$slowest, $timeouts[$slowest]];
    }

    /**
     * Every job class and the `$timeout` it declares, read off the class rather
     * than instantiated — the constructors take payloads this test has no
     * business inventing.
     *
     * A job with no `$timeout` falls back to the worker's own, which is
     * Laravel's 60-second default since the supervisor command sets no
     * `--timeout`.
     *
     * @return array<string, int>
     */
    private function jobTimeouts(): array
    {
        $timeouts = [];

        foreach ($this->jobClasses() as $class) {
            $timeouts[class_basename($class)] =
                (new ReflectionClass($class))->getDefaultProperties()['timeout'] ?? 60;
        }

        return $timeouts;
    }

    /**
     * @return list<string>
     */
    private function jobsOn(string $queue): array
    {
        return collect($this->jobClasses())
            ->filter(fn (string $class) => $this->queueOf($class) === $queue)
            ->map(fn (string $class) => class_basename($class))
            ->values()
            ->all();
    }

    /**
     * A job declares its lane through a `QUEUE` constant it passes to
     * `onQueue()`; everything else lands on `default`.
     */
    private function queueOf(string $class): string
    {
        return (new ReflectionClass($class))->getConstants()['QUEUE'] ?? 'default';
    }

    /**
     * @return list<string>
     */
    private function queuesInUse(): array
    {
        return collect($this->jobClasses())
            ->map(fn (string $class) => $this->queueOf($class))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<class-string>
     */
    private function jobClasses(): array
    {
        return collect(glob(app_path('Jobs/*.php')))
            ->map(fn (string $path) => 'App\\Jobs\\'.basename($path, '.php'))
            ->filter(fn (string $class) => class_exists($class))
            ->values()
            ->all();
    }

    /**
     * The supervisor file, parsed into the two facts this test needs: which
     * queues each program drains, and how long it waits before SIGKILL.
     *
     * @return array<string, array{queues: list<string>, stopwaitsecs: int}>
     */
    private function programs(): array
    {
        $conf = file_get_contents(base_path('deploy/supervisor/akop-pro-queue.conf'));

        // Split on the section headers, keeping them, then keep only programs —
        // the [group:] section at the bottom has neither of these fields.
        $sections = preg_split('/^\[(.+)\]$/m', $conf, -1, PREG_SPLIT_DELIM_CAPTURE);

        $programs = [];

        for ($i = 1; $i < count($sections); $i += 2) {
            $name = $sections[$i];
            $body = $sections[$i + 1];

            if (! str_starts_with($name, 'program:')) {
                continue;
            }

            preg_match('/^command=.*--queue=(\S+)/m', $body, $queues);
            preg_match('/^stopwaitsecs=(\d+)/m', $body, $wait);

            $this->assertNotEmpty($queues, "{$name} does not name the queues it drains.");
            $this->assertNotEmpty($wait, "{$name} sets no stopwaitsecs, so it defaults to 10 seconds.");

            $programs[substr($name, strlen('program:'))] = [
                'queues' => explode(',', $queues[1]),
                'stopwaitsecs' => (int) $wait[1],
            ];
        }

        $this->assertNotEmpty($programs, 'No worker programs were parsed out of the supervisor config.');

        return $programs;
    }
}
