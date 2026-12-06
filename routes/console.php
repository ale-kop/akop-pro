<?php

use App\Support\SchedulerPulse;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The sign of life every other entry in this file depends on and none of them
// can give. A command that never starts throws nothing, so an error tracker
// does not see this either; what reads the pulse is ordinary web traffic, from
// `WatchSchedulerPulse`. Two clocks, neither one cron's alone.
//
// No `withoutOverlapping()` or `onOneServer()`: a cache write cannot overlap
// with itself in any way that matters, and restricting it to one server would
// make that server's cron the single point of failure for the alarm about cron.
Schedule::call(fn (SchedulerPulse $pulse) => $pulse->beat())
    ->everyMinute()
    ->name('scheduler-pulse');

// One sweep a day is enough: the warning is a matter of days of notice, not
// minutes.
//
// 04:00 São Paulo, written as the local time every other entry here is written
// in. It used to say `dailyAt('07:00')->timezone('UTC')`, which is the same
// instant — the pin dated from when `app.timezone` was UTC and existed only to
// hold this command's real-world firing time still while that changed. That
// job is done, and what the pin cost afterwards was ordinary confusion:
// `schedule:list` renders it as 07:00 on older Laravel and 04:00 on newer,
// which reads like a schedule that moved.
//
// The one behavioural difference is what happens if Brazil ever restores DST:
// the bare form follows Brazilian wall-clock, the pin would have drifted to
// 05:00 local. For a Brazil-only product, following the wall-clock is the
// wanted answer, not the tolerated one. `ScheduleTest` pins the instant.
Schedule::command('whatsapp:check-tokens')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->onOneServer();

// 07:00 in São Paulo. `app.timezone` is already America/Sao_Paulo, so a bare
// time is the local time and no ->timezone() call belongs on any entry in this
// file — which is true of all of them.
//
// The salesperson reads it before the day starts, which is the only moment a
// list of things to do is actionable rather than a reproach. It moved an hour
// earlier when it stopped being "these customers are cold" and became "this is
// what today asks of you": the first is something to feel bad about at eight,
// the second is something to plan the day around at seven.
Schedule::command('assistant:daily-digest')
    ->dailyAt('07:00')
    ->withoutOverlapping()
    ->onOneServer();

// The one question the pipeline cannot answer on its own: did it close?
//
// Nobody says "fechou". The customer buys, or stops replying, and the deal sits
// on the board until the board stops being worth reading. So once a day the
// assistant asks each salesperson about the single negotiation that has sat
// still the longest, and they answer with one word.
//
// 09:00 and not 07:00, deliberately. The digest already lands at seven and says
// what today asks of them; a second message in the same minute reads as a
// system with something wrong with it, and this one wants a *reply* — which
// arrives when somebody has a hand free, not while they are still reading the
// first. Everything else that bounds the noise is in `AskDealClosing`: one deal
// per person per day at most, and a week of quiet per deal either way.
Schedule::command('deals:ask-closings')
    ->dailyAt('09:00')
    ->withoutOverlapping()
    ->onOneServer();

// The other half of that digest, and the half that fills it. Every thirty
// minutes it looks for conversations that have gone quiet with the customer
// still waiting on something, and turns each one into an agenda entry — so what
// arrives at 07:00 is what yesterday actually left open.
//
// Every ten minutes and around the clock rather than in business hours: the
// sweep is three SQL conditions and finds nothing almost every time, and a
// model is only paid for when a real conversation has new inbound messages and
// has stopped moving. Restricting it to office hours would save nothing and
// would mean Monday morning arriving with the whole weekend unread.
//
// Ten and not thirty because this interval is the *second* half of how long a
// commitment waits — `RecordPendingRequests::QUIET_MINUTES` is the first, and
// the two add up. At 45 + 30 a customer naming a call on Friday waited up to an
// hour and a quarter for it to reach the agenda, which is long enough to read
// as nothing having happened at all. Move one and you must move the other;
// `ScheduleTest` refuses the pair drifting apart.
//
// `withoutOverlapping()` matters more here than elsewhere: a run that outlives
// its interval, overlapped, would select the same candidates a second time —
// the watermark only moves once the job has actually read them.
Schedule::command('assistant:scan-pending-requests')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// The rest of a conversation read's triggers are messages, so a conversation
// that stops short of a read is never read. See the command's own docblock.
Schedule::command('assistant:sweep-conversation-reads')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

