<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The message a later reading said resolved a highlight.
     *
     * A "resolved" with nothing behind it hid a true fact for good, with no way
     * to say why — worst for "Quem decide", which never expires on its own. So
     * the model names the message, PHP accepts it only when it is the
     * customer's (or a call note) and newer than the highlight's own, and the
     * answer is kept.
     *
     * `nullOnDelete`: deleting the resolving message must not delete the
     * highlight it resolved.
     */
    public function up(): void
    {
        Schema::table('conversation_highlights', function (Blueprint $table) {
            $table->foreignId('resolved_by_interaction_id')
                ->nullable()
                ->after('resolved_at')
                ->constrained('interactions')
                ->nullOnDelete();
        });
    }
};
