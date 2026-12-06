<?php

namespace App\Actions\Media;

use Laravel\Ai\Providers\Provider;
use Laravel\Ai\Transcription;

/**
 * Turns an audio file on disk into text, through whichever provider
 * `services.transcription` names.
 *
 * Anthropic is not among them and cannot be: no Claude model accepts audio
 * input and the API exposes no transcription endpoint, so this is the one AI
 * step in the app that does not share the provider the analyses use. The text
 * it returns is what those analyses then read — the customer's voice reaches
 * Claude as a transcript or not at all.
 */
class TranscribeAudio
{
    public function handle(string $path, ?string $mimeType = null): string
    {
        $language = config('services.transcription.language');
        $model = (string) config('services.transcription.model');

        $response = Transcription::fromPath($path, $this->normalizeMimeType($mimeType))
            ->when($language, fn ($pending) => $pending->language($language))
            ->withProviderOptions(fn (Provider $provider) => $this->chunking($provider, $model))
            // Well above what a voice note needs, and still far below the job's
            // own $timeout — a provider hanging must surface as a failed job
            // that retries, not as a worker the queue reclaims mid-flight.
            ->timeout(60)
            ->generate(config('services.transcription.provider'), $model);

        return trim($response->text);
    }

    /**
     * `chunking_strategy: auto`, stated rather than left to the default.
     *
     * Left out, `gpt-4o-transcribe` stops at a pause in the speech and returns
     * what came before it, with no error: a voice note full of pauses came
     * back as its first sentences (2026-11-03). Stated explicitly, the server
     * splits the audio at its silences and transcribes all of it. Only the
     * OpenAI gpt-4o models take the parameter; `whisper-1` and the other
     * providers would refuse it.
     *
     * @return array<string, string>|null
     */
    private function chunking(Provider $provider, string $model): ?array
    {
        return $provider->driver() === 'openai' && str_starts_with($model, 'gpt-4o')
            ? ['chunking_strategy' => 'auto']
            : null;
    }

    /**
     * Reduces a mime type to the bare `type/subtype`, dropping any parameters.
     *
     * This is not cosmetic, and getting it wrong fails silently. `laravel/ai`
     * derives the filename it uploads to the provider from the mime type
     * (`ResolvesAudioFilenames`), through a `match` that compares the string
     * *exactly* — and WhatsApp voice notes arrive as `audio/ogg; codecs=opus`,
     * parameter included. That misses the `'audio/ogg'` arm, falls through to
     * the `default`, and the Ogg file is uploaded named `audio.mp3`: the
     * provider then either rejects it or decodes it wrong, and all we see is a
     * failed or nonsensical transcription with nothing pointing at the cause.
     *
     * `audio/opus` folds into `audio/ogg` for the same reason: it has no arm
     * of its own and falls through to `.mp3`, while the bytes themselves are
     * Ogg either way.
     */
    private function normalizeMimeType(?string $mimeType): ?string
    {
        if (blank($mimeType)) {
            return null;
        }

        $normalized = mb_strtolower(trim(explode(';', $mimeType)[0]));

        return $normalized === 'audio/opus' ? 'audio/ogg' : $normalized;
    }
}
