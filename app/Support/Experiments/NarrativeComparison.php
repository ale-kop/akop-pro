<?php

namespace App\Support\Experiments;

use App\Models\Customer;
use App\Models\User;
use App\Services\Customers\RecommendationService;
use App\Support\Usage\Experiment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Step 2's gate in docs-and-specs/customer-ficha-phase-2.md: does the
 * conversation read's narrative make the recommendation better, or make it
 * wrong?
 *
 * For each customer in the corpus, the recommendation is asked twice on the
 * same messages, the same day and the same model — once with the narrative in
 * the dossier and once without — and the two answers are written side by side
 * as A and B in an order drawn at random per customer. The owner scores the
 * sheet blind; `key.json` says which was which. Nothing the product reads is
 * written: no cache, no `follow_up_answers`, no read queued. The spend is
 * real and says so (`usage_events.experiment`).
 *
 * The corpus is the seller's own customers whose history exceeds what the
 * dossier's window shows the model (`--min-messages`) and who have a finished
 * read with a summary — the only customers the narrative could change
 * anything for. Whether a conversation is a *sale* is not something a query
 * can decide; the owner names the customers (`--customers`) when the default
 * set is not that.
 */
class NarrativeComparison
{
    /**
     * Relative to the `local` disk, whose root is already `storage/app/private`
     * — so no `private/` here. The first production run (2026-11-12) carried
     * one and landed in `storage/app/private/private/…` while the command
     * printed the path without it.
     */
    public const DIRECTORY = 'experiments/narrative';

    public const RETENTION_DAYS = 30;

    public function __construct(private readonly RecommendationService $recommendations) {}

    /**
     * @param  array<int, int>  $only  customer ids the owner picked, or none for the default set
     * @return Collection<int, Customer>
     */
    public function corpus(User $seller, int $minMessages, int $limit, array $only = []): Collection
    {
        return Customer::query()
            ->where('assigned_to', $seller->getKey())
            ->when($only, fn ($query) => $query->whereIn('id', $only))
            ->whereHas('conversationInsights', fn ($query) => $query->where('status', 'done')->whereNotNull('content->summary'))
            // `whereHas` with a count, not `having` on the alias: Postgres
            // refuses HAVING over a select alias with no GROUP BY.
            ->whereHas('interactions', fn ($query) => $query->onItsSellersLine(), '>=', $minMessages)
            ->withCount(['interactions as line_messages_count' => fn ($query) => $query->onItsSellersLine()])
            ->orderByDesc('line_messages_count')
            ->limit($limit)
            ->get();
    }

    /**
     * @param  Collection<int, Customer>  $customers
     * @return array{run: string, compared: int}
     */
    public function run(User $seller, Collection $customers): array
    {
        $run = now()->format('Ymd-His').'-'.Str::lower(Str::random(4));
        $sheet = ["# Narrativa no prompt — rodada {$run}", '', "Vendedor: {$seller->name}. Para cada cliente, A e B são a recomendação com e sem o resumo das conversas, em ordem sorteada. Marque sem olhar a chave.", ''];
        $key = [];

        Experiment::as("narrative:{$run}", function () use ($customers, &$sheet, &$key) {
            foreach ($customers as $customer) {
                $with = $this->recommendations->trial($customer, narrative: true);
                $without = $this->recommendations->trial($customer, narrative: false);

                $withIsA = random_int(0, 1) === 1;
                [$a, $b] = $withIsA ? [$with, $without] : [$without, $with];

                $key[] = ['customer_id' => $customer->getKey(), 'name' => $customer->name, 'with_narrative' => $withIsA ? 'A' : 'B'];

                $sheet[] = "## {$customer->name} (#{$customer->getKey()})";
                $sheet[] = '';
                $sheet[] = '### A';
                $sheet[] = $this->render($a['result']);
                $sheet[] = '';
                $sheet[] = '### B';
                $sheet[] = $this->render($b['result']);
                $sheet[] = '';
                $sheet[] = '- Melhor: A / B / igual';
                $sheet[] = '- Afirmações erradas que vieram do resumo (as mensagens não sustentam): 0';
                $sheet[] = '- Estado atual tirado do resumo, contra o registro: 0';
                $sheet[] = '';
            }
        });

        $disk = Storage::disk('local');
        $disk->put($this->path($run, 'sheet.md'), implode("\n", $sheet));
        $disk->put($this->path($run, 'key.json'), json_encode($key, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return ['run' => $run, 'compared' => $customers->count()];
    }

    public function prune(): int
    {
        $disk = Storage::disk('local');
        $cutoff = now()->subDays(self::RETENTION_DAYS)->getTimestamp();
        $pruned = 0;

        foreach ($disk->directories(self::DIRECTORY) as $directory) {
            $newest = max(array_map(fn (string $file) => $disk->lastModified($file), $disk->files($directory)) ?: [0]);

            if ($newest < $cutoff) {
                $disk->deleteDirectory($directory);
                $pruned++;
            }
        }

        return $pruned;
    }

    public function path(string $run, string $file): string
    {
        return self::DIRECTORY."/{$run}/{$file}";
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function render(array $result): string
    {
        $lines = [];

        foreach (['verdict' => 'Veredito', 'because' => 'Porque', 'channel' => 'Canal', 'opening' => 'Abertura', 'offer' => 'Oferecer', 'avoid' => 'Evitar', 'waiting_on' => 'Esperando'] as $field => $label) {
            if (filled($result[$field] ?? null)) {
                $lines[] = "- **{$label}:** ".(is_array($result[$field]) ? implode('; ', $result[$field]) : $result[$field]);
            }
        }

        return $lines ? implode("\n", $lines) : '- (resposta vazia)';
    }
}
