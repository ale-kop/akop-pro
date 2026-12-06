<?php

use App\Models\Interaction;
use App\Models\Media;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Everything the direct connection wrote before its names and its six-month history
     * window existed, so the owner can pair again from a clean slate (decided
     * by the owner on 2026-11-03). The first run wrote customers named by
     * their number from chats up to five years old, and the conversation
     * analysis then read them — "Aguardando você" filled with chats nobody is
     * waiting on, ahead of the ones that came in today.
     *
     * Two deletes, both on positive criteria:
     *
     * - **Every row the direct connection wrote** (`metadata.source = linked_device`), with
     *   its stored file. The files go through MediaLibrary's own delete, one
     *   model at a time, because a query-builder delete would leave them on
     *   the disk.
     * - **Every customer born only from those rows**, hard-deleted so its
     *   negócios, tasks and AI summaries go with it (all cascade on
     *   `customer_id`). A customer is kept at the first sign a person or
     *   another channel had a hand in it: any interaction that is not AKOP
     *   ZAP's, a task that is not automatic, a company, an e-mail, notes, or a
     *   deal value somebody confirmed. Kept customers lose only the direct connection's rows,
     *   and are read again when pairing writes the history back.
     *
     * Runs on the owner connection, like every migration here, so RLS does not
     * filter it and there is no tenant to enter.
     */
    public function up(): void
    {
        $linked = fn () => DB::table('interactions')->where('metadata->source', Interaction::SOURCE_LINKED_DEVICE);

        $born = DB::table('customers as c')
            ->select('c.id')
            ->whereExists(fn ($q) => $q->from('interactions as i')->whereColumn('i.customer_id', 'c.id')
                ->where('i.metadata->source', Interaction::SOURCE_LINKED_DEVICE))
            ->whereNotExists(fn ($q) => $q->from('interactions as i')->whereColumn('i.customer_id', 'c.id')
                ->whereRaw("(i.metadata->>'source') IS DISTINCT FROM ?", [Interaction::SOURCE_LINKED_DEVICE]))
            ->whereNotExists(fn ($q) => $q->from('agenda_entries as a')->whereColumn('a.customer_id', 'c.id')
                ->where('a.source', '<>', 'auto'))
            ->whereNotExists(fn ($q) => $q->from('deals as d')->whereColumn('d.customer_id', 'c.id')
                ->where('d.value_source', 'informed'))
            ->whereNull('c.company_id')
            ->whereNull('c.email')
            ->whereNull('c.notes');

        // `on()` keeps each model on this connection, so its delete is not
        // filtered either; the scope is dropped by name, as a global read.
        Media::on(DB::getDefaultConnection())
            ->withoutGlobalScope('organization')
            ->where('model_type', (new Interaction)->getMorphClass())
            ->whereIn('model_id', $linked()->select('id'))
            ->get()
            ->each->delete();

        // Subqueries rather than id lists: a history is thousands of rows.
        DB::table('customers')->whereIn('id', $born)->delete();
        $linked()->delete();
    }
};
