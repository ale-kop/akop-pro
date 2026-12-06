<?php

namespace Tests\Feature;

use App\Actions\Customers\LogInteraction;
use App\Ai\TunedAgent;
use App\Enums\InteractionType;
use App\Jobs\AnalyzeConversationHistory;
use App\Models\ConversationInsight;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Services\ConversationInsightService;
use App\Support\Tenancy;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Same tenancy shape as SyncSmbAppDataTest — the job runs on a
 * worker with no request, so `conversation_insights` (under RLS) needs the
 * tenant entered explicitly.
 */
class AnalyzeConversationHistoryTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_the_job_records_the_generated_insight(): void
    {
        TunedAgent::fake([json_encode($this->response())]);

        $user = $this->user();
        $customer = $this->customer($user);
        $this->interaction($customer, 'Oi, tudo bem?');
        $insight = $this->pendingInsight($customer);

        Tenancy::forget();

        (new AnalyzeConversationHistory($user->organization_id, $insight->id))
            ->handle(app(ConversationInsightService::class));

        Tenancy::useId($user->organization_id);

        $fresh = ConversationInsight::find($insight->id);

        $this->assertSame('done', $fresh->status);
        $this->assertSame('Resumo.', $fresh->content['summary']);
    }

    /**
     * A customer with no interactions at all — the common case for a fresh
     * lead — must not be treated as a failure, just an empty read.
     */
    public function test_a_customer_with_no_interactions_is_marked_done_with_no_content(): void
    {
        $user = $this->user();
        $customer = $this->customer($user);
        $insight = $this->pendingInsight($customer);

        Tenancy::forget();

        (new AnalyzeConversationHistory($user->organization_id, $insight->id))
            ->handle(app(ConversationInsightService::class));

        Tenancy::useId($user->organization_id);

        $fresh = ConversationInsight::find($insight->id);

        $this->assertSame('done', $fresh->status);
        $this->assertNull($fresh->content);
        TunedAgent::assertNeverPrompted();
    }

    /**
     * Clicking "Atualizar" with nothing new since the last run must keep the
     * existing read on screen, not blank it out.
     */
    public function test_a_rerun_with_nothing_new_keeps_the_previous_content(): void
    {
        $user = $this->user();
        $customer = $this->customer($user);
        $this->interaction($customer, 'Mensagem já coberta.');

        $previous = ConversationInsight::create([
            'customer_id' => $customer->id,
            'content' => ['summary' => 'Resumo anterior.', 'covered_until' => now()->format('Y-m-d H:i:s')],
            'status' => 'done',
        ]);

        $insight = $this->pendingInsight($customer);

        Tenancy::forget();

        (new AnalyzeConversationHistory($user->organization_id, $insight->id))
            ->handle(app(ConversationInsightService::class));

        Tenancy::useId($user->organization_id);

        $fresh = ConversationInsight::find($insight->id);

        $this->assertSame('done', $fresh->status);
        $this->assertSame('Resumo anterior.', $fresh->content['summary']);
        TunedAgent::assertNeverPrompted();
    }

    public function test_the_job_leaves_no_tenant_behind(): void
    {
        TunedAgent::fake([json_encode($this->response())]);

        $user = $this->user();
        $customer = $this->customer($user);
        $this->interaction($customer, 'Oi, tudo bem?');
        $insight = $this->pendingInsight($customer);

        Tenancy::forget();

        (new AnalyzeConversationHistory($user->organization_id, $insight->id))
            ->handle(app(ConversationInsightService::class));

        $this->assertNull(Tenancy::current());
    }

    public function test_a_failed_job_marks_the_insight_failed(): void
    {
        $user = $this->user();
        $insight = $this->pendingInsight($this->customer($user), 'processing');

        Tenancy::forget();

        (new AnalyzeConversationHistory($user->organization_id, $insight->id))
            ->failed(new RuntimeException('a IA caiu'));

        Tenancy::useId($user->organization_id);

        $this->assertSame('failed', ConversationInsight::find($insight->id)->status);
    }

    /**
     * The first attempt marks the row and fails; the retry has to pick it up.
     * It used to return as "already handled", which counted as a success, so
     * `failed()` never ran and the row refused every later read.
     */
    public function test_a_retry_resumes_the_read_its_first_attempt_left_processing(): void
    {
        $user = $this->user();
        $customer = $this->customer($user);
        $this->interaction($customer, 'Oi, tudo bem?');
        $insight = $this->pendingInsight($customer);
        $insight->forceFill(['updated_at' => now()->subHour()])->saveQuietly();

        Tenancy::forget();

        $broken = Mockery::mock(ConversationInsightService::class);
        $broken->shouldReceive('generate')->once()->andThrow(new RuntimeException('a IA caiu'));

        try {
            $this->attempt($user, $insight, 1)->handle($broken);
            $this->fail('the first attempt should have thrown');
        } catch (RuntimeException) {
            Tenancy::useId($user->organization_id);
            $this->assertSame('processing', $insight->fresh()->status);
            Tenancy::forget();
        }

        TunedAgent::fake([json_encode($this->response())]);

        $this->attempt($user, $insight, 2)->handle(app(ConversationInsightService::class));

        Tenancy::useId($user->organization_id);

        $this->assertSame('done', $insight->fresh()->status);
        $this->assertSame('Resumo.', $insight->fresh()->content['summary']);
    }

    /**
     * A first attempt finding `processing` is somebody else's run in progress,
     * `runNow()` most likely, and must not read the conversation a second time.
     */
    public function test_a_first_attempt_leaves_a_read_in_progress_alone(): void
    {
        $user = $this->user();
        $customer = $this->customer($user);
        $insight = $this->pendingInsight($customer, 'processing');

        Tenancy::forget();

        $service = Mockery::mock(ConversationInsightService::class);
        $service->shouldNotReceive('generate');

        $this->attempt($user, $insight, 1)->handle($service);

        Tenancy::useId($user->organization_id);

        $this->assertSame('processing', $insight->fresh()->status);
    }

    public function test_a_read_nothing_will_come_back_for_stops_blocking_the_next_one(): void
    {
        Queue::fake();

        $user = $this->user();
        $customer = $this->customer($user);
        $this->interaction($customer, 'Primeira.');
        $this->interaction($customer, 'Segunda.');
        $this->interaction($customer, 'Terceira.');

        $dead = $this->pendingInsight($customer, 'processing');
        $dead->forceFill(['updated_at' => now()->subMinutes(AnalyzeConversationHistory::STUCK_AFTER_MINUTES)])->saveQuietly();

        AnalyzeConversationHistory::queueFor($customer);

        $this->assertSame('failed', $dead->fresh()->status);
        $this->assertSame(1, ConversationInsight::where('customer_id', $customer->id)->where('status', 'pending')->count());
        Queue::assertPushed(AnalyzeConversationHistory::class, 1);
    }

    public function test_a_read_still_inside_its_window_keeps_blocking(): void
    {
        Queue::fake();

        $user = $this->user();
        $customer = $this->customer($user);
        $running = $this->pendingInsight($customer, 'processing');
        $running->forceFill(['updated_at' => now()->subMinutes(AnalyzeConversationHistory::STUCK_AFTER_MINUTES - 1)])->saveQuietly();

        AnalyzeConversationHistory::queueFor($customer);

        $this->assertSame('processing', $running->fresh()->status);
        Queue::assertNothingPushed();
    }

    /**
     * `runNow()` has no queue behind it, so the row has to be closed here or
     * nobody closes it.
     */
    public function test_a_read_run_on_the_spot_says_so_when_it_fails(): void
    {
        $user = $this->user();
        $customer = $this->customer($user);
        $this->interaction($customer, 'Oi, tudo bem?');
        $insight = $this->pendingInsight($customer);

        $broken = Mockery::mock(ConversationInsightService::class);
        $broken->shouldReceive('generate')->once()->andThrow(new RuntimeException('a IA caiu'));
        $this->app->instance(ConversationInsightService::class, $broken);

        try {
            AnalyzeConversationHistory::runNow($customer);
            $this->fail('runNow should have rethrown');
        } catch (RuntimeException) {
            $this->assertSame('failed', $insight->fresh()->status);
        }
    }

    public function test_the_reads_left_processing_are_ended_once(): void
    {
        $user = $this->user();
        $customer = $this->customer($user);
        $old = $this->pendingInsight($customer, 'processing');
        $old->forceFill(['updated_at' => '2026-11-03 09:16:19'])->saveQuietly();

        $other = $this->customer($user);
        $current = $this->pendingInsight($other, 'processing');
        $current->forceFill(['updated_at' => '2026-11-09 10:00:00'])->saveQuietly();

        (require database_path('migrations/2026_11_09_102225_fail_conversation_reads_left_processing.php'))->up();

        $this->assertSame('failed', $old->fresh()->status);
        $this->assertSame('processing', $current->fresh()->status);
    }

    /**
     * Longer than one job's time: the row keeps its place and a new job carries
     * on, because a retry alone would pay for the same first chunks three times.
     */
    public function test_a_read_that_runs_out_of_time_carries_on_in_a_new_job(): void
    {
        Queue::fake();

        $user = $this->user();
        $customer = $this->customer($user);
        $insight = $this->pendingInsight($customer);
        $insight->forceFill(['updated_at' => now()->subHour()])->saveQuietly();

        Tenancy::forget();

        $service = Mockery::mock(ConversationInsightService::class);
        $service->shouldReceive('generate')->once()->andReturn(['summary' => 'Parcial.', 'walk' => ['through_id' => 9, 'occurred_at' => '2026-11-01 10:00:00', 'id' => 3]]);

        $this->attempt($user, $insight, 1)->handle($service);

        Tenancy::useId($user->organization_id);

        $this->assertSame('processing', $insight->fresh()->status);
        Queue::assertPushed(AnalyzeConversationHistory::class, fn (AnalyzeConversationHistory $job) => $job->continuing && $job->insightId === $insight->id);
    }

    /**
     * Its own saved progress, and not the last finished read: that is what
     * stops a retry paying again for what the failed attempt already read.
     */
    public function test_a_continuation_starts_from_its_own_progress(): void
    {
        Queue::fake();

        $user = $this->user();
        $customer = $this->customer($user);
        $insight = $this->pendingInsight($customer, 'processing');
        $insight->update(['content' => ['summary' => 'Parcial.', 'walk' => ['through_id' => 9, 'occurred_at' => '2026-11-01 10:00:00', 'id' => 3]]]);

        Tenancy::forget();

        $service = Mockery::mock(ConversationInsightService::class);
        $service->shouldReceive('generate')
            ->once()
            ->withArgs(fn ($customer, $previous) => $previous->is($insight))
            ->andReturn(['summary' => 'Inteiro.', 'covered_through_id' => 9]);

        $job = new AnalyzeConversationHistory($user->organization_id, $insight->id);
        $job->continuing = true;
        $job->handle($service);

        Tenancy::useId($user->organization_id);

        $this->assertSame('done', $insight->fresh()->status);
        $this->assertSame('Inteiro.', $insight->fresh()->content['summary']);
    }

    /**
     * A note landing mid-read could queue nothing, because the row was
     * `processing`. Finishing is when it gets its turn.
     */
    public function test_a_note_logged_during_a_read_is_read_afterwards(): void
    {
        Queue::fake();

        $user = $this->user();
        $customer = $this->customer($user);
        $insight = $this->pendingInsight($customer, 'processing');

        $note = app(LogInteraction::class)->handle($customer, $user, InteractionType::Call, 'quem assina é o Rogério', Interaction::SOURCE_MANUAL);

        Queue::assertNothingPushed();

        $service = Mockery::mock(ConversationInsightService::class);
        $service->shouldReceive('generate')->once()->andReturn(['summary' => 'Resumo.', 'covered_through_id' => $note->id - 1]);

        Tenancy::forget();

        $this->attempt($user, $insight, 2)->handle($service);

        Tenancy::useId($user->organization_id);

        $this->assertSame('done', $insight->fresh()->status);
        $this->assertSame(1, ConversationInsight::where('customer_id', $customer->id)->where('status', 'pending')->count());
        Queue::assertPushed(AnalyzeConversationHistory::class, 1);
    }

    public function test_a_note_alone_is_worth_a_read(): void
    {
        Queue::fake();

        $user = $this->user();
        $customer = $this->customer($user);

        app(LogInteraction::class)->handle($customer, $user, InteractionType::Call, 'quem assina é o Rogério', Interaction::SOURCE_MANUAL);

        Queue::assertPushed(AnalyzeConversationHistory::class, 1);
    }

    public function test_one_short_message_is_still_not_worth_a_read(): void
    {
        Queue::fake();

        $user = $this->user();
        $customer = $this->customer($user);
        $this->interaction($customer, 'ok');

        AnalyzeConversationHistory::queueFor($customer);

        Queue::assertNothingPushed();
    }

    public function test_the_job_stops_quietly_when_the_insight_is_gone(): void
    {
        TunedAgent::fake([json_encode($this->response())]);

        $organization = Organization::factory()->create();

        Tenancy::forget();

        (new AnalyzeConversationHistory($organization->id, 999_999))
            ->handle(app(ConversationInsightService::class));

        TunedAgent::assertNeverPrompted();
    }

    private function attempt(User $user, ConversationInsight $insight, int $attempt): AnalyzeConversationHistory
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('attempts')->andReturn($attempt);

        return (new AnalyzeConversationHistory($user->organization_id, $insight->id))->setJob($job);
    }

    private function response(): array
    {
        return [
            'summary' => 'Resumo.',
            'topics' => [],
            'tone' => 'neutro',
        ];
    }

    private function interaction(Customer $customer, string $content): Interaction
    {
        return Interaction::create([
            'customer_id' => $customer->id,
            'user_id' => $customer->assigned_to,
            'type' => InteractionType::WhatsApp,
            'content' => $content,
            'occurred_at' => now(),
        ]);
    }

    /**
     * Backdated past DEBOUNCE_MINUTES on purpose: the job now checks
     * updated_at to decide whether the conversation is still active and, if
     * so, reschedules itself instead of running (see AnalyzeConversationHistory
     * for why). A freshly created row (updated_at == now) would always read
     * as "still active" here — and because QUEUE_CONNECTION is `sync` in
     * tests, ->delay() is ignored and the reschedule dispatches immediately,
     * recursing forever instead of actually generating anything.
     */
    private function pendingInsight(Customer $customer, string $status = 'pending'): ConversationInsight
    {
        $insight = $customer->conversationInsights()->create(['content' => null, 'status' => $status]);

        $insight->updated_at = now()->subMinutes(AnalyzeConversationHistory::DEBOUNCE_MINUTES + 1);
        $insight->save();

        return $insight;
    }

    private function customer(User $owner): Customer
    {
        Tenancy::useId($owner->organization_id);

        return Customer::create([
            'name' => 'Fulano de Tal',
            'assigned_to' => $owner->id,
            'created_by' => $owner->id,
        ]);
    }

    private function user(): User
    {
        return User::factory()->create([
            'organization_id' => Organization::factory()->create(),
        ]);
    }
}
