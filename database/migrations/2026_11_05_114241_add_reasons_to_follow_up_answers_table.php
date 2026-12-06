<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Exactly which cold things an answer quiets — `signal:subject_id`, every
     * reason on the card when it was answered.
     *
     * An answer used to quiet the whole customer, so "lembrar em 7 dias" on a
     * slow deal also hid a task that fell due on Wednesday. Comparing dates to
     * tell "already cold" from "new" got the edges wrong (a task due today is
     * already past midnight when it is answered at ten), so the answer keeps
     * the list instead and quiets precisely that.
     *
     * Null on rows written before the column: those keep quieting the whole
     * customer, as they did when they were written.
     */
    public function up(): void
    {
        Schema::table('follow_up_answers', function (Blueprint $table) {
            $table->jsonb('reasons')->nullable()->after('subject_id');
            $table->index(['user_id', 'quiet_until']);
        });
    }
};
