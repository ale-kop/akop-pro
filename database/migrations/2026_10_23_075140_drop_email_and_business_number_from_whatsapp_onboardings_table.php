<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The two answers the script no longer asks for. The address is optional
     * contact data, added from the profile if ever; the business-number question
     * separated nothing once the line connected had to be the login handset.
     */
    public function up(): void
    {
        Schema::table('whatsapp_onboardings', function (Blueprint $table) {
            $table->dropColumn(['email', 'business_number_confirmed']);
        });
    }
};
