<?php

namespace App\Models;

use App\Enums\InsightSource;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ConversationInsight extends Model
{
    use BelongsToOrganization, SoftDeletes;

    protected $fillable = [
        'organization_id',
        'customer_id',
        'content',
        'status',
        'from_scratch',
        'budgeted',
        'generated_by',
        'model_version',
    ];

    protected function casts(): array
    {
        return [
            'content' => 'array',
            'from_scratch' => 'boolean',
            'budgeted' => 'boolean',
            'generated_by' => InsightSource::class,
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
