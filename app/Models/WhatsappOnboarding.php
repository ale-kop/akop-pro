<?php

namespace App\Models;

use App\Enums\OnboardingStep;
use App\Support\WhatsApp\PhoneNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A sign-up in progress over WhatsApp.
 *
 * **No `BelongsToOrganization`, and no tenant policy on the table.** For most
 * of its life this row predates the organization it is about to create, so
 * there is no tenant to scope it to — the full argument is in the create
 * migration. The practical consequence to remember here: every read of this
 * model works with no tenant set, which is fine and deliberate, and none of it
 * may reach a tenant table without entering one first.
 */
class WhatsappOnboarding extends Model
{
    /**
     * How long a half-finished conversation stays answerable.
     *
     * A sign-up is a single sitting — one question, the name. Somebody coming
     * back the next morning to a question they no longer remember being asked
     * is better served by starting again than by having whatever they write
     * read as their name. The same reasoning `HandleAssistantCommand` applies
     * to a numbered list, on a longer clock.
     */
    public const STALE_AFTER_HOURS = 6;

    /**
     * How many unusable answers a conversation absorbs before it stops
     * re-prompting.
     *
     * Every re-prompt is an outbound message, so an endless script is an
     * amplifier with a slower clock — one billed message for each inbound one,
     * which is the exact shape `RecordAssistantEvent` refuses to be. Three is
     * enough for a genuine slip and short of anything deliberate.
     */
    public const MAX_INVALID_ANSWERS = 3;

    protected $fillable = [
        'whatsapp_number',
        'step',
        'name',
        'organization_invite_id',
        'organization_id',
        'user_id',
        'completed_at',
        'replies_sent',
        'invalid_answers',
        'last_wa_message_id',
        'last_message_at',
    ];

    protected function casts(): array
    {
        return [
            'step' => OnboardingStep::class,
            'completed_at' => 'datetime',
            'last_message_at' => 'datetime',
        ];
    }

    /**
     * Both nullable until the conversation completes, and both pointing at
     * tenant tables — so reading them means entering the tenant first.
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function invite(): BelongsTo
    {
        return $this->belongsTo(OrganizationInvite::class, 'organization_invite_id');
    }

    /**
     * The conversation for a handset, whatever state it is in.
     *
     * Meta's `from` is normalized on the way in, but a Brazilian mobile has two
     * legitimate spellings and Meta sends either — so the lookup asks for both.
     * Matching on the stored string alone is the bug `PhoneNumber::variants()`
     * exists to prevent, and here it would present as a person being asked
     * their name twice.
     */
    public static function forNumber(string $whatsappNumber): ?self
    {
        $variants = PhoneNumber::variants($whatsappNumber);

        return $variants === []
            ? null
            : static::whereIn('whatsapp_number', $variants)->oldest('id')->first();
    }

    public function isComplete(): bool
    {
        return $this->step === OnboardingStep::Completed;
    }

    /**
     * Whether this conversation has gone cold enough that the next message
     * should start a new one rather than answer the last question asked.
     */
    public function isStale(): bool
    {
        return $this->last_message_at === null
            || $this->last_message_at->lt(now()->subHours(self::STALE_AFTER_HOURS));
    }

    public function isExhausted(): bool
    {
        return $this->invalid_answers >= self::MAX_INVALID_ANSWERS;
    }
}
