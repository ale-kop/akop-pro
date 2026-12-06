<?php

namespace Tests\Feature;

use App\Actions\Deals\AskDealClosing;
use App\Enums\AssistantNotice;
use App\Enums\DealStatus;
use App\Models\AssistantMessage;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\DealStage;
use App\Models\UsageEvent;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\DrivesTheAssistant;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The question a pipeline cannot answer on its own.
 *
 * "Fechou" is almost never said: the customer buys, or stops replying, and the
 * deal sits on the board until nobody trusts the board. The only reliable
 * source is the salesperson and the only form they answer is one word — so what
 * is defended here is that the question is **rare**, that the word is read
 * **without a model**, and that "ainda não" never closes anything.
 */
class DealClosingTest extends TestCase
{
    use DrivesTheAssistant, RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-09-15 09:00:00'));
    }

    public function test_it_asks_about_the_deal_that_has_sat_still_the_longest(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Silva');

        $this->stalled($customer, 'Plano anual', 'Proposta enviada', days: 20);
        $recent = $this->stalled($customer, 'Vídeo institucional', 'Proposta enviada', days: 9);

        $asked = app(AskDealClosing::class)->handle($seller->fresh());

        $this->assertSame('Plano anual', $asked->title);
        $this->assertNotNull($asked->closing_asked_at);

        // The other one is untouched — a queue, not a digest, because "sim"
        // against two questions means nothing.
        $this->assertNull($recent->fresh()->closing_asked_at);
    }

    /**
     * A step whose patience has not run out is not a stalled deal, and a step
     * carrying no patience at all is never chased.
     */
    public function test_a_deal_inside_its_stages_patience_is_left_alone(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Silva');

        // "Proposta enviada" allows seven days.
        $this->stalled($customer, 'Ainda fresco', 'Proposta enviada', days: 3);

        // "Sucesso" carries null — a closed step is never chased.
        $this->stalled($customer, 'Já ganho', 'Sucesso', days: 400);

        $this->assertNull(app(AskDealClosing::class)->handle($seller->fresh()));
    }

    public function test_the_same_deal_is_not_asked_about_twice_in_a_week(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Silva');
        $this->stalled($customer, 'Plano anual', 'Proposta enviada', days: 20);

        $this->assertNotNull(app(AskDealClosing::class)->handle($seller->fresh()));

        // The per-person throttle would hide the per-deal rule, so it is
        // cleared: what is under test here is `closing_asked_at`.
        Cache::forget(AssistantNotice::DealClosing->throttleKey($seller->id));

        $this->travelTo(Carbon::parse('2026-09-19 09:00:00'));
        $this->assertNull(app(AskDealClosing::class)->handle($seller->fresh()));

        $this->travelTo(Carbon::parse('2026-09-23 09:00:00'));
        $this->assertNotNull(app(AskDealClosing::class)->handle($seller->fresh()));
    }

    /**
     * A send that never left must not mute the deal for a week.
     *
     * The realistic cause is a template still waiting on Meta's approval, which
     * is exactly when losing the question silently would be worst.
     */
    public function test_a_refused_send_leaves_the_deal_askable(): void
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Silva');
        $deal = $this->stalled($customer, 'Plano anual', 'Proposta enviada', days: 20);

        // Notices off is the cheapest way to make `NotifySeller` answer false
        // without faking the Graph API differently from every other test here.
        $seller->forceFill(['whatsapp_notices' => false])->save();

        $this->assertNull(app(AskDealClosing::class)->handle($seller->fresh()));

        $this->assertNull($deal->fresh()->closing_asked_at);
        $this->assertSame(0, AssistantMessage::where('direction', 'out')->count());
    }

    // ------------------------------------------------------- the one word back

    public function test_sim_closes_the_deal_as_won(): void
    {
        [$seller, $deal] = $this->asked();

        $this->deliver($seller, 'sim');

        Tenancy::useId($seller->organization_id);
        $fresh = $deal->fresh();

        $this->assertSame(DealStatus::Won, $fresh->status);
        $this->assertSame('Sucesso', $fresh->stage->name);
        $this->assertNotNull($fresh->closed_at);
    }

    public function test_nao_closes_the_deal_as_lost(): void
    {
        [$seller, $deal] = $this->asked();

        $this->deliver($seller, 'não');

        Tenancy::useId($seller->organization_id);

        $this->assertSame(DealStatus::Lost, $deal->fresh()->status);
        $this->assertSame('Não concretizado', $deal->fresh()->stage->name);
    }

    /**
     * The answer that must never be read as a refusal.
     *
     * "Ainda não" contains the refusal word, and losing a live negotiation
     * because somebody said "not yet" is the worst thing this feature can do.
     * It is also the answer that changes nothing at all — including
     * `stage_entered_at`, because postponing by pretending the deal just
     * arrived would make every later staleness read lie.
     *
     * @param  string  $word  what the salesperson typed
     */
    #[DataProvider('stillOpenAnswers')]
    public function test_still_open_answers_never_close_anything(string $word): void
    {
        [$seller, $deal] = $this->asked();
        $entered = $deal->stage_entered_at;

        $reply = $this->deliver($seller, $word);

        // Asserted on the *reply*, not only on the deal staying open. Without
        // the still-open branch the word falls through to the classifier and
        // the deal stays open anyway — so a test that checked only the status
        // would pass with the protection removed, which is the whole failure
        // mode this suite's own rule exists to catch.
        $this->assertStringContainsString('em aberto', $reply);

        Tenancy::useId($seller->organization_id);
        $fresh = $deal->fresh();

        $this->assertSame(DealStatus::Open, $fresh->status);
        $this->assertSame($entered->toDateTimeString(), $fresh->stage_entered_at->toDateTimeString());
        $this->assertNull($fresh->closed_at);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function stillOpenAnswers(): array
    {
        return [
            'ainda' => ['ainda'],
            'ainda não' => ['ainda não'],
            'em aberto' => ['em aberto'],
            'seguindo' => ['seguindo'],
            'ainda não, com pontuação' => ['Ainda não!'],
        ];
    }

    /**
     * The answer costs no model call. That is the whole reason the three words
     * are printed in the template body.
     */
    public function test_the_answer_never_reaches_the_classifier(): void
    {
        [$seller, $deal] = $this->asked();

        $this->deliver($seller, 'sim');

        Tenancy::useId($seller->organization_id);

        $this->assertSame(DealStatus::Won, $deal->fresh()->status);
        $this->assertSame(0, UsageEvent::where('feature', 'assistant_intent')->count());
    }

    /**
     * Anything else falls through to the ordinary flow rather than being eaten.
     *
     * Somebody who answers a closing question with "briefing do Marcos" is
     * asking for a briefing, and swallowing that would make the channel feel
     * broken on the day it asked them something.
     */
    public function test_an_unrelated_message_is_not_treated_as_an_answer(): void
    {
        [$seller, $deal] = $this->asked();

        $reply = $this->deliver($seller, 'quem está parado?');

        // Answered as what it is, not as an answer to the question we asked.
        $this->assertStringNotContainsString('em aberto', $reply);
        $this->assertStringNotContainsString('Fechado', $reply);

        Tenancy::useId($seller->organization_id);

        $this->assertSame(DealStatus::Open, $deal->fresh()->status);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * A paired salesperson who has already been asked about one stalled deal.
     *
     * @return array{0: User, 1: Deal}
     */
    private function asked(): array
    {
        $seller = $this->pairedSeller();
        $customer = $this->customer($seller, 'Marcos Silva');
        $deal = $this->stalled($customer, 'Plano anual', 'Proposta enviada', days: 20);

        app(AskDealClosing::class)->handle($seller->fresh());

        return [$seller, $deal->fresh()];
    }

    private function stalled(Customer $customer, string $title, string $stage, int $days): Deal
    {
        Tenancy::useId($customer->organization_id);

        $deal = Deal::start($customer, [
            'user_id' => $customer->assigned_to,
            'title' => $title,
        ], DealStage::where('name', $stage)->sole()->status);

        $deal->moveTo(DealStage::where('name', $stage)->sole());

        // Written past `moveTo`, which always stamps "now": the point of these
        // fixtures is a deal that arrived on its step a long time ago.
        $deal->forceFill(['stage_entered_at' => now()->subDays($days)])->save();

        return $deal->fresh();
    }
}
