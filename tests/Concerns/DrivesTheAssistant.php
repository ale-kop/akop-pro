<?php

namespace Tests\Concerns;

use App\Actions\Agenda\CompleteAgendaEntry;
use App\Actions\Assistant\PairSellerNumber;
use App\Actions\Assistant\ResolveCustomer;
use App\Actions\Assistant\SendAssistantReply;
use App\Ai\TunedAgent;
use App\Jobs\HandleAssistantCommand;
use App\Models\AssistantMessage;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\IntentClassifier;
use App\Support\Assistant\CommandRegistry;
use App\Support\Tenancy;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Everything needed to put one message through the assistant and read what came
 * back: a paired salesperson, a customer, and the job that answers.
 *
 * Shared because two suites drive the same channel from opposite ends — one
 * asks what the commands answer, the other what reaches the model at all — and
 * a second copy of `runJob()` is a second place for the tenancy dance to drift.
 */
trait DrivesTheAssistant
{
    /**
     * Pins the id Meta "returns", for the duplicate-send test.
     */
    private ?string $replyMessageId = null;

    /**
     * Every HTTP answer this suite gives, in one reassignable place.
     *
     * `Http::fake()` *merges* stubs and the first registered match wins, so a
     * `['*' => …]` installed here can never be overridden by a second `fake()`
     * inside a test — it would be silently ignored, and the test would pass
     * against the wrong response. A class that needs a different answer for one
     * call (the media download, say) reassigns this instead.
     *
     * @var (callable(Request): Response)|null
     */
    protected $assistantGraph = null;

    protected function setUpDrivesTheAssistant(): void
    {
        config()->set('services.whatsapp.assistant.phone_number_id', 'ASSISTANT-NUMBER-ID');
        config()->set('services.whatsapp.assistant.token', 'assistant-token');

        Http::preventStrayRequests();

        // A distinct id per send, the way Meta answers.
        $this->assistantGraph = fn () => Http::response([
            'messages' => [['id' => $this->replyMessageId ?? 'wamid.'.uniqid()]],
        ]);

        Http::fake(fn (Request $request) => ($this->assistantGraph)($request));
    }

    /**
     * Fakes the classifier's answer and runs one message end to end, returning
     * what was sent back over WhatsApp.
     *
     * A message that `Shortcuts` recognizes never reaches the fake — the stub is
     * left unused, and the assertions still hold because the shortcut answers
     * with the same intent.
     */
    private function ask(User $seller, string $message, string $intent, ?string $name): string
    {
        TunedAgent::fake([json_encode(['intent' => $intent, 'customer_name' => $name])]);

        return $this->deliver($seller, $message);
    }

    private function deliver(User $seller, string $message): string
    {
        $inbound = $this->inbound($seller, $message);

        Tenancy::forget();

        $this->runJob($seller, $inbound);

        Tenancy::useId($seller->organization_id);

        return AssistantMessage::where('direction', 'out')->latest('id')->first()->content;
    }

    private function runJob(User $seller, AssistantMessage $inbound): void
    {
        (new HandleAssistantCommand($seller->organization_id, $inbound->id))->handle(
            app(IntentClassifier::class),
            app(CommandRegistry::class),
            app(ResolveCustomer::class),
            app(SendAssistantReply::class),
            app(CompleteAgendaEntry::class),
        );
    }

    private function inbound(User $seller, string $content): AssistantMessage
    {
        Tenancy::useId($seller->organization_id);

        return AssistantMessage::create([
            'user_id' => $seller->id,
            'direction' => 'in',
            'content' => $content,
            'status' => 'pending',
            'wa_message_id' => 'wamid.'.uniqid(),
        ]);
    }

    private function seller(): User
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create(),
            'name' => 'Ana Souza',
        ]);

        Tenancy::useId($user->organization_id);

        return $user;
    }

    private function pairedSeller(): User
    {
        $user = $this->seller();

        $code = app(PairSellerNumber::class)->issue($user);

        Tenancy::forget();
        app(PairSellerNumber::class)->claim($code, '5520988880001');
        Tenancy::useId($user->organization_id);

        return $user->fresh();
    }

    private function customer(User $owner, string $name, array $attributes = []): Customer
    {
        Tenancy::useId($owner->organization_id);

        return Customer::create(array_merge([
            'name' => $name,
            'assigned_to' => $owner->id,
            'created_by' => $owner->id,
        ], $attributes));
    }
}
