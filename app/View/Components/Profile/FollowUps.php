<?php

namespace App\View\Components\Profile;

use App\Models\FollowUpAnswer;
use App\Models\User;
use App\Services\FollowUpQueue;
use App\Support\FollowUp\Question;
use App\View\Components\Concerns\Renderable;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

/**
 * "Para decidir hoje" on the home: one question on a card, the rest as a pile
 * of pages under it.
 *
 * Every card is rendered, and `follow-up-queue.js` only chooses which one is
 * showing and how the pile under it is drawn — so moving between them is
 * instant and costs no request. Answering one is a request, and its response
 * is this slot again: the answered customer is gone from the queue, `$focus`
 * puts the card that followed it on top, and `$undo` is the answer that can
 * still be taken back.
 */
class FollowUps extends Component
{
    use Renderable;

    public const SLOT_ID = 'follow-up-queue-slot';

    /** @var Collection<int, Question> */
    public Collection $questions;

    public int $more;

    public Collection $notNow;

    public int $current = 0;

    public function __construct(
        public User $user,
        ?int $focus = null,
        public ?FollowUpAnswer $undo = null,
        /** Whether the card on top just arrived — an answer moved the queue. */
        public bool $settle = false,
    ) {
        [
            'questions' => $this->questions,
            'more' => $this->more,
            'notNow' => $this->notNow,
        ] = app(FollowUpQueue::class)->for($user);

        $found = $this->questions->search(fn (Question $question) => $question->customer->getKey() === $focus);
        $this->current = $found === false ? 0 : $found;
    }

    public static function slot(User $user, ?int $focus = null, ?FollowUpAnswer $undo = null, bool $settle = true): array
    {
        return (new static($user, $focus, $undo, $settle))->toSlot();
    }

    /**
     * The pages under the card, in the order they come up: the one after the
     * current card first, wrapping round. `look` is how each is drawn before
     * the script takes over — the next one named, two more as edges, the rest
     * tucked away — and the script recomputes it the same way on every move.
     *
     * @return array<int, array{index: int, question: Question, look: string, first: bool}>
     */
    public function pile(): array
    {
        $total = $this->questions->count();
        $rows = [];

        for ($step = 1; $step < $total; $step++) {
            $index = ($this->current + $step) % $total;

            $rows[] = [
                'index' => $index,
                'question' => $this->questions[$index],
                'look' => match ($step) {
                    1 => 'front',
                    2 => 'edge1',
                    3 => 'edge2',
                    default => 'tucked',
                },
                'first' => $step === 1,
            ];
        }

        // The current card's own row, hidden, so the script has one row per
        // card to reorder and never has to build one.
        $rows[] = [
            'index' => $this->current,
            'question' => $this->questions[$this->current] ?? null,
            'look' => 'self',
            'first' => false,
        ];

        return $total > 1 ? $rows : [];
    }

    /**
     * The card that comes up after this one once it is answered.
     */
    public function nextAfter(int $index): ?int
    {
        $total = $this->questions->count();

        return $total > 1 ? $this->questions[($index + 1) % $total]->customer->getKey() : null;
    }

    public function render()
    {
        return view('profile.partials.follow-ups', ['slotId' => static::SLOT_ID]);
    }
}
