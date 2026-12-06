<?php

namespace App\Exceptions;

use Illuminate\Http\Request;
use RuntimeException;

/**
 * Why a phone may not be paired to the direct connection right now. The message is what the
 * person asking reads, so it is pt-BR, and it renders itself: a refusal is an
 * answer to the card, not an error page (AGENTS.md, no try/catch in controllers).
 */
class LinkedDevicePairingRefused extends RuntimeException
{
    public function report(): bool
    {
        // An expected answer, not a fault.
        return true;
    }

    public function render(Request $request)
    {
        if (! $request->wantsJson()) {
            return null;
        }

        return response()->json(['message' => $this->getMessage(), 'type' => 'warning'], 422);
    }
}
