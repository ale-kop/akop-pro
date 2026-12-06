<?php

namespace App\Console\Commands;

use App\Models\UsageEvent;
use App\Support\Tenancy;
use App\Support\Usage\AiPricing;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Responses\Data\TextUsage;

/**
 * Puts a price on calls that were recorded without one.
 *
 * `usage_events.units` exists for exactly this — `AiPricing::units()` says so:
 * "tokens are the measurement and the price is only an interpretation of it. A
 * model that gets a price later can have its history re-read from these." This
 * is that re-read, and it is the first time it has been needed.
 *
 * What needed it: the app asks for `claude-haiku-4-5` and the provider answers
 * `claude-haiku-4-5-20251001`, so the exact-match lookup missed and every call
 * on the automatic path landed unpriced. The lookup now falls back to the alias;
 * this recovers what was already written.
 *
 * **`cost_micros` is left alone wherever it is already set.** A row that has a
 * price was priced under the `price_version` it carries, and re-deriving it
 * against today's table is precisely the silent restatement of history that
 * freezing the cost at write time exists to prevent. Only nulls are touched.
 *
 * **It enters each organization, one at a time.** `usage_events` is under RLS,
 * and the first version of this command got that wrong in the exact shape
 * CLAUDE.md warns about: dropping the `organization` global scope silences the
 * *Eloquent* filter and does nothing whatsoever to the policy, so a run with no
 * tenant matched zero rows and reported "0 events priced" — which reads as
 * nothing to do. It ran clean against a database full of unpriced calls.
 *
 * The list of organizations comes from `akop_organizations()`, the SECURITY
 * DEFINER function the support console already uses: `organizations` is under
 * RLS too, so there is no tenant-less way to read it and no reason to open a
 * second door.
 */
class RepriceUsageEvents extends Command
{
    protected $signature = 'akop:reprice-usage
                            {--dry-run : Report what would be priced, writing nothing}';

    protected $description = 'Prices usage events that were recorded with no cost, from the tokens they kept';

    public function handle(): int
    {
        $priced = 0;
        $stillUnpriced = 0;

        foreach (DB::select('SELECT id FROM akop_organizations()') as $organization) {
            // `set_config` is session-scoped and does not roll back, so a tenant
            // left standing would be inherited by the next organization in the
            // loop. `runFor` is what guarantees the exit.
            // A long closure and not an arrow function: `fn ()` captures by
            // value, so the counters would be incremented on copies and the
            // command would price a whole backlog and then report zero. Which
            // is the same wrong number the RLS bug produced, from the other
            // end — and just as quiet.
            Tenancy::runFor(
                (int) $organization->id,
                function () use (&$priced, &$stillUnpriced) {
                    $this->repriceCurrentTenant($priced, $stillUnpriced);
                },
            );
        }

        $this->info($this->option('dry-run')
            ? "{$priced} evento(s) seriam precificados; {$stillUnpriced} continuam sem preço."
            : "{$priced} evento(s) precificados; {$stillUnpriced} continuam sem preço.");

        // Not a failure. A model genuinely absent from the table — the
        // transcription one, which OpenAI bills by duration rather than by
        // token — is unpriced on purpose, and `cost_micros` null means
        // "unpriced", which is not the same fact as free.
        return self::SUCCESS;
    }

    /**
     * Everything unpriced inside whichever organization is entered right now.
     */
    private function repriceCurrentTenant(int &$priced, int &$stillUnpriced): void
    {
        UsageEvent::whereNull('cost_micros')
            ->whereNotNull('units')
            ->lazyById()
            ->each(function (UsageEvent $event) use (&$priced, &$stillUnpriced) {
                $cost = AiPricing::costMicros($event->model, $this->usage($event));

                if ($cost === null) {
                    $stillUnpriced++;

                    return;
                }

                if (! $this->option('dry-run')) {
                    $event->forceFill(['cost_micros' => $cost])->save();
                }

                $priced++;
            });
    }

    /**
     * The stored token counts, back in the shape the pricer reads.
     */
    private function usage(UsageEvent $event): TextUsage
    {
        $units = $event->units ?? [];

        $cacheRead = (int) ($units['cache_read_tokens'] ?? 0);
        $cacheWrite = (int) ($units['cache_write_tokens'] ?? 0);

        // `units.input_tokens` is the uncached part; the SDK's total includes
        // the cache, so it is put back together before the pricer splits it.
        return new TextUsage(
            inputTokens: (int) ($units['input_tokens'] ?? 0) + $cacheRead + $cacheWrite,
            outputTokens: (int) ($units['output_tokens'] ?? 0),
            cacheReadInputTokens: $cacheRead,
            cacheWriteInputTokens: $cacheWrite,
        );
    }
}
