<?php

namespace App\View\Components\Companies;

use App\Models\Company;
use App\Support\Search\Unaccented;
use App\View\Components\Concerns\Renderable;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

/**
 * The list on `/empresas`, as a slot — so creating one from the form at the
 * bottom of that page redraws the list without a reload, the same way the
 * customer's deals do.
 */
class Index extends Component
{
    use Renderable;

    public const SLOT_ID = 'companies-index-slot';

    /**
     * The most companies one page lists.
     *
     * The same ceiling `CustomerList` uses, and it exists for the same reason:
     * a list is read, not paged through, and two hundred rows is already past
     * where anybody scrolls. It will need paging on the day an organization
     * actually keeps that many.
     */
    public const SHOWN = 200;

    public Collection $companies;

    public function __construct(?Collection $companies = null, public string $search = '')
    {
        $this->companies = $companies ?? static::query($search);
    }

    public static function slot(string $search = ''): array
    {
        return (new static(search: $search))->toSlot();
    }

    public static function query(string $search = ''): Collection
    {
        return Company::query()
            // `withCount` rather than loading the customers: the row shows a
            // number, and hydrating every customer of every company to count
            // them is the N+1 this project's own rule is about.
            ->withCount('customers')
            ->when(
                filled($search),
                // Accents are not part of the question: somebody typing
                // "Sao Paulo Servicos" means "São Paulo Serviços".
                fn ($query) => Unaccented::contains($query, 'name', $search),
            )
            ->orderBy('name')
            ->limit(static::SHOWN)
            ->get();
    }

    public function render()
    {
        return view('companies.partials.list', ['slotId' => static::SLOT_ID]);
    }
}
