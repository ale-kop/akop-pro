<?php

namespace App\Models;

use App\Enums\WhatsappSignupEvent;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One event from the Embedded Signup session — the "session logging" Meta
 * requires from anyone onboarding WhatsApp Business app users (Coexistence).
 *
 * A single session produces several rows: the customer can abandon on one
 * screen, come back and finish. The timeline is the data, not the final state.
 */
class WhatsappSignupSession extends Model
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id',
        'user_id',
        'session_id',
        'event',
        'current_step',
        'waba_id',
        'phone_number_id',
        'business_id',
        'error_code',
        'error_message',
        'payload',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Null when Meta sends an event we do not know yet — the record is stored
     * all the same, it just triggers nothing.
     */
    public function event(): ?WhatsappSignupEvent
    {
        return WhatsappSignupEvent::tryFromValue($this->event);
    }
}
