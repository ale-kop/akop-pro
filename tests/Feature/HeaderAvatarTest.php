<?php

namespace Tests\Feature;

use App\Models\User;
use App\View\Components\Layouts\HeaderAvatar;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * `HeaderAvatar` is the one updatable-slot component with three ids instead
 * of one (see its docblock) — it does not fit `UpdatableSlotTest`'s generic
 * `componentProvider()`, which assumes a single `SLOT_ID` per class and calls
 * `toSlot()` with no argument. This is the same "declared id matches rendered
 * id" guarantee, checked directly against all three variants instead.
 */
class HeaderAvatarTest extends TestCase
{
    use RefreshesTenantDatabase;

    public static function slotProvider(): array
    {
        return [
            'brand' => [HeaderAvatar::SLOT_BRAND],
            'trigger' => [HeaderAvatar::SLOT_TRIGGER],
            'popover' => [HeaderAvatar::SLOT_POPOVER],
        ];
    }

    #[DataProvider('slotProvider')]
    public function test_it_renders_the_element_with_the_id_it_was_given(string $slotId): void
    {
        $component = new HeaderAvatar(tap(new User, fn (User $u) => $u->id = 1), $slotId);

        $this->assertStringContainsString(
            'id="'.$slotId.'"',
            Blade::renderComponent($component),
        );
    }

    #[DataProvider('slotProvider')]
    public function test_toslot_returns_the_id_it_was_given(string $slotId): void
    {
        $component = new HeaderAvatar(tap(new User, fn (User $u) => $u->id = 1), $slotId);
        $slot = $component->toSlot($slotId);

        $this->assertSame($slotId, $slot['id']);
        $this->assertStringContainsString('id="'.$slotId.'"', $slot['content']);
    }

    public function test_slots_returns_all_three_ids_for_the_given_user(): void
    {
        $user = User::factory()->create();

        $slots = HeaderAvatar::slots($user);

        $this->assertEqualsCanonicalizing(
            [HeaderAvatar::SLOT_BRAND, HeaderAvatar::SLOT_TRIGGER, HeaderAvatar::SLOT_POPOVER],
            collect($slots)->pluck('id')->all(),
        );

        foreach ($slots as $slot) {
            $this->assertStringContainsString('id="'.$slot['id'].'"', $slot['content']);
            $this->assertStringContainsString($user->initials(), $slot['content']);
        }
    }
}
