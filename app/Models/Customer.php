<?php

namespace App\Models;

use App\Enums\CustomerKind;
use App\Enums\CustomerSource;
use App\Enums\DealStatus;
use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\HasAvatar;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;

class Customer extends Model implements HasMedia
{
    use BelongsToOrganization, HasAvatar, SoftDeletes;

    /**
     * The global scope that keeps colleague threads out of every read of
     * "customers" (README, "Colleague conversations", "Privacy"). A thread is
     * a conversation between two people on the team, seen only by its owner;
     * every list, count, search and pipeline in the app is about customers
     * and keeps its answer without an edit.
     *
     * The ways past it are few and listed in `ColleagueThreadContractTest`:
     * `visibleTo()` and `threadsOf()` below, the relations that reach a
     * customer from its own entry or message, and the system paths that hold
     * an id.
     */
    public const THREADS_SCOPE = 'colleague_threads';

    /**
     * A row made in memory is a customer until told otherwise, so
     * `isColleagueThread()` on one just created answers without asking the
     * database. Hydrating replaces these, so a column-constrained load still
     * comes back without `kind` and still asks.
     */
    protected $attributes = [
        'kind' => 'customer',
    ];

    protected $fillable = [
        'organization_id',
        'kind',
        'company_id',
        'assigned_to',
        'colleague_user_id',
        'created_by',
        'name',
        'job_title',
        'email',
        'phone',
        'whatsapp_number',
        'linkedin_url',
        'source',
        'notes',
        'pending_requests_covered_until',
    ];

    protected function casts(): array
    {
        return [
            'kind' => CustomerKind::class,
            'source' => CustomerSource::class,
            'pending_requests_covered_until' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(self::THREADS_SCOPE, fn (Builder $query) => $query
            ->where($query->qualifyColumn('kind'), CustomerKind::Customer));
    }

    /**
     * Fails closed on a row read without its `kind`. Outside production strict
     * mode throws on the missing attribute; in production it reads as null,
     * and a thread taken for a customer is visible to the whole organization
     * (CustomerPolicy). So a column-constrained load asks the database instead.
     */
    public function isColleagueThread(): bool
    {
        if ($this->exists && ! array_key_exists('kind', $this->attributes)) {
            $kind = static::withoutGlobalScope(self::THREADS_SCOPE)->withTrashed()->whereKey($this->getKey())->value('kind');
            $this->attributes['kind'] = $this->original['kind'] = $kind instanceof CustomerKind ? $kind->value : $kind;
        }

        return $this->kind === CustomerKind::Colleague;
    }

    /**
     * The one definition of who may see a row: every customer, and a thread
     * only to its owner. With no user, customers only.
     */
    public function scopeVisibleTo(Builder $query, ?User $user): void
    {
        $query->withoutGlobalScope(self::THREADS_SCOPE)
            ->where(fn (Builder $visible) => $visible
                ->where($query->qualifyColumn('kind'), CustomerKind::Customer)
                ->when($user, fn (Builder $own) => $own->orWhere(fn (Builder $thread) => $thread
                    ->where($query->qualifyColumn('kind'), CustomerKind::Colleague)
                    ->where($query->qualifyColumn('assigned_to'), $user->id))));
    }

    /** This person's own colleague threads. */
    public function scopeThreadsOf(Builder $query, User $owner): void
    {
        $query->withoutGlobalScope(self::THREADS_SCOPE)
            ->where($query->qualifyColumn('kind'), CustomerKind::Colleague)
            ->where($query->qualifyColumn('assigned_to'), $owner->id);
    }

    /**
     * `/customers/{id}` finds the viewer's own thread and is a 404 for
     * everybody else, the same answer a customer of another organization gets.
     */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        return parent::resolveRouteBindingQuery($query->visibleTo(auth()->user()), $value, $field);
    }

