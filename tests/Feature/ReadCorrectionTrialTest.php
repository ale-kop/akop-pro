<?php

namespace Tests\Feature;

use App\Ai\TunedAgent;
use App\Models\ConversationInsight;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\UsageEvent;
use App\Support\Experiments\ReadCorrectionTrial;
use App\Support\Tenancy;
use App\Support\Usage\Experiment;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The measurement behind part B of README.md, "One section about the customer".
 * What is tested is that it measures without touching anything: one call per
 * case, no customer, message or read saved, the spend stamped as the
 * experiment's — and that its string checks read what they say.
 */
class ReadCorrectionTrialTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_a_run_asks_once_per_case_and_saves_nothing_but_the_sheet(): void
    {
        Storage::fake('local');
        TunedAgent::fake(fn () => json_encode(['summary' => 'O teto é R$ 6 mil.', 'topics' => [], 'tone' => 'direto']));

        $trial = app(ReadCorrectionTrial::class);
        $cases = count($trial->cases());

        $this->artisan('akop:trial-read-corrections', ['label' => 'teste'])
            ->expectsOutputToContain('storage/app/private/experiments/read-correction/')
            ->assertSuccessful();

        $run = basename(collect(Storage::disk('local')->directories(ReadCorrectionTrial::DIRECTORY))->sole());
        $sheet = Storage::disk('local')->get(ReadCorrectionTrial::DIRECTORY."/{$run}/sheet.md");

        $this->assertStringContainsString('## 1. C1', $sheet);
        $this->assertStringContainsString('## 11. K4', $sheet);
        $this->assertStringContainsString('**Resumo novo:** O teto é R$ 6 mil.', $sheet);

        // Nothing the product reads was written: the trial's lines are unsaved.
        $this->assertSame(0, Customer::count());
        $this->assertSame(0, Interaction::count());
        $this->assertSame(0, ConversationInsight::count());

        $this->assertSame($cases, UsageEvent::where('experiment', "read-correction:{$run}")->count());
        $this->assertNull(Experiment::current());
    }

    public function test_it_never_runs_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        TunedAgent::fake([]);

        $this->artisan('akop:trial-read-corrections')->assertFailed();

        TunedAgent::assertNeverPrompted();
    }

    /**
     * The checks are an aid to reading, so what matters is that they fold
     * accents and case the way a paraphrase would, and name what was lost.
     */
    public function test_the_checks_fold_accents_and_name_the_facts_lost(): void
    {
        $trial = app(ReadCorrectionTrial::class);
        $case = collect($trial->cases())->firstWhere('id', 'C7');

        $kept = $trial->check($case, 'Cota para 42 vidas. Saúde Vale, aviso de 60 dias, Sr. Ernesto não aceita COPARTICIPAÇÃO, Sorocaba, R$ 27.400, volta dia 10.');
        $this->assertSame(['must' => true, 'must_not' => true, 'keep' => true, 'lost' => []], $kept);

        $wrong = $trial->check($case, 'Cota para 38 vidas, e agora 42. Saúde Vale, 60 dias, Ernesto, coparticipação, 27.400, dia 10.');
        $this->assertFalse($wrong['must_not']);
        $this->assertSame(['sorocaba'], $wrong['lost']);

        Tenancy::forget();
    }
}
