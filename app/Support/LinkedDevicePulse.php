<?php

namespace App\Support;

use App\Mail\LinkedDeviceStalled;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Carbon;

/**
 * Whether the direct connection is still answering: the third background process, and the
 * third pulse (AGENTS.md, "Nothing running in the background can report its
 * own death").
 *
 * The beat is written by `direct:drain`, and only on a pass where the sidecar
 * answered a signed request. So one silence covers both halves of the
 * channel — the drain not running, and the sidecar not listening — which are
 * two different programs under supervisor that fail the same way for the
 * seller: their WhatsApp stops reaching AKOP Pro, and nothing throws.
 */
class LinkedDevicePulse extends Pulse
{
    private const PULSE = 'linked-device:last-tick';

    private const ALERTED = 'linked-device:stalled-alert';

    public function isWatched(): bool
    {
        return (bool) config('akop.direct.enabled') && (bool) config('akop.direct.watch');
    }

    public function staleAfter(): int
    {
        return (int) config('akop.direct.stale_after_minutes');
    }

    protected function cacheKey(): string
    {
        return self::PULSE;
    }

    protected function alertKey(): string
    {
        return self::ALERTED;
    }

    protected function realertAfter(): int
    {
        return (int) config('akop.direct.realert_after_hours');
    }

    protected function logMessage(): string
    {
        return 'A conexão direta não responde (direct:drain parado ou sidecar sem ouvir)';
    }

    protected function alertMail(?Carbon $lastBeat): Mailable
    {
        return new LinkedDeviceStalled(
            lastBeatAt: $lastBeat,
            staleMinutes: $this->staleAfter(),
            environment: app()->environment(),
        );
    }
}
