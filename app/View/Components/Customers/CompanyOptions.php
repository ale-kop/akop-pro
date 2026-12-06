<?php

namespace App\View\Components\Customers;

use App\Actions\Companies\AttachCustomerToCompany;
use App\Models\Company;
use App\Models\Customer;
use App\Support\Search\Unaccented;
use App\View\Components\Concerns\Renderable;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

/**
 * What the company picker offers: the companies that match what has been typed,
 * plus — only when nothing matches it exactly — the option to create that name.
 *
 * A slot because the search redraws it on every keystroke. The searching is
 * done **here and not in the browser** for one reason: the same `Unaccented`
 * comparison that decides what is listed is the one
 * {@see AttachCustomerToCompany::byName()} resolves
 * with, so the list cannot offer to create a name that would in fact land on a
 * row already shown. A client-side filter over a preloaded list would also be
 * a lie past {@see SHOWN}: it can only narrow what was sent, so a company past
 * the cap is one that does not exist as far as the person typing its name is
 * concerned.
 */
class CompanyOptions extends Component
{
    use Renderable;

    public const SLOT_ID = 'customer-company-options-slot';

    /**
     * The most a picker lists at once.
     *
     * Lower than `Companies\Index::SHOWN` on purpose — that is a page somebody
     * reads, this is a list somebody picks from while a call is happening. Past
     * a screenful the answer is to type more of the name, which is why the
     * search is the thing that has no cap.
     */
    public const SHOWN = 50;

    public Collection $companies;

    private ?bool $canCreate = null;

    public function __construct(
        public Customer $customer,
        public string $search = '',
        ?Collection $companies = null,
    ) {
        $this->companies = $companies ?? static::query($search);
    }

    public static function slot(Customer $customer, string $search = ''): array
    {
        return (new static($customer, $search))->toSlot();
    }

    public static function query(string $search = ''): Collection
    {
        return Company::query()
            // A number beside the name, so two companies with similar names are
            // told apart by the one fact that distinguishes them here. Counted
            // in SQL rather than by loading the customers — this is a list.
            ->withCount('customers')
            ->when(
                filled($search),
                fn ($query) => Unaccented::contains($query, 'name', $search),
            )
            ->orderBy('name')
            ->limit(static::SHOWN)
            ->get();
    }

    /**
     * Whether the typed name is worth offering to create.
     *
     * Not "the list came back empty": somebody typing "Acme" while "Acme
     * Serviços" exists gets a match and still means a different company. What
     * rules the offer out is an *exact* company of that name — asked of the
     * database in the very terms the attach resolves in, rather than scanned
     * off the listed rows, which are capped and could leave the exact match on
     * the other side of the cap.
     */
    public function canCreate(): bool
    {
        // Memoized because the view asks twice — once to draw the row and once
        // to decide whether the empty state above it is the truth.
        return $this->canCreate ??= filled($this->search)
            && ! Unaccented::equals(Company::query(), 'name', $this->search)->exists();
    }

    public function render()
    {
        return view('customers.partials.company-options', ['slotId' => static::SLOT_ID]);
    }
}
