<?php

namespace App\Models\Concerns;

use App\Models\Organization;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToOrganization
{
    protected static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope('organization', function (Builder $query) {
            $table = $query->getModel()->getTable();

            if ($id = Tenancy::current()?->id) {
                $query->where($table.'.organization_id', $id);

                return;
            }

            // Outside production this throws instead of quietly filtering
            // nothing. The scope is the right place for it — a query that means
            // to be global has already dropped the scope by name, so everything
            // still standing here meant to be inside an organization and is not.
            Tenancy::assertEntered($table);
        });

        static::creating(function (self $model) {
            $model->organization_id ??= Tenancy::current()?->id;
        });
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
