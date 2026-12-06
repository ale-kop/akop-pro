<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Gives back the messages written while a line had no owner.
     *
     * Unpairing a handset releases its line, and a message recorded through a
     * line with no owner is read by nobody (`Interaction::textVisibleTo()`).
     * The owner's line sat like that from 2026-11-04 to 2026-11-08, during
     * testing, and the owner decided on 2026-11-09 that those 28 messages go
     * back to whoever holds the line. It is the one rewrite of a message's
     * `user_id`, and the rule stays as it was for everything after it.
     *
     * A migration because it runs once and on the owner connection, which the
     * policy does not filter. The criterion is positive: a WhatsApp row with no
     * owner that names a line which has one.
     */
    public function up(): void
    {
        $returned = DB::update(<<<'SQL'
            UPDATE interactions
            SET user_id = whatsapp_numbers.user_id
            FROM whatsapp_numbers
            WHERE interactions.type = 'whatsapp'
              AND interactions.user_id IS NULL
              AND interactions.organization_id = whatsapp_numbers.organization_id
              AND interactions.metadata->>'wa_phone_number_id' = whatsapp_numbers.phone_number_id
              AND whatsapp_numbers.user_id IS NOT NULL
            SQL);

        Log::info('Ownerless messages returned to their line owner.', ['returned' => $returned]);
    }
};
