<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a linked device's trail. Ids, codes and counts; never content.
 */
class WhatsappLinkedDeviceEvent extends Model
{
    use BelongsToOrganization;

    public const UPDATED_AT = null;

    protected $fillable = [
        'organization_id',
        'whatsapp_linked_device_id',
        'seq',
        'type',
        'code',
        'data',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(WhatsappLinkedDevice::class, 'whatsapp_linked_device_id');
    }
}
