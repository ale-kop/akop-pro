<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the home first opened the WhatsApp setup by itself for this person.
     *
     * On the account rather than in the browser, so "the first visit" is the
     * person's and not each device's — and so the card the poll re-renders
     * every three seconds can never carry the instruction a second time.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('whatsapp_setup_offered_at')->nullable();
        });
    }
};