// The rolling read keeps its own previous summary, so a wrong sentence nobody
// corrected stays. Every customer that moved is read from scratch at least
// once a week instead (README.md, "One section about the customer").
// Daily, so the week holds at the clock's edge and a failed rebuild is tried
// the next day; 03:00, the quietest hour, since a rebuild is many chunks and
// its continuations queue behind whatever else is waiting.
Schedule::command('assistant:rebuild-conversation-reads')
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->onOneServer();

// The operations digest, and the one entry here that writes whether or not it
// found anything. Every other scheduled check reports by exception on purpose —
// the reasoning, and what this exception costs, is on `App\Mail\WeeklyDigest`.
//
// Monday 07:00, half an hour ahead of the duplicate canary below so that on a
// week when both have something to say, the summary arrives first and the
// exception report lands as the detail behind a line the reader has already
// seen.
Schedule::command('akop:weekly-digest')
    ->weeklyOn(1, '07:00')
    ->withoutOverlapping()
    ->onOneServer();

// The standing check on "one phone line, one customer record". Weekly and not
// daily because nothing here moves day to day: the unique index refuses a
// same-spelling pair outright, and the split-spelling case can only appear if
// somebody writes a path that skips the variant-aware lookup — which arrives
// with a deploy, not overnight. A daily run would ask a question whose answer
// changed once, and would be read as often as a daily "0".
//
// `--mail` writes only when a list has rows (see the command). Monday morning
// so that a finding lands at the start of a week somebody can act in, rather
// than on a Friday evening where it waits three days to be seen anyway.
Schedule::command('akop:phone-duplicates --mail')
    ->weeklyOn(1, '07:30')
    ->withoutOverlapping()
    ->onOneServer();

// The week's readings the scan believed it had seen before, asked about rather
// than acted on. `RecordPendingRequests` writes every reading and flags the ones
// that look like repeats — the flag keeps them off the digest and the calendar,
// and this is what tells somebody the question is waiting.
//
// Weekly and by exception, like the canary above and for the same reason: most
// weeks there is nothing, and a Monday "0 repetições" would teach its reader to
// filter the one that says 3. 08:00 rather than 07:00, because it is the least
// urgent of the three Monday entries and belongs after both.
Schedule::command('assistant:duplicate-report')
    ->weeklyOn(1, '08:00')
    ->withoutOverlapping()
    ->onOneServer();

// What changed in the reference project the direct connection's client was read from
// (`akop:protocol-upstream`). Weekly and by exception like the two above, and
// after them: it asks somebody to read a diff, the least urgent of the four.
Schedule::command('akop:protocol-upstream --mail')
    ->weeklyOn(1, '08:30')
    ->withoutOverlapping()
    ->onOneServer();

// `failed_jobs` had nothing pruning it, so it only ever grew — every exhausted
// job since the first deploy, payload included. A queue table nobody empties is
// the quiet kind of growth: it never breaks anything, it just makes
// `queue:failed` unreadable exactly when somebody finally needs to read it.
//
// The window is `akop.queue.failed_retention_days`, in hours because that is
// the unit the command takes. Long enough that a failure worth retrying is
// still there when it is noticed, short enough that the table stays a working
// surface rather than an archive.
//
// 03:00, ahead of the audit-log purge at 03:30 — the two deletes run in the
// same unattended stretch instead of being spread across the night. No
// `queue:prune-batches` alongside it: this application dispatches no batches,
// and an entry that prunes a table nothing writes is a line the next reader has
// to check before they can ignore it.
Schedule::command('queue:prune-failed', ['--hours' => config('akop.queue.failed_retention_days') * 24])
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->onOneServer();

// Retention on AKOP Pro's own support record. Daily rather than monthly so the
// window is a window and not a sawtooth: run once a month, a visit outlives the
// stated retention by up to thirty days and the date on `/superadmin/registro`
// stops being true for most of the month.
//
// 03:30 because it is the one thing here that deletes: nobody is inside a
// support visit at that hour, so the rows it forgets are not rows somebody is
// reading. Bare local time, like every other entry here.
Schedule::command('superadmin:prune-audit-log')
    ->dailyAt('03:30')
    ->withoutOverlapping()
    ->onOneServer();
