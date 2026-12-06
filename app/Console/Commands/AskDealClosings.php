<?php

namespace App\Console\Commands;

use App\Actions\Deals\AskDealClosing;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Console\Command;

/**
 * The one question a pipeline cannot answer on its own.
 *
 * A negotiation is opened by somebody asking a price and is closed by nobody
 * saying anything at all — the customer buys, or stops replying. What is left
 * is a board full of deals that were live four months ago, which is exactly why
 * people stop trusting their own funnel.
 *
 * So the assistant asks, once a day at most, about the single deal that has sat
 * still the longest, and the salesperson answers with one word. Everything that
 * bounds the noise lives in {@see AskDealClosing}: the stage's own patience
 * decides which deals qualify, `closing_asked_at` keeps the same one from being
 * asked twice in a week, and the notice's throttle keeps a salesperson with a
 * dozen stale deals from being asked a dozen times.
 *
 * **It reports by exception**, like `whatsapp:check-tokens` and
 * `akop:phone-duplicates`: the line it prints is for whoever is reading the
 * scheduler's output, not a message to anybody. A quiet day prints zero and
 * sends nothing.
 */
class AskDealClosings extends Command
{
    protected $signature = 'deals:ask-closings
                            {--dry-run : Print who would be asked, without sending anything}';

    protected $description = 'Asks each salesperson whether their longest-stalled negócio has closed';

    public function handle(AskDealClosing $ask): int
    {
        $asked = 0;

        // The same shape the digest uses, and for the same three reasons.
        // `users` is outside RLS, so a cross-organization read needs only the
        // named scope dropped — never `withoutGlobalScopes()`, which would also
        // drop SoftDeletingScope and message people who have left. And
        // `lazyById` rather than a cursor, because each iteration enters and
        // leaves a tenant, which mutates connection state a held-open cursor
        // would be sitting on top of.
        $sellers = User::withoutGlobalScope('organization')
            ->whatsappVerified()
            ->where('whatsapp_notices', true)
            ->lazyById();

        foreach ($sellers as $seller) {
            // `set_config` is session-scoped and does not roll back, so a tenant
            // left standing is inherited by the next salesperson in the loop —
            // who belongs to another company. `runFor` is what guarantees the
            // exit.
            Tenancy::runFor($seller->organization_id, function () use ($ask, $seller, &$asked) {
                $deal = $this->option('dry-run')
                    ? $ask->candidateFor($seller)
                    : $ask->handle($seller);

                if ($deal) {
                    $asked++;
                    $this->line("  {$seller->name}: {$deal->title}");
                }
            });
        }

        $this->info($this->option('dry-run')
            ? "Fechamento: {$asked} pergunta(s) seriam enviadas."
            : "Fechamento: {$asked} pergunta(s) enviada(s).");

        return self::SUCCESS;
    }
}
