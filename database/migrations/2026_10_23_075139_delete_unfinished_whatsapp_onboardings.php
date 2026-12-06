<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Conversations still mid-script when the script shrank to one question.
     *
     * Deleted rather than translated: they hold a name at most, they go stale
     * in six hours anyway, and translating one would mean completing a sign-up
     * from a migration. The person sends ENTRAR again. The criterion is
     * positive — never finished — so a completed row, which records who signed
     * up and what it cost, is never touched.
     *
     * `whatsapp_onboardings` is outside RLS, so there is no tenant to enter.
     */
    public function up(): void
    {
        DB::table('whatsapp_onboardings')->whereNull('completed_at')->delete();
    }
};
