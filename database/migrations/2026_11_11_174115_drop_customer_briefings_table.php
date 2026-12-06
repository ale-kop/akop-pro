<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The on-demand briefing was retired on 2026-11-11: "Quem é o cliente" is
     * the conversation read now (README, "One section about the customer"),
     * and with the model, the service and the job gone, nothing reads or
     * writes this table. It existed for 4 of 100 customers in production, all
     * written on two days, so nothing is kept.
     *
     * Dropping the table drops its `tenant_isolation` policy with it, and
     * `RowLevelSecurityTest` no longer lists it. `IF EXISTS` so a fresh build,
     * whose `create` migration is also gone, passes through. No `down()`: the
     * project does not roll back — and this runs after the code that stopped
     * using the table was deployed, so a rollback of that code is the only
     * thing that would miss it.
     */
    public function up(): void
    {
        Schema::dropIfExists('customer_briefings');
    }
};