    /** The other person in a colleague thread; null on a customer. */
    public function colleague(): BelongsTo
    {
        return $this->belongsTo(User::class, 'colleague_user_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function interactions(): HasMany
    {
        return $this->hasMany(Interaction::class)->orderByDesc('occurred_at');
    }

    /**
     * Links its line owners issued to selections of their own messages
     * (`ConversationSharing`). Here for the route's scoped binding: a link is
     * revoked through the customer it belongs to.
     */
    public function conversationShares(): HasMany
    {
        return $this->hasMany(ConversationShare::class);
    }

    /**
     * The dashboard's "needs follow-up" signal reads this: null means no
     * contact was ever logged, which counts as stale from day one.
     *
     * The latest on this customer's own seller's line, records included
     * (`Interaction::scopeOnItsSellersLine()`, owner's decision of 2026-11-10).
     * Every "when did we last talk" reads it — the list's "Aguardando você"
     * and its time, "Para decidir hoje", the stale strip, the assistant's last
     * contact — and read across lines, a customer writing to another seller
     * counted as this seller's contact.
     */
    public function latestInteraction(): HasOne
    {
        return $this->hasOne(Interaction::class)->ofMany(
            ['occurred_at' => 'max'],
            fn (Builder $query) => $query->onItsSellersLine(),
        );
    }

    /**
     * Everything on this customer's agenda, both kinds.
     *
     * Unfinished first, then newest — an event is never `done`, so it sorts
     * with the open tasks, which is where somebody looking at a customer
     * expects to find next Thursday's meeting.
     */
    public function agendaEntries(): HasMany
    {
        return $this->hasMany(AgendaEntry::class)->orderBy('done')->orderByDesc('created_at');
    }

    /**
     * Deliberately independent from `stage`: a deal being open/won/lost says
     * nothing about the coarser relationship state, and neither derives from
     * the other.
     */
    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class)->orderByDesc('opened_at');
    }

    /**
     * Customers there is no longer any point chasing.
     *
     * Someone whose most recent negotiation was **lost**, and who has said
     * nothing since it closed. Both halves are needed: a lost deal on its own
     * is an ordinary event in a live relationship — people lose one deal and
     * open another with the same customer — and silence on its own is exactly
     * what the follow-up list exists to surface.
     *
     * This replaces `customers.stage`'s `inactive`/`churned`, which no screen
     * could ever set and which therefore excluded nobody. Derived rather than
     * stored, for the reason the whole product is built on: a flag nobody
     * maintains is a flag that is wrong, and this one is assembled out of two
     * things somebody actually did — closing a deal, and then not writing.
     *
     * It only started meaning anything once the assistant began asking whether
     * a deal had closed. Before that nothing produced a lost deal, and the
     * scope would have excluded nobody either.
     */
    public function scopeWrittenOff(Builder $query): void
    {
        $query->whereHas('deals', fn (Builder $lost) => $lost
            ->where('status', DealStatus::Lost)
            ->whereNotNull('closed_at')
            // The most recent deal of any kind, not merely the most recent
            // lost one: a customer who lost one in March and opened another in
            // June is being worked, and the June one is what says so.
            ->whereRaw('deals.closed_at >= (select max(coalesce(d.closed_at, d.opened_at)) from deals d where d.customer_id = customers.id)'))
            ->whereDoesntHave('interactions', fn (Builder $since) => $since
                ->onItsSellersLine()
                ->whereRaw('interactions.occurred_at > (select max(d.closed_at) from deals d where d.customer_id = customers.id and d.status = ?)', [DealStatus::Lost->value]));
    }

    /**
     * The one open deal something may safely be filed under — null when there
     * is none, and null when there are several.
     *
     * The ambiguity is the point rather than a limitation. With two
     * negotiations running, a call dictated to the assistant or a value read
     * out of a conversation belongs to *one* of them and nothing in the text
     * says which; guessing files it under the wrong deal, which is worse than
     * leaving it under the customer, where it still reads correctly.
     *
     * Two readers — `LogInteraction` and `RecordDealFromConversation` — so it
     * lives here. As two copies it is the kind of rule that drifts into one
     * caller guessing while the other does not.
     */
    public function soleOpenDeal(): ?Deal
    {
        $open = $this->deals()->where('status', DealStatus::Open)->limit(2)->get();

        return $open->count() === 1 ? $open->first() : null;
    }

