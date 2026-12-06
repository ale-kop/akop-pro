<?php

namespace App\Http\Requests\ConversationShares;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Opening a shared conversation. The token travels in the body, never in this
 * request's path: a support visit records every non-GET request's path in
 * `superadmin_audit_log` (keys only for the body), and Flare's censor already
 * covers a `token` field.
 */
class OpenSharedConversationRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'regex:/^[A-Za-z0-9]{48}$/'],
        ];
    }
}
