<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Superadmin
    |--------------------------------------------------------------------------
    |
    | The support role: an AKOP Pro employee who can enter a customer's
    | organization to see what they are seeing. Two conditions, and both have
    | to hold (see User::isSuperadmin()).
    |
    | The flag on `users.is_superadmin` is the identity — set outside HTTP, by
    | `php artisan akop:superadmin`, and absent from $fillable.
    |
    | This list is the second condition, never the first. It cannot be, because
    | a user changes their own e-mail with no verification anywhere: reading the
    | role off the address would let a salesperson grant it to themselves. What
    | it buys is that a flag set on the wrong row, or left behind on somebody
    | who has since left and kept their account, stops working the moment the
    | address stops being ours.
    |
    | Left empty, nobody is a superadmin — the safe direction to fail.
    |
    */

    'superadmin_domains' => array_filter(array_map(
        'trim',
        explode(',', (string) env('SUPERADMIN_DOMAINS', '')),
    )),

    /*
    |--------------------------------------------------------------------------
    | Support record retention
    |--------------------------------------------------------------------------
    |
    | How long `superadmin_audit_log` keeps a visit. The table is append-only
    | and grows with every support visit, so without a stated window it grows
    | forever — slowly, but with nobody ever deciding that it should.
    |
    | Not an env var, and for the same reason the prices below are not: how long
    | AKOP Pro keeps its own record of entering a customer's data is a fact about
    | the company, not a knob to turn per environment. Staging forgetting sooner
    | than production would make a rehearsal of the purge prove nothing.
    |
    | `retention_floor_months` is a guard on the number above it, not a second
    | policy. A typo of 2 where 24 was meant erases the record and reads exactly
    | like a quiet quarter — so `superadmin:prune-audit-log` refuses to run below
    | the floor instead of obeying. Six months is the Marco Civil da Internet
    | (art. 15) minimum for application access logs, which is the nearest thing
    | to a legal floor this record has.
    |
    | Whatever this says, `/superadmin/registro` states it on screen. A purged
    | period is otherwise indistinguishable from a period nobody visited, and
    | the totals shrink with nothing to explain why.
    |
    */

    'audit_retention_months' => 24,

    'audit_retention_floor_months' => 6,

    /*
    |--------------------------------------------------------------------------
    | Operations address
    |--------------------------------------------------------------------------
    |
    | Where AKOP Pro's own integrity checks and the two stall alarms write when
    | they have something to report. The condition that matters is that no
    | *organization* can receive it: `akop:phone-duplicates --mail` is the
    | company noticing that its own data drifted, and a stalled queue is the
    | company's own machinery — neither is anybody else's business to read.
    |
    | AKOP's shared inbox satisfies that and is what production points at, the
    | same address the site's contact form reaches. What sharing it costs is
    | attention rather than confidentiality: an alert arrives next to routine
    | mail, which is the known road to becoming mail that gets filtered. A
    | dedicated alias is a one-variable change the day that starts mattering.
    |
    | An env var, unlike the retention window and the prices above, because this
    | one *is* a real difference between environments. Staging writing to the
    | address a person actually reads would train precisely the reflex the
    | weekly canary exists to avoid — the mail arrives, means nothing, and gets
    | filtered.
    |
    | Falls back to MAIL_FROM_ADDRESS so a deploy that never set it still has
    | somewhere to write. Left empty, `--mail` **fails out loud** rather than
    | queueing nothing: an empty inbox is also what "no duplicates" looks like,
    | so a check that silently cannot report is worse than no check at all.
    |
    */

    'ops_email' => env('AKOP_OPS_EMAIL', env('MAIL_FROM_ADDRESS')),

    /*
    |--------------------------------------------------------------------------
    | Scheduler watch
    |--------------------------------------------------------------------------
    |
    | Every other check in this application runs *on* the schedule, which means
    | none of them can report the schedule itself stopping — and the checks that
    | only speak up when they find something make that invisible by design.
    | `SchedulerPulse` closes it by pairing two independent clocks: cron writes
    | a pulse every minute, and ordinary web traffic reads it.
    |
    | `stale_after_minutes` is thirty against a pulse written every sixty
    | seconds. Not tight, on purpose: a deploy, a slow queue drain or a minute
    | cron simply missed under load are all normal, and a watcher that cries at
    | the first missed beat gets muted long before the real outage. Thirty
    | missed beats in a row is not a hiccup.
    |
    | `realert_after_hours` bounds the noise from the other side. The trigger is
    | every web request, so without it a stopped scheduler would send one
    | message per page view. It is also cleared the moment a pulse returns, so
    | the next outage is not swallowed by this one's throttle.
    |
    | Off in local and testing, where there is no cron to watch and the alarm
    | would be the only thing this ever sent.
    |
    */

    'scheduler' => [

        'watch' => env('SCHEDULER_WATCH', ! in_array(env('APP_ENV'), ['local', 'testing'], true)),

        'stale_after_minutes' => 30,

        'realert_after_hours' => 24,
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue watch
    |--------------------------------------------------------------------------
    |
    | The same alarm as the scheduler's, pointed at the other background
    | process — and needed for the same reason, which is worth restating
    | because the two look like one concern and fail apart. A job that *throws*
    | reaches the log; a worker that is not running throws nothing at all, so
    | the log stays as empty as it does on a good day.
    |
    | What makes this one worse than a stopped cron is that the customer sees it
    | and still nobody is told: a conversation read stays `pending` forever, and the
    | screen goes on polling a job that no process will ever pick up.
    |
    | `stale_after_minutes` is fifteen against a beat the worker writes on every
    | pass of its loop — once every `--sleep` seconds when the queue is empty,
    | which is three. Fifteen minutes is three hundred missed beats, and it is
    | not tighter for one reason: a deploy. `php artisan down` stops the beat
    | (Laravel skips the loop event entirely while in maintenance) and the
    | window has to outlast a composer install plus an asset build. Nothing is
    | reported during that window either — a request in maintenance never
    | reaches the middleware — so the generosity costs no coverage.
    |
    | `failed_retention_days` bounds `failed_jobs`, which nothing pruned until
    | it was noticed: the table is append-only in practice and grew with every
    | exhausted job. Thirty days is longer than anybody takes to notice a
    | failure worth retrying and short enough that the table stays readable.
    | Not an env var, for the same reason as the audit window above: how long
    | AKOP Pro keeps a failed payload is one decision, and staging forgetting
    | sooner would make a rehearsal of the purge prove nothing.
    |
    */

    'queue' => [

        'watch' => env('QUEUE_WATCH', ! in_array(env('APP_ENV'), ['local', 'testing'], true)),

        'stale_after_minutes' => 15,

        'realert_after_hours' => 24,

        'failed_retention_days' => 30,

    ],

    /*
    |--------------------------------------------------------------------------
    | WhatsApp sign-up
    |--------------------------------------------------------------------------
    |
    | Signing up by messaging AKOP Pro's own number, rather than by filling in a
    | form. What needs a knob here is not the script — that is code — but the
    | one rule it bends.
    |
    | `RecordAssistantEvent` answers an unrecognized number with silence, on the
    | reasoning that an auto-responder is a spam amplifier carrying our name and
    | our quality rating. Sign-up cannot be entirely silent, so it splits the
    | difference: a message carrying the `ENTRAR` keyword is entitled to an
    | answer — the keyword arrives prefilled from a `wa.me` link, so the person
    | still sends it themselves — and anything else gets at most one short hint
    | telling them how to start.
    |
    | `cold_reply` is that hint, and it is the part worth being able to switch
    | off from the environment without a deploy: it is the only outbound message
    | in the application that goes to somebody who has never identified
    | themselves. If the quality rating ever moves, this is the first thing to
    | turn off.
    |
    | The two caps bound it from both ends. Per number, one hint a day makes a
    | single handset useless as an amplifier. `cold_reply_daily_cap` bounds the
    | other direction — many handsets at once — and is deliberately low: it is
    | not a capacity limit but a tripwire, because the number of strangers who
    | independently text a Brazilian sales tool in one day is small, and a day
    | that exceeds it is a day somebody is doing something on purpose.
    |
    | Off in testing, where the cap would otherwise make one test's hint the
    | reason the next test's is missing.
    |
    */

    'onboarding' => [

        'cold_reply' => env('ONBOARDING_COLD_REPLY', env('APP_ENV') !== 'testing'),

        'cold_reply_daily_cap' => env('ONBOARDING_COLD_REPLY_DAILY_CAP', 200),
    ],

    /*
    |--------------------------------------------------------------------------
    | Usage pricing
    |--------------------------------------------------------------------------
    |
    | USD per million tokens, copied verbatim from each provider's pricing page
    | so that keeping it current is a diff against a published table rather than
    | an arithmetic exercise:
    |
    |   https://platform.claude.com/docs/en/about-claude/pricing
    |   https://developers.openai.com/api/docs/models/gpt-4o-transcribe
    |
    | Two providers rather than one because transcription cannot use Claude —
    | no Claude model accepts audio — and a second table for a single row would
    | be a second place to forget.
    |
    | Not env vars. A price is a fact about the world that has to be reviewed
    | against a source, not tuned per environment — and staging billing itself
    | differently from production would make the numbers incomparable.
    |
    | `version` is stamped on every row priced by this table. Bump it whenever
    | a number below changes: it is what lets a past month be read back at the
    | rate it was actually charged, instead of being silently restated by
    | today's table. Rows priced by an older version keep their own figure.
    |
    | Last verified 2026-08-21 for OpenAI and 2026-11-06 for Anthropic, against
    | the pages above. Two things it settled
    | that a stale table got wrong: the $2/$10 for Claude Sonnet 5 announced as
    | introductory is now the standard price (the increase to $3/$15 planned
    | for 2026-09-01 was cancelled), and the cache columns are absolute prices
    | rather than multipliers applied to the base.
    |
    */

    'ai' => [

        /*
         * Whether the conversation read's narrative (`summary`) enters the
         * prompts that advise about a customer — the recommendation and the
         * assistant's answers — beside the tone and the topics it always
         * carried. Off until the gate in docs-and-specs/customer-ficha-phase-2.md
         * (step 2) passes: a blind comparison on a sales corpus, scored by the
         * owner, through `akop:compare-narrative`. Nothing else reads it.
         */
        'narrative_in_prompts' => (bool) env('AI_NARRATIVE_IN_PROMPTS', false),

    ],

    'usage' => [

        'version' => '2026-11-06',

        /*
         * US$ per organization per month: past this, on the organization's real
         * conversation-read spend, `assistant:sweep-conversation-reads` starts
         * nothing more for it. A safety valve set by the owner on 2026-11-09,
         * against US$ 0.94 spent on reads in the previous 30 days across the
         * whole product. Reads started by a real message are not capped.
         */
        'conversation_sweep_ceiling_usd' => 5.0,

        /*
         * Per model, USD per million tokens. `cache_write_5m` / `cache_write_1h`
         * / `cache_read` are the prompt-caching rates; the app does not use
         * caching today, so those columns arrive as zero tokens — they are
         * listed because the day caching is turned on, the cached prefix costs
         * a tenth of the base and a meter that ignored the split would report
         * roughly ten times the real cost of it.
         *
         * A model missing from this table is not free: `AiPricing` records the
         * tokens with a null cost, which a report shows as unpriced.
         */
        'ai_prices' => [
            'claude-sonnet-5-5' => [
                'input' => 2.00,
                'output' => 10.00,
                'cache_write_5m' => 2.50,
                'cache_write_1h' => 4.00,
                'cache_read' => 0.10,
            ],
            'claude-sonnet-5' => [
                'input' => 2.00,
                'output' => 10.00,
                'cache_write_5m' => 2.50,
                'cache_write_1h' => 4.00,
                'cache_read' => 0.20,
            ],
            'claude-opus-5' => [
                'input' => 5.00,
                'output' => 25.00,
                'cache_write_5m' => 6.25,
                'cache_write_1h' => 10.00,
                'cache_read' => 0.50,
            ],
            'claude-haiku-4-5' => [
                'input' => 1.00,
                'output' => 5.00,
                'cache_write_5m' => 1.25,
                'cache_write_1h' => 2.00,
                'cache_read' => 0.10,
            ],

            /*
             * The ≤ 100K card. Haiku 5.5 is priced by prompt length, and a
             * prompt over 100,000 tokens (cached ones included) pays 5x, at
             * $0.50 / $2.50. `AiPricing` keeps one card per model, so above
             * `max_prompt_tokens` it records the call as unpriced instead of
             * at a fifth of what it cost. Our prompts are a few thousand
             * tokens; reaching the limit is a prompt that stopped being
             * bounded, and that is worth seeing as a gap in the report.
             */
            'claude-haiku-5-5' => [
                'input' => 0.10,
                'output' => 0.50,
                'cache_write_5m' => 0.125,
                'cache_write_1h' => 0.20,
                'cache_read' => 0.01,
                'max_prompt_tokens' => 100_000,
            ],

            /*
             * The one non-Anthropic row, and the one whose unit is worth
             * stating: `input` is per million **audio** tokens, not text.
             * Transcription is the single AI step that cannot use Claude — no
             * Claude model takes audio — so it runs on OpenAI, and its usage
             * arrives in the same `promptTokens`/`completionTokens` shape as
             * everything else, which is what lets one table price both.
             *
             * Verified 2026-08-21 against
             * <https://developers.openai.com/api/docs/models/gpt-4o-transcribe>,
             * which lists these two figures under "Audio tokens".
             *
             * It sat deliberately unpriced until then, on the reading that
             * OpenAI billed transcription by duration rather than by token. What
             * settled it was arithmetic on three real events from production:
             * priced at these rates they come to $0.0037, $0.0065 and $0.0010,
             * which converted back through OpenAI's own "$0.006 / minute"
             * estimate imply 37, 65 and 10 seconds of audio — ordinary WhatsApp
             * voice notes. Text tokens would have implied absurd durations. The
             * two methods agreeing is what makes the unit safe to commit to:
             * whichever way OpenAI actually bills, the figure is the same.
             */
            'gpt-4o-transcribe' => [
                'input' => 2.50,
                'output' => 10.00,
            ],
        ],

        /*
         * Reais per *delivered* WhatsApp message, at Brazil's rate.
         *
         * **In BRL, unlike the AI table above, and that is the point.** Meta has
         * invoiced a Brazilian WABA in reais since 2026-07-01, so the price is
         * written in the currency it is charged in and every row it prices says
         * so (`usage_events.currency`). Converting from dollars would have put
         * an exchange rate nobody chose into every figure.
         *
         * One country and not a table of them, because the product is
         * Brazil-only: every recipient is a Brazilian salesperson or their
         * Brazilian customer.
         *
         * Meta bills per message since 2025-07-01 (conversation-based pricing
         * is gone) and the rate is decided by the recipient's country and the
         * message category. Rate cards move roughly quarterly, published as
         * CSV rather than as a page, so these carry a date like the AI table
         * above and are reviewed the same way:
         *
         *   https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing
         *   https://whatsappbusiness.com/pt-br/products/platform-pricing/  (interactive rate card)
         *
         * **Source: the owner, 2026-10-23** — R$ 0.035 per message sent after
         * the first 1,000 of the month. The rate card itself was not consulted,
         * so verify against it before trusting a change here. `authentication`
         * is deliberately absent — see App\Enums\WhatsAppCategory.
         */
        'whatsapp_currency' => 'BRL',

        'whatsapp_prices' => [

            // Nothing in the app sends one today, and its price in reais has not
            // been confirmed. Absent on purpose: a marketing send that ever
            // happened would be recorded *unpriced* and show up as such in the
            // console, instead of being priced by a dollar figure in a reais
            // table. Marketing is the one category that could move a bill —
            // add it here, from the rate card, the day a campaign feature
            // exists.

            // Every notice the assistant sends (`InstallAssistantTemplates`
            // creates them all as UTILITY). Always charged: the allowance
            // below is for service messages only.
            'utility' => 0.0350,

            /*
             * Charged since 2026-10-01, at the market's utility rate — Meta's
             * own words are "rates for service messages are the same as the
             * rates for utility and authentication messages". Free-form replies
             * were free from 2024-11-01 until then, which is why this read
             * 0.0000 and why the rows written before the switch keep their zero
             * under the previous `usage.version`.
             *
             * Subject to the monthly allowance below, applied by
             * `App\Support\Usage\ServiceAllowance` when the row is written.
             */
            'service' => 0.0350,
        ],

        /*
         * Service messages that cost nothing per business phone number per
         * month; the 1,001st is the first one charged. Counted per *number*
         * and not per organization or per message category — AKOP Pro's own
         * number serves every organization at once — in
         * `whatsapp_service_counters`, which sits outside RLS for that reason.
         *
         * Applied to service messages only. Whether utility messages share the
         * same 1,000 is not known; treating them as always charged overstates
         * rather than under-reports, which is the safe direction for a meter.
         * The counter starts at zero the day it shipped, so October is
         * over-granted by whatever was sent before that.
         */
        'whatsapp_free_service_messages' => 1000,
    ],

    /*
    |--------------------------------------------------------------------------
    | The direct connection — the linked-device channel
    |--------------------------------------------------------------------------
    |
    | The sidecar in direct-connection/, reached on a loopback port with every
    | request HMAC-signed under `control_key`, which the sidecar holds in
    | /opt/akop-direct/control.key (direct-connection/README.md,
    | decision B). Laravel calls it; it never calls Laravel.
    |
    | Off unless enabled, and in phase 1 limited to the user ids listed: a
    | design still being measured is not something a seller can pair a phone
    | into (decision D). Empty list, nobody — the safe direction to fail.
    |
    */

    'direct' => [
        'enabled' => (bool) env('AKOP_DIRECT_ENABLED', false),
        'control_url' => env('AKOP_DIRECT_CONTROL_URL', 'http://127.0.0.1:18450'),
        'control_key' => env('AKOP_DIRECT_CONTROL_KEY'),

        // `LinkedDevicePulse`: beaten by `direct:drain` on every pass the
        // sidecar answers, so one silence covers both processes. Watched only
        // where the channel is on, and never in local or testing.
        'watch' => env('AKOP_DIRECT_WATCH', ! in_array(env('APP_ENV'), ['local', 'testing'], true)),
        'stale_after_minutes' => 5,
        'realert_after_hours' => 24,
        'drain_every_seconds' => 10,

        // `akop:protocol-upstream`: the reference project our client was read
        // from, the commit it was read at, and the paths whose changes mean
        // something in *our* client needs re-checking (direct-connection/README.md,
        // "Watching upstream, and the canary"). Moving `pinned` is the act of having read the diff.
        'upstream' => [
            'repo' => 'WhiskeySockets/Baileys',
            'branch' => 'master',
            'pinned' => '5224ba5',
            // The reference is a monorepo: the socket in packages/baileys, the
            // protobufs and the binary dictionary in packages/proto, the Signal
            // session in packages/libsignal, and the Noise session and binary
            // codec in the Rust core.
            'paths' => [
                'packages/baileys/src/Socket/socket.ts',
                'packages/baileys/src/Socket/messages-recv.ts',
                'packages/baileys/src/Socket/messages-send.ts',
                'packages/baileys/src/Socket/chats.ts',
                'packages/baileys/src/Utils/decode-wa-message.ts',
                'packages/baileys/src/Utils/process-message.ts',
                'packages/baileys/src/Utils/messages-media.ts',
                'packages/baileys/src/Utils/history.ts',
                'packages/baileys/src/Utils/validate-connection.ts',
                'packages/baileys/src/Utils/noise-handler.ts',
                'packages/baileys/src/Utils/auth-utils.ts',
                'packages/baileys/src/Utils/generics.ts',
                'packages/baileys/src/Utils/stanza-ack.ts',
                'packages/baileys/src/Utils/companion-reg-client-utils.ts',
                'packages/baileys/src/Types/index.ts',
                'packages/baileys/src/Signal/',
                'packages/baileys/src/Defaults/',
                'packages/baileys/src/WABinary/',
                'packages/proto/WAProto.proto',
                'packages/proto/data/binary.json',
                'packages/libsignal/src/',
                'packages/core/src/noise_session.rs',
                'packages/core/src/binary.rs',
            ],
        ],
    ],

];