    /**
     * The single most relevant "what's live right now" deal, read by the
     * customer list for every row — worth a dedicated relation rather
     * than an inline query at each call site.
     */
    public function latestOpenDeal(): HasOne
    {
        return $this->hasOne(Deal::class)->ofMany(
            ['opened_at' => 'max'],
            fn ($query) => $query->where('status', DealStatus::Open),
        );
    }

    /**
     * What stood out in this customer's conversations — every row, current or
     * not; readers narrow with `ConversationHighlight::scopeCurrent()`. Named
     * so `{conversationHighlight}` resolves through it under `scopeBindings()`.
     */
    public function conversationHighlights(): HasMany
    {
        return $this->hasMany(ConversationHighlight::class);
    }

    public function conversationInsights(): HasMany
    {
        return $this->hasMany(ConversationInsight::class);
    }

    /**
     * The newest row whatever its state — what the panel shows and polls,
     * since a `pending` row is how it knows a read is on its way. Not what a
     * prompt or a reply reads: see {@see latestReadConversationInsight()}.
     */
    public function latestConversationInsight(): HasOne
    {
        return $this->hasOne(ConversationInsight::class)->latestOfMany();
    }

    /**
     * The newest read that finished — what every reader of the summary takes.
     *
     * `AnalyzeConversationHistory::queueFor()` creates a `pending` row, content
     * null, for each message worth reading, and it is read twenty minutes after
     * the last one. Read through {@see latestConversationInsight()}, that row hid
     * the summary on record for exactly the stretch after the customer wrote:
     * the assistant answered "falta de histórico" and a dossier went out with no
     * tone and no topics.
     */
    public function latestReadConversationInsight(): HasOne
    {
        return $this->hasOne(ConversationInsight::class)->ofMany(
            ['id' => 'max'],
            fn ($query) => $query->where('status', 'done')->whereNotNull('content'),
        );
    }

    /**
     * This customer's chat, with a message already written into it.
     *
     * The same `wa.me` click-to-chat link {@see OrganizationInvite::whatsappUrl()}
     * builds, pointed the other way: at the customer instead of at AKOP Pro's
     * own number. What it buys is the last step of a recommendation — the
     * opening line arrives in the chat ready to send, instead of being copied
     * out of one app and pasted into another.
     *
     * **It opens the salesperson's WhatsApp and sends nothing itself, and that
     * is the whole reason the feature has this shape rather than a Send
     * button.** AKOP Pro deliberately does not write to customers (README,
     * "Replying to a customer from inside AKOP Pro is not the plan"), and the
     * argument is not only about competing with the app they already use: from
     * **2026-10-01** Meta bills a free-form reply sent through the Cloud API as
     * a Service Message, while the same words typed in the native app stay free
     * and come back to us through `smb_message_echoes` regardless. A deep link
     * keeps the send native — one tap for the salesperson, no per-message cost,
     * and nothing changes about what the product understands.
     *
     * Nothing is recorded here either, for the same reason: this returns a URL,
     * and whether anybody tapped it is not something a string can know. The
     * echo is what says the message went out.
     *
     * `whatsapp_number` is always `PhoneNumber::normalize()`d — the webhook
     * writes what Meta sent and `UpdateCustomerRequest` normalizes what somebody
     * typed — so it is already the one shape `wa.me` accepts. Null when there is
     * none, which is ordinary: a customer created on the screen has a number
     * only if somebody filled it in.
     */
    public function whatsappUrl(?string $text = null): ?string
    {
        if (blank($this->whatsapp_number)) {
            return null;
        }

        return 'https://wa.me/'.$this->whatsapp_number
            .(filled($text) ? '?text='.rawurlencode($text) : '');
    }
}
