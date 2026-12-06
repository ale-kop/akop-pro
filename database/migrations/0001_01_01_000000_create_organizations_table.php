<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The tenant itself — and, like every tenant table, under RLS: a policy on
     * `id` rather than `organization_id`. Loading the organization before
     * `set_config` therefore returns null, which is why sign-up reserves the id
     * first (`CreateOrganization`) and why `Tenancy::useId()` sets the variable
     * before it loads the model.
     */
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->json('settings')->nullable();

            // What the organization sells, read by every prompt that writes to
            // or about its customers. Optional: absent, the prompts simply omit
            // the block.
            $table->text('business_description')->nullable();
            $table->text('products_services')->nullable();

            // Importing the phone's history when connecting a number through
            // Coexistence is the organization's decision — it is the controller
            // of the retroactive data, not AKOP Pro. Its own column, not a key
            // in `settings`: it is the record of an irreversible choice, and it
            // has to be queryable without opening JSON.
            //
            // The default is not to import: the silence of someone who never
            // decided cannot count as consent.
            $table->boolean('import_whatsapp_history')->default(false);

            // Null while nobody has decided — which distinguishes "chose not to
            // import" from "was never asked". It is that null the connect screen
            // uses to require the choice before opening Meta's popup.
            $table->timestamp('import_whatsapp_history_decided_at')->nullable();

            // Who decided. The foreign key to `users` is added in the users
            // migration, which runs after this one. `nullOnDelete` does not
            // fire in the normal flow — `User` uses SoftDeletes — and exists for
            // the force delete.
            $table->unsignedBigInteger('import_whatsapp_history_decided_by')->nullable();

            $table->timestamps();
            $table->softDeletes();
        });

        DB::statement('ALTER TABLE organizations ENABLE ROW LEVEL SECURITY');
        DB::statement("
            CREATE POLICY tenant_isolation ON organizations
            USING (
                id::text = current_setting('app.organization_id', true)
            )
        ");
    }
};
