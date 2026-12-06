<?php

namespace App\Jobs;

use App\Actions\Assistant\Commands\NextStepCommand;
use App\Actions\Assistant\SendAssistantReply;
use App\Enums\AssistantIntent;
use App\Models\Customer;
use App\Models\User;
use App\Services\Customers\RecommendationService;
use App\Support\Assistant\Draft;
use App\Support\Tenancy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * The second half of the answer to "what do I do about this person?".
 *
 * Reading a customer is the dossier — which may spend 90 seconds bringing the
 * conversation summary up to date — plus the recommendation's own 45.
 * `HandleAssistantCommand` allows 60 for a whole reply, so the reading cannot
 * happen where the question is answered. The salesperson is told it is being
 * read; this delivers what was promised.
 *
 * It does not just send its text and stop: the reply ends by offering to put
 * the advice on the agenda, and an offer is not a sentence — it is a `pending`
 * draft parked on the outbound message, which is what a later "sim" is read
 * against. Sending the text without it produces a
 * reply that asks a question nothing can answer: the salesperson says yes,
 * `lastPendingWriteFor()` finds nothing, and the yes falls through to the help
 * menu with nothing raised anywhere. {@see Draft::toOffer()}
 */
class DeliverNextStep implements ShouldQueue
{
    use Queueable;

    /**
     * Sized for what it actually does, not for what it sends.
     *
     * The dossier's conversation re-read is a 90-second prompt and the reading
     * itself allows 45, so the worst case is well past the 30 seconds a
     * delivery job normally needs. It is the slowest job on `default`, and
     * stays under both `retry_after` (300) and the `default` lane's
     * `stopwaitsecs` (260) — so it needs no change to
     * `config/queue.php` or to the supervisor config, and a deploy cannot
     * SIGKILL it mid-read.
     */
    public int $timeout = 220;

    public int $tries = 2;

    public function backoff(): array
    {
        return [20, 60];
    }

    public function __construct(
        public readonly int $organizationId,
        public readonly int $userId,
        public readonly int $customerId,
    ) {}

    public function handle(
        NextStepCommand $command,
        RecommendationService $recommendations,
        SendAssistantReply $replier,
    ): void {
        Tenancy::runFor(
            $this->organizationId,
            fn () => $this->run($command, $recommendations, $replier),
        );
    }

    private function run(
        NextStepCommand $command,
        RecommendationService $recommendations,
        SendAssistantReply $replier,
    ): void {
        $seller = User::find($this->userId);
        $customer = Customer::with('agendaEntries')->find($this->customerId);

        // Either could have been deleted in the minute this took. There is
        // nobody to tell and nothing to say.
        if (! $seller || ! $customer) {
            return;
        }

        // `for()` and not `cached()`: computing is this job's whole purpose,
        // and it has the timeout for it. `refresh` stays at its default, so the
        // conversation summary is brought up to date first — the one caller in
        // the app that can afford to.
        // The claim `NextStepCommand` took is this job's to give back.
        try {
            $reading = $recommendations->for($customer);
        } finally {
            $recommendations->release($customer);
        }

        $text = $command->render($seller, $customer, $reading);

        // The subject rides along: the answer landing is what starts the
        // conversation about this customer, so "e o telefone?" straight after
        // has to be understood the same as if it had been ready.
        $replier->handle(
            $seller,
            $text,
            AssistantIntent::NextStep,
            pending: $command->offered()?->toOffer(),
            subject: $customer,
        );
    }

    /**
     * A reading that exhausted its retries still owes an answer: the
     * salesperson was told one was coming.
     */
    public function failed(Throwable $exception): void
    {
        Tenancy::runFor($this->organizationId, function () {
            $seller = User::find($this->userId);

            if ($seller) {
                app(SendAssistantReply::class)->handle(
                    $seller,
                    'Não consegui ler esse cliente agora. Tenta de novo daqui a pouco.',
                    AssistantIntent::NextStep,
                );
            }
        });
    }
}
