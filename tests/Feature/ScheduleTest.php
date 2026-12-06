<?php

namespace Tests\Feature;

use App\Actions\Agenda\RecordPendingRequests;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * When each scheduled command actually fires.
 *
 * A schedule is the one kind of configuration nobody reads back. Move an entry
 * by three hours and everything still passes, still deploys, and still runs —
 * just not when anybody meant. The failure surfaces weeks later as "the digest
 * arrives at five in the morning now", if it surfaces at all.
 *
 * These assert the **instant**, in UTC, rather than the string in the file.
 * That is deliberate: `dailyAt('04:00')` and
 * `dailyAt('07:00')->timezone('UTC')` are the same moment written two ways, and
 * a test that compared expressions would call the second a change while a test
 * that compares instants correctly calls it a rewrite. What must not move is
 * the moment.
 */
class ScheduleTest extends TestCase
{
    /**
     * `whatsapp:check-tokens` is the entry that used to carry
     * `->timezone('UTC')`, a leftover from when `app.timezone` was UTC. Dropping
     * it made the file uniform; this is what proves it did not also move the
     * command. 07:00 UTC is 04:00 in São Paulo, and Brazil has had no DST since
     * 2019, so the two spellings coincide the whole year.
     *
     * @param  string  $expression  the cron expression, always in UTC
     */
    #[DataProvider('scheduled')]
    public function test_it_fires_when_it_is_meant_to(string $command, string $expression): void
    {
        $event = $this->event($command);

        $this->assertSame($expression, $this->inUtc($event));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function scheduled(): array
    {
        return [
            // 04:00 São Paulo — unattended hours, and a full working day of
            // notice before anybody needs to redo Embedded Signup.
            'whatsapp:check-tokens' => ['whatsapp:check-tokens', '0 7 * * *'],

            // 07:00 São Paulo, before the selling day starts. The only moment a
            // list of things to do is actionable rather than a reproach — and an
            // hour earlier than it used to be, since it stopped being "these
            // customers are cold" and became "this is what today asks of you".
            'assistant:daily-digest' => ['assistant:daily-digest', '0 10 * * *'],

            // Monday 07:00 São Paulo, half an hour ahead of the duplicate canary
            // below: on a week when both speak, the summary should arrive first
            // and the exception report land as the detail behind it.
            // 09:00 in São Paulo, two hours after the digest so the two are not
            // one indistinguishable burst — and this one wants an answer back.
            'deals:ask-closings' => ['deals:ask-closings', '0 12 * * *'],

            'akop:weekly-digest' => ['akop:weekly-digest', '0 10 * * 1'],

            // Monday 07:30 São Paulo, so a finding lands at the start of a week
            // somebody can act in.
            'akop:phone-duplicates' => ['akop:phone-duplicates --mail', '30 10 * * 1'],

            // Monday 08:00 São Paulo, the last of the three Monday entries: it
            // asks a question rather than reporting a failure, so it lands
            // after both the summary and the canary.
            'assistant:duplicate-report' => ['assistant:duplicate-report', '0 11 * * 1'],

            // Monday 08:30 São Paulo, after the other Monday reports: it asks
            // somebody to read a diff, which waits better than the rest.
            'akop:protocol-upstream' => ['akop:protocol-upstream --mail', '30 11 * * 1'],

            // 03:00 São Paulo, every day: the rebuild of the conversation
            // reads is many model calls, so it takes the quietest hour. Daily
            // rather than weekly so "a week at most" holds at the clock's edge.
            'assistant:rebuild-conversation-reads' => ['assistant:rebuild-conversation-reads', '0 6 * * *'],

            // 03:00 São Paulo, in the same unattended stretch as the audit-log
            // purge below rather than spread across the night.
            'queue:prune-failed' => ['queue:prune-failed', '0 6 * * *'],

            // 03:30 São Paulo. It is the one entry that deletes, so it runs when
            // nobody is inside a support visit.
            'superadmin:prune-audit-log' => ['superadmin:prune-audit-log', '30 6 * * *'],
        ];
    }

    /**
     * The pulse is the exception that proves the rule above: it has no hour to
     * protect, only a cadence. A pulse written less often than every minute
     * would widen the window in which a stopped scheduler still looks alive.
     */
    public function test_the_pulse_beats_every_minute(): void
    {
        $pulse = collect(app(Schedule::class)->events())
            ->first(fn (Event $event) => $event->description === 'scheduler-pulse');

        $this->assertNotNull($pulse, 'The scheduler pulse is not registered.');
        $this->assertSame('* * * * *', $pulse->expression);
    }

    /**
     * The third cadence entry, and the one that is half of a single number.
     *
     * How long a customer's commitment waits before it reaches the agenda is
     * `RecordPendingRequests::QUIET_MINUTES` **plus** this interval, and the two
     * are set together or not at all. They were 45 and 30, which meant "pode ser a
     * visita na quinta às 10" surfaced somewhere between three quarters
     * of an hour and an hour and a quarter later — long enough to read as
     * nothing having happened. Both are ten now.
     *
     * The pair is asserted together rather than separately because a drift is
     * silent in both directions: a sweep faster than the quiet window keeps
     * selecting conversations that have not settled and paying a model to be
     * told so, and a sweep slower than it adds dead time to every capture.
     */
    public function test_the_conversation_read_sweep_runs_every_hour(): void
    {
        $this->assertSame('0 * * * *', $this->event('assistant:sweep-conversation-reads')->expression);
    }

    public function test_the_pending_request_sweep_matches_the_quiet_window(): void
    {
        $this->assertSame('*/10 * * * *', $this->event('assistant:scan-pending-requests')->expression);
        $this->assertSame(10, RecordPendingRequests::QUIET_MINUTES);
    }

    private function event(string $command): Event
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event) => str_contains($event->command ?? '', "artisan' {$command}"));

        $this->assertNotNull($event, "The schedule has no entry for {$command}.");

        return $event;
    }

    /**
     * Normalises an entry to the expression it would have in UTC, so that where
     * a command runs is compared rather than how its timezone happens to be
     * spelled.
     */
    private function inUtc(Event $event): string
    {
        $timezone = $event->timezone ?? config('app.timezone');

        [$minute, $hour, $day, $month, $weekday] = explode(' ', $event->expression);

        $utc = Carbon::createFromTime((int) $hour, (int) $minute, 0, $timezone)->utc();

        return "{$minute} {$utc->hour} {$day} {$month} {$weekday}";
    }
}
