<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;
use Tests\TestCase;

/**
 * Two rules about model calls whose failure has no symptom of its own, so
 * they are held against the code rather than the product — like
 * `TenancyContractTest`.
 */
class ModelCallContractTest extends TestCase
{
    /**
     * `laravel/ai` keys a fake by the agent's exact class. The suite fakes
     * `TunedAgent`, so an `AnonymousAgent` built in app code is not covered by
     * any of those fakes: in a test without `Http::preventStrayRequests()` it
     * goes out to the real provider with whatever key the developer's `.env`
     * holds, and spends money to pass or fail by chance.
     */
    public function test_every_model_call_is_built_from_the_tuned_agent(): void
    {
        $offenders = collect(File::allFiles(app_path()))
            ->filter(fn (SplFileInfo $file): bool => $file->getExtension() === 'php')
            ->filter(fn (SplFileInfo $file): bool => str_contains($file->getContents(), 'AnonymousAgent'))
            ->reject(fn (SplFileInfo $file): bool => $file->getRealPath() === app_path('Ai/TunedAgent.php'))
            ->map(fn (SplFileInfo $file): string => $file->getRelativePathname())
            ->values()
            ->all();

        $this->assertSame([], $offenders, 'Construa a chamada com App\Ai\TunedAgent, não com AnonymousAgent.');
    }

    /**
     * The owner reads `.env` to know which model each feature runs on, so every
     * AI variable is written out there even when it equals the default. That
     * makes three copies of one list — the config default, `.env.example` and
     * the deployed `.env` — and `.env.example` had already drifted, naming
     * Sonnet for an assistant that ran on Haiku. This holds the two copies that
     * live in the repository to each other.
     */
    public function test_the_env_example_names_every_ai_setting_with_its_default(): void
    {
        preg_match_all(
            "/env\\('([A-Z_]+_AI_[A-Z_]+)',\\s*'([^']*)'\\)/",
            File::get(config_path('services.php')),
            $defaults,
            PREG_SET_ORDER,
        );

        $this->assertNotEmpty($defaults, 'No AI settings were found in config/services.php at all.');

        preg_match_all('/^([A-Z_]+)=(.*)$/m', File::get(base_path('.env.example')), $lines, PREG_SET_ORDER);
        $example = collect($lines)->mapWithKeys(fn (array $line): array => [$line[1] => trim($line[2])]);

        foreach ($defaults as [, $key, $default]) {
            $this->assertTrue($example->has($key), "{$key} não está no .env.example.");
            $this->assertSame($default, $example[$key], "{$key} no .env.example difere do padrão em config/services.php.");
        }
    }
}
