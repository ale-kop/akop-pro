{{--
    The company picker — `#main-modal`'s content, opened from the fact line.

    This used to be a text field. Typing the name is what got the column
    filled in the first place (an id picked from a list is not a decision
    anybody makes mid-call), but a typed name has one failure with no symptom:
    a slip of the finger creates a company, silently, and from then on that
    customer sits alone at a spelling of a name that already existed.

    So the picker keeps the typing and moves the creating: what is typed is a
    *search*, the answer is a list of rows that exist, and making a new one is
    a separate thing somebody chooses at the bottom of that list, named and in
    their own words. The two are one keystroke apart and no longer one typo
    apart.
--}}
<x-dialog-header>
    @if ($customer->company)
        {{ $customer->company->name }} <span class="font-normal text-body">(empresa atual)</span>
    @else
        Escolha ou crie a empresa
    @endif
</x-dialog-header>

<div class="px-5 pb-3 pt-4">
    {{-- Not a filter form: `data-ak-filters` writes the terms into the address
         bar (history.replaceState), and this search belongs to a modal over a
         customer — the URL it would rewrite is the customer's. --}}
    <x-forms.input
        icon="magnifying-glass"
        placeholder="Busque na lista OU digite o nome para criar uma nova"
        autocomplete="off"
        aria-label="Busque na lista OU digite o nome para criar uma nova"
        data-ak-company-picker="{{ route('customers.company.options', $customer) }}"
    />
</div>

{{-- What every row in the list posts through. One form for all of them: the
     row carries *which* company in its own `data-ak-action`, so the body is
     the same for each and a form per row would be a hundred copies of a CSRF
     token. --}}
<form id="customer-company-form">
    @csrf
    @method('PUT')
</form>

<div class="max-h-[50vh] overflow-y-auto px-5 pb-5">
    <x-customers.company-options :customer="$customer" />
</div>
