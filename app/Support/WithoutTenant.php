<?php

namespace App\Support;

use Attribute;

/**
 * States that a queued job's method deliberately runs with no tenant entered.
 *
 * `TenancyContractTest` requires every `handle()` and `failed()` on a job to
 * either enter a tenant or carry this — so the exceptions are enumerable, and
 * each one arrives with the reason attached instead of as an absence somebody
 * has to reconstruct. The reason shows up in the test failure when the list
 * changes.
 *
 * It grants nothing at runtime. A method carrying it and then touching a tenant
 * table still hits `MissingTenantException`; what it silences is the *test*, not
 * the guard.
 */
#[Attribute(Attribute::TARGET_METHOD)]
class WithoutTenant
{
    public function __construct(public readonly string $reason) {}
}
