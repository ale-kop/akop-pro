<?php

namespace App\Support\Agenda;

use App\Enums\CalendarScope;
use App\Models\AgendaEntry;
use App\Models\Customer;
use App\Models\User;
use App\Support\Week;
use App\View\Components\Agenda\EntryDetails;
use App\View\Components\Calendar\Board;
use App\View\Components\Customers\Agenda;
use App\View\Components\Profile\HomeAgenda;
use Illuminate\Http\Request;

/**
 * Which screen an agenda entry was acted on from, so the answer can redraw it.
 *
 * The same entry is listed in three places — the customer's agenda, the
 * week's board and the home's "Agenda da semana" — and opened in one modal from
 * all of them. An action taken in the modal has to come back as the slot of
 * the screen underneath, or the modal says "concluída" over a board that still
 * shows it open. The board's slot also depends on the week and whose agenda is
 * on screen, which nothing else in the request carries; so the modal is opened
 * with this, and every form inside it sends it back (`context[…]`).
 */
final readonly class EntryContext
{
    public const PAGES = ['customer', 'board', 'home'];

    public function __construct(
        public string $page = 'customer',
        public ?string $week = null,
        public ?string $scope = null,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $context = $request->input('context');
        $context = is_array($context) ? $context : [];

        $page = is_string($context['page'] ?? null) && in_array($context['page'], self::PAGES, true) ? $context['page'] : 'customer';

        return new self(
            page: $page,
            week: is_string($context['week'] ?? null) ? $context['week'] : null,
            scope: is_string($context['scope'] ?? null) ? $context['scope'] : null,
        );
    }

    /** From the board on screen. */
    public static function board(Week $week, CalendarScope $scope): self
    {
        return new self('board', $week->start->toDateString(), $scope->value);
    }

    /** From the home, which is only ever its owner's own (`UserPolicy::view`). */
    public static function home(): self
    {
        return new self('home');
    }

    /** @return array{context: array<string, string>} what a URL or a form carries */
    public function toQuery(): array
    {
        return ['context' => array_filter(['page' => $this->page, 'week' => $this->week, 'scope' => $this->scope])];
    }

    /**
     * The slots an action on this entry changes, for the screen it was taken
     * from, and the modal itself while the entry still exists. A slot that is
     * not on the page is skipped by `ajax-slot.js`, so the customer's agenda is
     * always sent: it is also what the panel's own checkbox answers with.
     *
     * `$details: false` leaves the modal as it is, for a field edited in place
     * inside it — redrawn, it would take the person out of the next field they
     * had already clicked into.
     *
     * @return array<int, array{id: string, content: string}>
     */
    public function slots(User $user, Customer $customer, ?AgendaEntry $entry, bool $details = true): array
    {
        $slots = [Agenda::slot($customer)];

        if ($this->page === 'board') {
            $slots[] = Board::slot($user, Week::containing($this->week), CalendarScope::fromRequest($this->scope));
        }

        if ($this->page === 'home') {
            $slots[] = HomeAgenda::slot($user);
        }

        if ($details && $entry && $entry->exists && ! $entry->trashed()) {
            $slots[] = EntryDetails::slot($customer, $entry, $this);
        }

        return $slots;
    }
}
