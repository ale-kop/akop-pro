<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
     * The two features a salesperson reads (the recommendation and the
     * customer answer) run on Sonnet 5.5 since 2026-11-06: the same price and
     * tokenizer as Sonnet 5, so the same cost per call. No `effort` key, so
     * `TunedAgent` sends none and they run at the model's default, `high`, as
     * they did on Sonnet 5. The on-demand briefing that used to be the third
     * is gone (docs-and-specs/customer-ficha-phase-2.md): "Quem é o cliente"
     * is drawn by the conversation read below.
     */

    /*
     * Conversation-history analysis ("Histórico de conversas" on the customer
     * screen) — a rolling read of the customer's Interaction history, which
     * grows incrementally instead of being regenerated from scratch each time.
     */
    /*
     * Haiku, and the reason is the frequency rather than the task. This is one
     * of the three features nobody asks for: it is queued by the webhook for
     * every customer touched by an inbound message, so its cost follows the
     * customer's chattiness and not the organization's use of the product. It
     * was the single largest line in the meter — 36% of AKOP's AI spend in the
     * month it was measured — and it is a rolling summary of a bounded window
     * of one conversation, which is the shape Haiku is for. Haiku 5.5 since
     * 2026-11-06: $0.10/$0.50 against Sonnet's $2/$10.
     *
     * The model is half of that answer and the smaller half. What addresses
     * the *shape* of the cost — following the conversation rather than the
     * product — is `AnalyzeConversationHistory::MIN_NEW_INTERACTIONS`, which is
     * where to look before reaching for a cheaper model again.
     *
     * Haiku 5.5 is priced by prompt length: above 100K tokens it costs 5x, and
     * `AiPricing` records such a call as unpriced. That is not a constraint
     * here: `AnalyzeConversationHistory` reads an incremental window and
     * `Dossier` caps itself at INTERACTIONS_PER_BUCKET, so no prompt on this
     * path comes near it. A feature that starts sending whole histories has to
     * revisit this line before it revisits the window.
     */
    'conversation_insight' => [
        'provider' => env('CONVERSATION_INSIGHT_AI_PROVIDER', 'anthropic'),
        'model' => env('CONVERSATION_INSIGHT_AI_MODEL', 'claude-haiku-5-5'),

        /*
         * `low`: 4.5 ran this with no thinking at all, and a summary of a
         * bounded window is not a reasoning task. Nobody is waiting, so this
         * is about cost, not latency. Sent by `App\Ai\TunedAgent`.
         */
        'effort' => env('CONVERSATION_INSIGHT_AI_EFFORT', 'low'),
    ],

    /*
     * Reading a conversation that has gone quiet for a request the customer is
     * still waiting on — `assistant:scan-pending-requests`. It never resolves a
     * date: it quotes the customer's own words back and
     * `App\Support\Assistant\Moment` turns them into a day, for the reasons
     * `DueDate` states.
     */
    /*
     * Haiku, for the same reason as `conversation_insight` above and with one
     * of its own: this prompt is deliberately *not* asked to judge anything.
     * It quotes the customer's own words back and refuses to resolve a date —
     * `App\Support\Assistant\Moment` does that in PHP, where it is testable.
     * Extraction bounded to a settled window, with the interpretation moved out
     * of the model, is the least Sonnet-shaped work in this file.
     */
    'pending_request' => [
        'provider' => env('PENDING_REQUEST_AI_PROVIDER', 'anthropic'),
        'model' => env('PENDING_REQUEST_AI_MODEL', 'claude-haiku-5-5'),

        /*
         * `low`, as for the summary above. The one risk is quoting: a quote
         * that is not word for word in its message is dropped without an
         * error. Each scan logs how much of the answer PHP kept
         * (`PendingRequestService::logKept()`); if that ratio falls, this is
         * the line to raise to `medium`.
         */
        'effort' => env('PENDING_REQUEST_AI_EFFORT', 'low'),
    ],

    /*
     * Deciding what to do about one customer right now — the recommendation
     * behind "o que eu faço com o João?" and the panel on the customer screen.
     * The one analysis allowed to answer that nothing should be done, which is
     * why it reads the whole dossier rather than a window of it.
     */
    'recommendation' => [
        'provider' => env('RECOMMENDATION_AI_PROVIDER', 'anthropic'),
        'model' => env('RECOMMENDATION_AI_MODEL', 'claude-sonnet-5-5'),
    ],

    /*
     * Answering a free-text question a salesperson asked about one customer —
     * read out of the same dossier the briefing and the recommendation read,
     * and allowed to answer that the record does not say.
     */
    'customer_answer' => [
        'provider' => env('CUSTOMER_ANSWER_AI_PROVIDER', 'anthropic'),
        'model' => env('CUSTOMER_ANSWER_AI_MODEL', 'claude-sonnet-5-5'),
    ],

    /*
     * Transcription of the voice notes that arrive over WhatsApp. Like the
     * analyses above, the API key is read by the laravel/ai package straight
     * from the environment (OPENAI_API_KEY) and does not appear here.
     *
     * Anthropic is deliberately absent from the options: no Claude model
     * accepts audio input and the API has no transcription endpoint, so this is
     * the one AI feature in the app that cannot share the provider the others
     * use. Of the providers laravel/ai does support for transcription — OpenAI,
     * ElevenLabs and Mistral — the default is OpenAI, and switching is an env
     * change rather than a code change.
     *
     * `language` is not an optimization. Told the audio is Portuguese, the
     * model stops guessing between pt and es on short, noisy voice notes — the
     * exact shape of most of what comes through WhatsApp.
     */
    'transcription' => [
        'provider' => env('TRANSCRIPTION_AI_PROVIDER', 'openai'),
        'model' => env('TRANSCRIPTION_AI_MODEL', 'gpt-4o-transcribe'),
        'language' => env('TRANSCRIPTION_AI_LANGUAGE', 'pt'),
    ],

    /*
     * WhatsApp Cloud API (Meta Graph). The test ids (WABA + number) come from
     * App Dashboard → WhatsApp → API Setup and serve to record the App Review
     * video evidence without touching the production number.
     */
    'whatsapp' => [
        'graph_url' => env('WHATSAPP_GRAPH_URL', 'https://graph.facebook.com'),
        'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v23.0'),
        'token' => env('WHATSAPP_ACCESS_TOKEN'),
        'waba_id' => env('WHATSAPP_WABA_ID'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),

        // An arbitrary token defined by us and repeated in Meta's dashboard
        // when registering the webhook URL.
        'webhook_verify_token' => env('WHATSAPP_WEBHOOK_VERIFY_TOKEN'),

        // Embedded Signup configuration (Dashboard → WhatsApp →
        // Configuration). It is what decides whether the popup offers "connect
        // an existing account" — without it the flow onboards as plain Cloud
        // API, not as Coexistence.
        'signup_config_id' => env('WHATSAPP_SIGNUP_CONFIG_ID'),

        // Meta app — used when exchanging the Embedded Signup code for a token
        // and when validating the webhook signature.
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),

        /*
         * AKOP Pro's *own* WhatsApp — the number that sends the salesperson
         * notices and answers their commands. It is not a customer's connected
         * number: it belongs to us, and its token is a permanent System User
         * token rather than one from Embedded Signup.
         *
         * Its own block because `waba_id` above is the App Review test account:
         * one webhook URL serves every WABA, and the entry id is what decides
         * whether an event is a customer's conversation or a salesperson
         * talking to us (see ProcessWhatsAppWebhook). Sharing one id between
         * the demo screen and the assistant would make that split untestable.
         *
         * Each key falls back to the value above so a dev environment keeps
         * working with a single test number.
         */
        // `?:` and not env()'s second argument: a key present but empty
        // (`WHATSAPP_ASSISTANT_ACCESS_TOKEN=`) reads as an empty string, not as
        // missing, so a default would never fire. The failure is quiet in the
        // worst way — Http::whatsapp() sends no Authorization header at all and
        // Meta answers a generic 401, which reads as a revoked token rather
        // than as one that was never resolved.
        'assistant' => [
            'waba_id' => env('WHATSAPP_ASSISTANT_WABA_ID') ?: env('WHATSAPP_WABA_ID'),
            'phone_number_id' => env('WHATSAPP_ASSISTANT_PHONE_NUMBER_ID') ?: env('WHATSAPP_PHONE_NUMBER_ID'),
            'token' => env('WHATSAPP_ASSISTANT_ACCESS_TOKEN') ?: env('WHATSAPP_ACCESS_TOKEN'),

            // The dialable number, E.164 without "+" — `phone_number_id` above
            // is Meta's internal handle and cannot be written to. This is what
            // builds the wa.me link the salesperson taps to pair, so with it
            // unset the pairing card has nothing to point at and says so.
            'number' => env('WHATSAPP_ASSISTANT_NUMBER'),
        ],
    ],

    /*
     * The WhatsApp assistant's intent orchestrator — it reads what the
     * salesperson wrote and answers which command it is, never what to do about
     * it. Like the analyses above, the API key comes from the environment
     * (ANTHROPIC_API_KEY) and does not appear here.
     */
    'assistant' => [
        'provider' => env('ASSISTANT_AI_PROVIDER', 'anthropic'),

        /*
         * Haiku. The docblock above states the job — decide *which command*
         * this is, never what to do about it — and that is a closed-set
         * classification into `AssistantIntent`, which is what the cheapest
         * model in the family is for. It also fires on the widest path in the
         * app: every free-text message a salesperson sends, including
         * "obrigado". `Shortcuts` already answers the fixed phrases without a
         * model at all, so what reaches here is only what somebody phrased
         * freely — and an intent the model invents is refused downstream rather
         * than trusted, which bounds what a weaker classifier can cost.
         *
         * Haiku 5.5 since 2026-11-06, at a tenth of 4.5's per-token price. The
         * same text is ~30% more tokens on 5.5, so a call costs about 7.5x
         * less, not 10x.
         */
        'model' => env('ASSISTANT_AI_MODEL', 'claude-haiku-5-5'),

        /*
         * `low`, because somebody is waiting with a phone in their hand and the
         * call has a 20-second ceiling. Haiku 5.5 thinks by default (effort
         * `medium`), and thinking is billed as output. Haiku 4.5 ran this with
         * no thinking at all, so `low` is not less than what was there before.
         * Sent by `App\Ai\TunedAgent`; null sends nothing.
         */
        'effort' => env('ASSISTANT_AI_EFFORT', 'low'),
    ],

];
