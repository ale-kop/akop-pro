<?php

namespace App\Support\LinkedDevice;

use Illuminate\Http\Request;
use RuntimeException;

/**
 * The direct-connection sidecar did not answer, or answered in a way Laravel will not
 * believe. Reported, and answered to a card as a sentence rather than a 500.
 */
class SidecarException extends RuntimeException
{
    public function render(Request $request)
    {
        if (! $request->wantsJson()) {
            return null;
        }

        return response()->json(['message' => 'A conexão não respondeu agora. Tente de novo em alguns minutos.', 'type' => 'warning'], 503);
    }
}
