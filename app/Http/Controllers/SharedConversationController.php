<?php

namespace App\Http\Controllers;

use App\Http\Requests\ConversationShares\OpenSharedConversationRequest;
use App\Services\Customers\ConversationSharing;
use App\View\Components\Shared\Conversation;

/**
 * Where a shared conversation link lands, for anybody holding it — no account
 * needed, and an account changes nothing (`ConversationSharing`).
 *
 * Two verbs on purpose, as `MagicLoginController` has: the GET only says who
 * shared and until when, so a link preview or a scanner fetching the URL reads
 * no words; the POST, with the token in its body, is what shows them. Neither
 * writes to the session, so two links in two tabs stay two, and the visitor's
 * login, organization and support visit are exactly what they were.
 */
class SharedConversationController extends Controller
{
    /** Somebody's messages: never stored by a cache, never indexed. */
    private const PRIVATE_HEADERS = [
        'Cache-Control' => 'no-store, private',
        'X-Robots-Tag' => 'noindex, nofollow',
    ];

    public function show(string $token, ConversationSharing $sharing)
    {
        return response()
            ->view('shared.conversation', [
                'conversation' => $sharing->open($token, messages: false),
                'token' => $token,
            ])
            ->withHeaders(self::PRIVATE_HEADERS);
    }

    /**
     * An unavailable link answers 200 with the sentence in the slot, rather
     * than an error modal over a page that can no longer do anything.
     */
    public function store(OpenSharedConversationRequest $request, ConversationSharing $sharing)
    {
        return response()
            ->json(['updatableSlots' => [Conversation::slot($sharing->open($request->validated('token')))]])
            ->withHeaders(self::PRIVATE_HEADERS);
    }
}
