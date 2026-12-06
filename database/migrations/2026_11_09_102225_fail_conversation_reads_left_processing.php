<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Ends the conversation reads a failed attempt left on `processing`.
     *
     * Seven of them, all from 2026-11-03: a retry returned without reading and
     * `failed()` never ran (`AnalyzeConversationHistory::maybeRun()`). They hold
     * no content, so each customer's page sat on "Lendo o histórico…", and
     * nothing could queue another read. Marked failed, the page says so and the
     * next read may start.
     *
     * A migration because it runs once and on the owner connection, which the
     * policy does not filter. The date keeps a read in progress during the
     * deploy out of it.
     */
    public function up(): void
    {
        $ended = DB::table('conversation_insights')
            ->where('status', 'processing')
            ->where('updated_at', '<', '2026-11-09 00:00:00')
            ->update(['status' => 'failed']);

        Log::info('Conversation reads left processing marked failed.', ['ended' => $ended]);
    }
};
