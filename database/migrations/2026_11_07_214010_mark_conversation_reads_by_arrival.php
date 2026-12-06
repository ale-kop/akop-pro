<?php

use App\Jobs\AnalyzeConversationHistory;
use App\Models\ConversationInsight;
use App\Models\Customer;
use App\Support\Tenancy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Gives every customer's latest conversation read the arrival mark
     * (`covered_through_id`, see `ConversationInsightService::unread()`), and
     * queues a read for the customers whose messages arrived after their read
     * but dated before it — the ones the date mark would never have read: 46
     * messages of 3 customers on 2026-11-07.
     *
     * The mark is what the read could have seen: the highest id among the
     * customer's messages dated within the read **and** written before it
     * finished. A message written later, whatever its date, is above it.
     *
     * A migration, for the reason AGENTS.md gives: it touches every tenant
     * once and leaves nothing behind to run twice. It writes the mark without
     * touching `updated_at`, which the panel reads as when the summary was
     * made. The reads it queues are ordinary ones (`queueFor()`, with its own
     * threshold and debounce), paid like any other.
     */
    public function up(): void
    {
        $marked = 0;
        $queued = 0;

        foreach (DB::select('SELECT id FROM akop_organizations()') as $organization) {
            Tenancy::runFor((int) $organization->id, function () use (&$marked, &$queued) {
                $latest = ConversationInsight::query()
                    ->whereNotNull('content')
                    ->orderBy('customer_id')
                    ->orderByDesc('created_at')
                    ->get()
                    ->unique('customer_id');

                foreach ($latest as $insight) {
                    $content = $insight->content;

                    if (isset($content['covered_through_id']) || blank($content['covered_until'] ?? null)) {
                        continue;
                    }

                    $content['covered_through_id'] = (int) DB::table('interactions')
                        ->where('customer_id', $insight->customer_id)
                        ->where('occurred_at', '<=', $content['covered_until'])
                        ->where('created_at', '<=', $insight->updated_at)
                        ->max('id');

                    $insight->timestamps = false;
                    $insight->forceFill(['content' => $content])->save();
                    $marked++;

                    $late = DB::table('interactions')
                        ->where('customer_id', $insight->customer_id)
                        ->where('id', '>', $content['covered_through_id'])
                        ->where('occurred_at', '<=', $content['covered_until'])
                        ->exists();

                    $customer = $late ? Customer::find($insight->customer_id) : null;

                    if ($customer) {
                        AnalyzeConversationHistory::queueFor($customer);
                        $queued++;
                    }
                }
            });
        }

        Log::info('Conversation reads marked by arrival.', ['marked' => $marked, 'queued_for_late_messages' => $queued]);
    }
};
