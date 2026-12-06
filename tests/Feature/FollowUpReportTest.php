<?php

namespace Tests\Feature;

use App\Enums\FollowUpAction;
use App\Enums\FollowUpSignal;
use App\Models\Customer;
use App\Models\FollowUpAnswer;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * `akop:follow-up-report` counts across every organization — which a command,
 * having no tenant, only does by entering each one. A report that queried
 * plainly would print a table of zeros and look like a quiet month.
 */
class FollowUpReportTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_it_counts_the_answers_of_every_organization(): void
    {
        $this->answer(FollowUpSignal::StaleDeal, FollowUpAction::OpenWhatsapp);
        $this->answer(FollowUpSignal::StaleDeal, FollowUpAction::RemindInAWeek);
        $this->answer(FollowUpSignal::StaleDeal, FollowUpAction::MarkLost, undone: true);
        $this->answer(FollowUpSignal::SilentDeal, FollowUpAction::Dismiss);
        // A reading's "esperar", counted apart from what anybody pressed.
        $this->answer(FollowUpSignal::SilentDeal, FollowUpAction::Wait);

        // What the scheduler and a shell both start with: nobody entered.
        Tenancy::forget();

        $this->artisan('akop:follow-up-report')
            ->expectsTable(
                ['Pergunta', 'Aceitas', 'Adiadas', 'Dispensadas', 'Desfeitas', 'Esperar (leitura)'],
                [
                    ['overdue_task', 0, 0, 0, 0, 0],
                    ['overdue_promise', 0, 0, 0, 0, 0],
                    ['stale_deal', 1, 1, 0, 1, 0],
                    ['silent_deal', 0, 0, 1, 0, 1],
                ],
            )
            ->assertSuccessful();
    }

    /**
     * Each answer in an organization of its own, so the total is only right
     * when every one of them was entered.
     */
    private function answer(FollowUpSignal $signal, FollowUpAction $action, bool $undone = false): void
    {
        $user = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        $customer = Customer::create(['name' => 'Cliente', 'assigned_to' => $user->id, 'created_by' => $user->id]);

        FollowUpAnswer::create([
            'customer_id' => $customer->id,
            'user_id' => $user->id,
            'signal' => $signal,
            'subject_id' => 1,
            'action' => $action,
            'quiet_until' => now(),
            'undone_at' => $undone ? now() : null,
        ]);
    }
}
