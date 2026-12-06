<?php

namespace Tests\Feature;

use App\Services\Concerns\ParsesAiJsonResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * A model's answer that cannot be used is refused loudly — and the refusal
 * never carries the answer, because an exception message is reported and the
 * answer is a reading of somebody's conversation. Error 9552426 put four of
 * them into Flare on 2026-11-03.
 *
 * The answers below are shaped like the real ones: an object the model broke
 * itself with unescaped quotes, and a prose refusal over an `[áudio]` it was
 * never given the words of.
 */
class AiJsonRefusalTest extends TestCase
{
    private const PRIVATE = 'tumor cerebral grau 4';

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function unusableAnswers(): array
    {
        return [
            'an object broken by unescaped quotes' => [
                "```json\n{\n  \"summary\": \"Mãe da cliente com ".self::PRIVATE.", visita é \"para um velhinho\" e segue.\"\n}\n```",
                'fenced',
            ],
            'a prose refusal' => [
                'Não consigo processar áudio. Sobre o '.self::PRIVATE.', preciso da transcrição.',
                'prose with no object',
            ],
            'an answer cut short' => [
                "{\n  \"summary\": \"Conversa sobre ".self::PRIVATE,
                'an object',
            ],
        ];
    }

    #[DataProvider('unusableAnswers')]
    public function test_an_unusable_answer_is_refused_by_its_shape_never_its_words(string $answer, string $shape): void
    {
        try {
            $this->parser()->object($answer);
            $this->fail('An unusable answer was accepted.');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString(self::PRIVATE, $e->getMessage());
            $this->assertStringContainsString('Conversation insight generation returned invalid JSON', $e->getMessage());
            $this->assertStringContainsString($shape, $e->getMessage());
            $this->assertStringContainsString(mb_strlen(trim($answer)).' characters', $e->getMessage());
        }
    }

    public function test_an_answer_missing_its_required_field_names_the_field_and_not_the_answer(): void
    {
        try {
            $this->parser()->required('{"topics": ["'.self::PRIVATE.'"]}');
            $this->fail('An answer without its summary was accepted.');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString(self::PRIVATE, $e->getMessage());
            $this->assertStringContainsString('without "summary"', $e->getMessage());
        }
    }

    public function test_a_usable_answer_still_parses(): void
    {
        $this->assertSame(
            ['summary' => 'Resumo "com aspas" escapadas.'],
            $this->parser()->required("Segue:\n```json\n{\"summary\": \"Resumo \\\"com aspas\\\" escapadas.\"}\n```"),
        );
    }

    private function parser(): object
    {
        return new class
        {
            use ParsesAiJsonResponse;

            public function object(string $raw): array
            {
                return $this->decodeAiJsonObject($raw, 'Conversation insight generation');
            }

            public function required(string $raw): array
            {
                return $this->decodeAiJson($raw, 'Conversation insight generation', 'summary');
            }
        };
    }
}
