<?php

namespace App\View\Components\Layouts;

use App\Models\User;
use App\View\Components\Concerns\Renderable;
use Illuminate\View\Component;

/**
 * The signed-in user's own photo, duplicated three times in the header shell
 * (condensed brand row, account trigger, account popover) at three different
 * sizes — each its own slot, so the account modal's avatar picker
 * (`ProfileController::update()`) can update all three in place instead of
 * forcing a full reload every time a photo changes.
 */
class HeaderAvatar extends Component
{
    use Renderable;

    public const SLOT_BRAND = 'header-avatar-brand';

    public const SLOT_TRIGGER = 'header-avatar-trigger';

    public const SLOT_POPOVER = 'header-avatar-popover';

    private const SIZE_CLASSES = [
        self::SLOT_BRAND => 'h-7 w-7 text-hdr-xs',
        self::SLOT_TRIGGER => 'h-[34px] w-[34px] text-hdr-sm',
        self::SLOT_POPOVER => 'h-control w-control text-hdr-sm',
    ];

    public function __construct(public ?User $user, public string $slotId) {}

    /**
     * @return array<int, array{id: string, content: string}>
     */
    public static function slots(User $user): array
    {
        return array_map(
            fn (string $slotId) => (new static($user, $slotId))->toSlot($slotId),
            array_keys(self::SIZE_CLASSES),
        );
    }

    public function render()
    {
        return view('components.layouts.header-avatar', [
            'slotId' => $this->slotId,
            'src' => $this->user?->avatarUrl(),
            'initials' => $this->user?->initials() ?? 'A',
            'sizeClasses' => self::SIZE_CLASSES[$this->slotId],
        ]);
    }
}
