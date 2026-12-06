<?php

namespace App\Services\Concerns;

use RuntimeException;

/**
 * Every AI analysis in this app returns a JSON object as plain text and
 * decodes it by hand — models wrap it in a markdown fence whenever they feel
 * like prose, and an answer missing its required field is unusable and must
 * fail loudly so the job retries instead of storing garbage.
 *
 * **A refusal never carries the answer.** It used to — "invalid JSON: {$raw}" —
 * and the answer is a model's reading of somebody's conversation: on
 * 2026-11-03 four of them reached Flare (error 9552426) holding the summary of
 * a personal chat. An exception
 * message is reported, so it is never where a customer's words or a reading of
 * them goes. What a refusal says instead is the shape — how long, what kind of
 * failure, fenced or prose — which is what tells a reader which of the known
 * ways this breaks it was.
 */
trait ParsesAiJsonResponse
{
    private function decodeAiJson(string $raw, string $errorContext, string $requiredKey): array
    {
        $result = $this->decodeAiJsonObject($raw, $errorContext);

        if (empty($result[$requiredKey])) {
            throw new RuntimeException(
                "{$errorContext} returned JSON without \"{$requiredKey}\" ({$this->answerShape($raw)})."
            );
        }

        return $result;
    }

    /**
     * The same decode without the required-key rule, for the one analysis where
     * **an empty answer is the correct one**.
     *
     * `PendingRequestService` expects `{"pending": []}` most of the time — a
     * conversation with nothing hanging in it — and `decodeAiJson()` would read
     * that as a refusal and fail the job, retrying a call that was already
     * right. Splitting the two rules keeps the fence-stripping in one place
     * rather than growing a second copy of it beside a different guard.
     */
    private function decodeAiJsonObject(string $raw, string $errorContext): array
    {
        $result = json_decode($this->jsonPayload($raw), true);

        if (! is_array($result)) {
            throw new RuntimeException(
                "{$errorContext} returned invalid JSON: ".json_last_error_msg()." ({$this->answerShape($raw)})."
            );
        }

        return $result;
    }

    /**
     * The object out of an answer that also says something.
     *
     * "no markdown, no explanation" is an instruction, not a guarantee, and the
     * prose does not always come *after* the JSON: a pending-request scan over
     * a conversation of nothing but `[mensagem não suportada]` explained itself
     * first and fenced `{"pending": []}` underneath — the right answer, thrown
     * away, because the fence was stripped only at position zero. The cost of
     * refusing it is not a retry, it is the watermark
     * `DetectPendingRequests::failed()` moves so the conversation stops being
     * read at all.
     *
     * So the fence is found wherever it sits, and an answer that wrote around
     * the object without fencing it falls back to the object's own delimiters.
     * Neither widens what counts as valid: anything that still does not parse
     * raises exactly as before.
     */
    private function jsonPayload(string $raw): string
    {
        $raw = trim($raw);

        // A fenced block, wherever the prose left it. Greedy on purpose: the
        // last `}` before the closing fence ends the object, not the first one
        // a nested key produced.
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/is', $raw, $matches)) {
            return $matches[1];
        }

        // No usable fence — an unterminated one included. What is left is the
        // object itself, if the answer contains one at all.
        $start = strpos($raw, '{');
        $end = strrpos($raw, '}');

        return $start !== false && $end > $start
            ? substr($raw, $start, $end - $start + 1)
            : $raw;
    }

    /**
     * What a refused answer looked like, without a word of it.
     *
     * The two failures seen so far read differently here, which is the point:
     * an object the model broke itself (unescaped quotes inside a string, or an
     * answer cut short) comes back "fenced" or "an object", while a model that
     * declined to answer — asking for the transcript of an `[áudio]` it was
     * never given — comes back "prose with no object".
     */
    private function answerShape(string $raw): string
    {
        $raw = trim($raw);

        $shape = match (true) {
            $raw === '' => 'empty',
            str_starts_with($raw, '```') => 'fenced',
            str_starts_with($raw, '{') => 'an object',
            str_contains($raw, '{') => 'prose around an object',
            default => 'prose with no object',
        };

        return $shape.', '.mb_strlen($raw).' characters';
    }
}
