<?php

namespace Tests\Feature;

use App\Ai\TunedAgent;
use App\Enums\InteractionType;
use App\Enums\UsageFeature;
use App\Models\ConversationInsight;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\UsageEvent;
use App\Models\User;
use App\Services\Customers\RecommendationService;
use App\Support\Experiments\NarrativeComparison;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Step 2's gate (docs-and-specs/customer-ficha-phase-2.md): the blind
 * comparison of the recommendation with and without the conversation read's
 * narrative, and the switch that puts the narrative into the prompts once the
 * comparison passes.
 *
 * What the run must never do: write anything the product reads, or spend
 * without the spend saying it was an experiment.
 */
class CompareNarrativeTest extends TestCase
{
    use RefreshesTenantDatabase;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Queue::fake();

        $this->seller = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        Tenancy::useId($this->seller->organization_id);
    }

    /**
     * Off by default, and off means the block the prompts always carried:
     * tone and topics, never the summary.
     */
    public function test_the_narrative_stays_out_of_the_prompts_until_switched_on(): void
    {
        config(['akop.ai.narrative_in_prompts' => false]);
        $customer = $this->readCustomer('Marina Duarte', 2);

        $this->fakeRecommendation();
        app(RecommendationService::class)->for($customer, refresh: false);

        TunedAgent::assertPrompted(fn ($prompt) => ! str_contains($prompt->prompt, 'Cliente antigo da loja')
            && ! str_contains($prompt->prompt, 'Resumo das conversas anteriores')
            && str_contains($prompt->prompt, 'Tom: direto')
            && str_contains($prompt->prompt, 'Tópicos recorrentes: Prazo'));
    }

    /**
     * On, the summary goes in under a heading that says what wins when the
     * two disagree — the three-clocks rule stated to the model.
     */
    public function test_switched_on_the_narrative_enters_with_the_rule_that_the_record_wins(): void
    {
        config(['akop.ai.narrative_in_prompts' => true]);
        $customer = $this->readCustomer('Marina Duarte', 2);

        $this->fakeRecommendation();
        app(RecommendationService::class)->for($customer, refresh: false);

        TunedAgent::assertPrompted(function ($prompt) {
            $heading = mb_strpos($prompt->prompt, 'Resumo das conversas anteriores');
            $summary = mb_strpos($prompt->prompt, 'Cliente antigo da loja');

            return $heading !== false
                && $summary !== false
                && $summary > $heading
                && str_contains($prompt->prompt, 'As mensagens numeradas abaixo e os dados do negócio prevalecem')
                && $summary < mb_strpos($prompt->prompt, 'Mensagens (mais antigas primeiro');
        });
    }

    // ---------------------------------------------------------------- corpus

    /**
     * Only the customers the narrative could change anything for: a finished
     * read with a summary, and more history than the window shows the model.
     */
    public function test_the_corpus_is_the_sellers_read_customers_with_a_long_history(): void
    {
        $long = $this->readCustomer('Marina Duarte', 5);
        $this->readCustomer('Curta Conversa', 1);
        $unread = $this->customer('Nunca Lido');
        $this->conversation($unread, 5);

        $corpus = app(NarrativeComparison::class)->corpus($this->seller, minMessages: 3, limit: 10);

        $this->assertSame([$long->id], $corpus->pluck('id')->all());
    }

    public function test_the_owner_can_name_the_customers(): void
    {
        $this->readCustomer('Marina Duarte', 5);
        $named = $this->readCustomer('Nomeado', 5);

        $corpus = app(NarrativeComparison::class)->corpus($this->seller, minMessages: 3, limit: 10, only: [$named->id]);

        $this->assertSame([$named->id], $corpus->pluck('id')->all());
    }

    // ------------------------------------------------------------------- run

    public function test_a_run_asks_twice_per_customer_and_writes_the_blind_sheet_and_the_key(): void
    {
        $customer = $this->readCustomer('Marina Duarte', 5);

        $prompts = [];
        TunedAgent::fake(function (string $prompt) use (&$prompts) {
            $prompts[] = $prompt;

            return json_encode(['verdict' => 'act', 'because' => 'Pediu a proposta.', 'channel' => 'whatsapp', 'opening' => 'Marina, segue a proposta.']);
        });

        $this->artisan('akop:compare-narrative', ['user' => $this->seller->id, '--min-messages' => 3, '--force' => true])
            ->assertSuccessful();

        // Two prompts, the same but for the narrative block.
        $this->assertCount(2, $prompts);
        $withNarrative = array_filter($prompts, fn (string $prompt) => str_contains($prompt, 'Cliente antigo da loja'));
        $this->assertCount(1, $withNarrative);
        foreach ($prompts as $prompt) {
            $this->assertStringContainsString('Mensagem 0', $prompt);
            $this->assertStringContainsString('Tom: direto', $prompt);
        }

        $disk = Storage::disk('local');
        $comparison = app(NarrativeComparison::class);
        $run = basename(collect($disk->directories(NarrativeComparison::DIRECTORY))->sole());
        $sheet = $disk->get($comparison->path($run, 'sheet.md'));
        $key = json_decode($disk->get($comparison->path($run, 'key.json')), true);

        $this->assertStringContainsString('## Marina Duarte', $sheet);
        $this->assertStringContainsString('### A', $sheet);
        $this->assertStringContainsString('### B', $sheet);
        $this->assertStringContainsString('Marina, segue a proposta.', $sheet);
        $this->assertStringContainsString('- Melhor: A / B / igual', $sheet);
        $this->assertStringNotContainsString('with_narrative', $sheet);
        $this->assertCount(1, $key);
        $this->assertSame($customer->id, $key[0]['customer_id']);
        $this->assertContains($key[0]['with_narrative'], ['A', 'B']);

        // Nothing the product reads moved: no advice cached, no job queued.
        Tenancy::useId($this->seller->organization_id);
        $this->assertNull(app(RecommendationService::class)->cached($customer->fresh()));
        $this->assertSame(1, ConversationInsight::where('customer_id', $customer->id)->count());
        Queue::assertNothingPushed();

        // The spend is real and says it was the experiment, under the real feature.
        $events = UsageEvent::where('experiment', "narrative:{$run}")->get();
        $this->assertCount(2, $events);
        $this->assertSame([UsageFeature::Recommendation], $events->pluck('feature')->unique()->values()->all());
    }

    /**
     * The `local` disk's root is already `storage/app/private`, so the path the
     * command prints is `storage/app/private/` plus the disk path — and a disk
     * path that starts with `private/` lands one level deeper than printed,
     * which is where the first production run went.
     */
    public function test_the_sheet_lands_where_the_command_says(): void
    {
        $this->readCustomer('Marina Duarte', 5);
        TunedAgent::fake(fn () => json_encode(['verdict' => 'wait', 'because' => 'Nada pendente.']));

        $this->artisan('akop:compare-narrative', ['user' => $this->seller->id, '--min-messages' => 3, '--force' => true])
            ->expectsOutputToContain('Pontue storage/app/private/experiments/narrative/')
            ->assertSuccessful();

        $disk = Storage::disk('local');
        $run = basename(collect($disk->directories('experiments/narrative'))->sole());

        $this->assertTrue($disk->exists("experiments/narrative/{$run}/sheet.md"));
        $this->assertTrue($disk->exists("experiments/narrative/{$run}/key.json"));
        $this->assertSame([], $disk->allFiles('private'));
    }

    public function test_a_run_with_nobody_eligible_spends_nothing(): void
    {
        $this->customer('Sem leitura');
        TunedAgent::fake([]);

        $this->artisan('akop:compare-narrative', ['user' => $this->seller->id, '--force' => true])
            ->assertFailed();

        TunedAgent::assertNeverPrompted();
    }

    public function test_a_run_older_than_the_retention_is_forgotten(): void
    {
        $disk = Storage::disk('local');
        $comparison = app(NarrativeComparison::class);
        $disk->put($comparison->path('old-run', 'sheet.md'), '# velha');
        touch($disk->path($comparison->path('old-run', 'sheet.md')), now()->subDays(NarrativeComparison::RETENTION_DAYS + 1)->getTimestamp());

        $this->assertSame(1, $comparison->prune());
        $this->assertFalse($disk->exists($comparison->path('old-run', 'sheet.md')));
    }

    // ---------------------------------------------------------------- helpers

    private function fakeRecommendation(): void
    {
        TunedAgent::fake([json_encode(['verdict' => 'act', 'because' => 'Pediu a proposta.', 'channel' => 'whatsapp', 'opening' => 'Oi.'])]);
    }

    private function readCustomer(string $name, int $messages): Customer
    {
        $customer = $this->customer($name);
        $this->conversation($customer, $messages);

        ConversationInsight::create([
            'customer_id' => $customer->id,
            'status' => 'done',
            'content' => ['summary' => 'Cliente antigo da loja, compra todo semestre.', 'topics' => ['Prazo'], 'tone' => 'direto', 'covered_through_id' => PHP_INT_MAX],
        ]);

        return $customer;
    }

    private function conversation(Customer $customer, int $messages): void
    {
        for ($i = 0; $i < $messages; $i++) {
            Interaction::create([
                'customer_id' => $customer->id,
                'user_id' => $this->seller->id,
                'type' => InteractionType::WhatsApp,
                'content' => "Mensagem {$i}",
                'occurred_at' => now()->subDays($messages - $i),
                'metadata' => ['direction' => $i % 2 ? 'out' : 'in'],
            ]);
        }
    }

    private function customer(string $name): Customer
    {
        return Customer::create([
            'name' => $name,
            'assigned_to' => $this->seller->id,
            'created_by' => $this->seller->id,
        ]);
    }
}
