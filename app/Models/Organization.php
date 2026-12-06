<?php

namespace App\Models;

use App\Models\Concerns\HasAvatar;
use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;

class Organization extends Model implements HasMedia
{
    /** @use HasFactory<OrganizationFactory> */
    use HasAvatar, HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'slug',
        'settings',
        'business_description',
        'products_services',
        'import_whatsapp_history',
        'import_whatsapp_history_decided_at',
        'import_whatsapp_history_decided_by',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'import_whatsapp_history' => 'boolean',
            'import_whatsapp_history_decided_at' => 'datetime',
        ];
    }

    /**
     * Never decided is different from decided as "do not import": only the
     * second one unlocks Meta's popup on the connect screen.
     */
    public function hasDecidedAboutHistoryImport(): bool
    {
        return $this->import_whatsapp_history_decided_at !== null;
    }

    public function historyImportDecidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'import_whatsapp_history_decided_by')->withTrashed();
    }

    /**
     * Whether the organization's name is drawn beside its mark in the bar above
     * the home page. An organization-wide choice made by an administrator —
     * everybody in the team sees the same bar — and shown by default.
     */
    public function showsBrandName(): bool
    {
        return (bool) data_get($this->settings, 'brand.show_name', true);
    }

    /**
     * Whether the mark itself (the logo, or the initials tile while there is
     * none) is drawn. At least one of the two always is; the request enforces it.
     */
    public function showsBrandMark(): bool
    {
        return (bool) data_get($this->settings, 'brand.show_mark', true);
    }

    /**
     * Writes only what was given, so a request carrying one of the two choices
     * leaves the other as it was.
     */
    public function setBrandVisibility(?bool $name, ?bool $mark): void
    {
        $this->settings = [
            ...($this->settings ?? []),
            'brand' => [
                'show_name' => $name ?? $this->showsBrandName(),
                'show_mark' => $mark ?? $this->showsBrandMark(),
            ],
        ];
    }

    /**
     * Two letters stand in for the logo — one letter is a person's mark, and an
     * organization's name ("Aklimar Ltda") has a second word to draw on. A
     * single-word name takes its first two letters instead.
     */
    public function initials(): string
    {
        $words = preg_split('/\s+/u', trim((string) $this->name), -1, PREG_SPLIT_NO_EMPTY);

        $letters = count($words) > 1
            ? mb_substr($words[0], 0, 1).mb_substr($words[1], 0, 1)
            : mb_substr($words[0] ?? '?', 0, 2);

        return mb_strtoupper($letters);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function companies(): HasMany
    {
        return $this->hasMany(Company::class);
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }
}
