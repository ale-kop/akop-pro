<?php

use App\Actions\Organizations\ConvertColleagueThreads;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * One-shot for the members removed before `RemoveMember` converted the
     * conversations they were the other end of: those threads still read
     * "colleague" about somebody who is a customer now, and kept filing every
     * message from their number where nothing reads it. A migration rather than
     * a command, so there is nothing left behind to run twice
     * (AGENTS.md, "A one-shot that has to touch every tenant"). The rule and
     * the criterion are the action's; it finds nothing once it has run.
     */
    public function up(): void
    {
        app(ConvertColleagueThreads::class)->forEveryoneWhoLeft();
    }
};
