<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a tenant model is queried with no organization entered.
 *
 * The condition itself is not an error in PostgreSQL — it is the quietest
 * success in the application. `app.organization_id` is empty, the policy matches
 * nothing, and the query comes back with zero rows: a `find()` returns null
 * (reads as "the row was deleted"), an `update()` matches nothing (reads as
 * "saved"), and neither the log nor Flare has anything in it.
 *
 * So the exception exists to give that condition a stack trace outside
 * production, the same way `Model::preventLazyLoading()` does for a relation
 * nobody eager loaded. Whoever genuinely means to read across tenants says so
 * with `withoutGlobalScope('organization')`, which removes the scope and never
 * reaches here.
 */
class MissingTenantException extends RuntimeException
{
    public static function forTable(string $table): self
    {
        return new self(
            "Query on `{$table}` with no organization entered: RLS would return zero rows and report nothing. "
            .'Enter the tenant with Tenancy::runFor($organizationId, fn () => …), or say the read is deliberately '
            ."global with withoutGlobalScope('organization')."
        );
    }
}
