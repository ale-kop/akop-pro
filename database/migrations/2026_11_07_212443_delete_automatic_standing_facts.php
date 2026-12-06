<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Removes the "O que quer" and "Alçada / restrição" the scan and the
     * backfill wrote: an audit of the 40 in force found 4 right
     * (docs-and-specs/customer-ficha.md, "The audit"), and the page was showing
     * all of them.
     *
     * A migration, not a command: it runs on the owner connection, which the
     * policy does not filter, so it reaches every organization at once, and it
     * runs once. Positive criterion — the two retired kinds, not refused —
     * and a hard delete: a soft-deleted row is what "Não é isso" leaves, and
     * the scan reads one as refused, so these would block the same sentence
     * forever if the kinds ever come back. The rows somebody did refuse stay:
     * they are that person's judgement.
     */
    public function up(): void
    {
        $deleted = DB::table('conversation_highlights')
            ->whereIn('kind', ['want', 'constraint'])
            ->whereNull('deleted_at')
            ->delete();

        Log::info('Automatic standing facts deleted.', ['deleted' => $deleted]);
    }
};
