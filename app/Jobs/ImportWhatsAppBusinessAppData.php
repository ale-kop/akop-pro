<?php

namespace App\Jobs;

use App\Actions\WhatsApp\SyncSmbAppData;
use App\Models\WhatsappAccount;
use App\Support\Tenancy;
use App\Support\WithoutTenant;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Triggers importing the phone's data right after a Coexistence onboarding.
 *
 * It takes scalars, not models: `SerializesModels` would reload the account on
 * deserialization, and that happens in the worker, outside any tenant — RLS
 * would return zero rows and the job would fail with no explanation. The tenant
 * is set up in here, as in ProcessWhatsAppWebhook.
 */
class ImportWhatsAppBusinessAppData implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    // With retryUntil set, the worker uses the time window as the ceiling. This
    // counter is what actually cuts off repeated Graph API failures.
    public int $maxExceptions = 5;

    /**
     * `$importHistory` arrives already resolved from whoever dispatches, and is
     * deliberately not read in here: what counts is the decision in force at the
     * moment the number was connected. Reading the column at execution time would
     * mean that changing the choice in `/organization` before the queue drained
     * would silently change what happens to that onboarding — in both
     * directions.
     */
    public function __construct(
        public readonly int $organizationId,
        public readonly string $wabaId,
        public readonly string $phoneNumberId,
        public readonly bool $importHistory,
    ) {}

    /**
     * Spaced out enough to ride through a Graph API wobble, and short enough to
     * fit several attempts inside the window.
     */
    public function backoff(): array
    {
        return [30, 120, 300, 900];
    }

    /**
     * Meta gives 24h from the onboarding. After that the request is refused and
     * insisting only fills the queue with useless attempts — the way out becomes
     * disconnecting and reconnecting the customer, which is a human decision.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(23);
    }

    public function handle(SyncSmbAppData $sync): void
    {
        Tenancy::runFor($this->organizationId, function () use ($sync) {
            $account = WhatsappAccount::firstWhere('waba_id', $this->wabaId);

            if (! $account) {
                // Disconnected between the onboarding and the queue processing.
                return;
            }

            $sync->handle($account, $this->phoneNumberId, $this->importHistory);
        });
    }

    /**
     * Failing here degrades nothing visible — the number stays connected and new
     * messages keep arriving. What is silently lost is everything that existed
     * before, and the window does not reopen. Hence `critical`.
     */
    #[WithoutTenant('Writes nothing — the organization is named in the log line rather than entered.')]
    public function failed(?Throwable $exception): void
    {
        Log::critical('WhatsApp Data Import has failed in the 24h window.', [
            'organization_id' => $this->organizationId,
            'waba_id' => $this->wabaId,
            'phone_number_id' => $this->phoneNumberId,
            'exception' => $exception?->getMessage(),
        ]);
    }
}
