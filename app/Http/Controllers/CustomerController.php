<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateCustomerRequest;
use App\Models\Customer;
use App\Models\DealStage;
use App\View\Components\Customers\ContactActions;
use App\View\Components\Customers\CustomerList;
use App\View\Components\Customers\IdentityBar;
use App\View\Components\Customers\Timeline;
use Illuminate\Http\Request;

/**
 * The organization's real customers — the screen that consumes what the
 * WhatsApp webhook records.
 *
 * Isolation between organizations comes from BelongsToOrganization's global
 * scope plus RLS: a customer from another tenant is not found by route binding
 * and becomes a 404 before reaching here.
 */
class CustomerController extends Controller
{
    public function index(Request $request)
    {
        if ($request->wantsJson()) {
            return response()->json([
                'updatableSlots' => [CustomerList::slot()],
            ]);
        }

        return view('customers.index', [
            'stages' => DealStage::ordered()->pluck('name', 'id'),
            'filterSearch' => $request->input('filter.search', ''),
            'filterStage' => $request->input('filter.stage', ''),
        ]);
    }

    /**
     * The customer palette as a dialog, for #customer-palette — what the
     * menu's "Clientes" and ⌘K open on any screen. Its searches go to
     * `index`, which answers them with the list slot.
     */
    public function palette()
    {
        return response()->json([
            'content' => view('customers.panels.palette', [
                'stages' => DealStage::ordered()->pluck('name', 'id'),
            ])->render(),
        ]);
    }

    /**
     * A customer's address. There is no page of a customer: this is the list
     * with that customer's panel already open, drawn by the server — so the
     * link works pasted into WhatsApp or opened in a new tab, and an
     * `#interaction-…` anchor (Timeline::historyLink()) is found inside the
     * panel. In the app, a link to a customer opens the same panel over the
     * screen it was pressed on instead (x-customers.link).
     *
     * As JSON it is what the timeline's filters ask for, and they get the
     * timeline back.
     */
    public function show(Request $request, Customer $customer)
    {
        if ($request->wantsJson()) {
            return response()->json([
                'updatableSlots' => [Timeline::slot($customer)],
            ]);
        }

        // The query string here is the timeline's, not the list's.
        return view('customers.index', [
            'stages' => DealStage::ordered()->pluck('name', 'id'),
            'filterSearch' => '',
            'filterStage' => '',
            'customer' => $this->loadProfile($customer),
        ]);
    }

    /**
     * A customer, for the side panel over whatever screen opened it. A
     * colleague thread opens here too: what the panel shows of it is its
     * agenda and its activity, and the policy below is the one that reaches a
     * thread only for its owner.
     */
    public function panel(Customer $customer)
    {
        $this->authorize('view', $customer);

        return response()->json([
            'content' => view('customers.panels.profile', [
                'customer' => $this->loadProfile($customer),
            ])->render(),
        ]);
    }

    /**
     * One field at a time, from the customer's panel — see `UpdateCustomerRequest` for why `whatsapp_number` is the
     * only one that needed rules beyond a length.
     */
    public function update(UpdateCustomerRequest $request, Customer $customer)
    {
        $this->authorize('sell', $customer);

        $data = $request->validated();
        $customer->update($data);

        // One inline edit is one field, so the first key is the field — and
        // `null` when a request carries nothing this action accepts.
        $field = array_key_first($data);

        return response()->json([
            'message' => 'Alterações salvas.',
            // What actually got stored, which is not always what was typed:
            // "+55 20 98123-4567" is saved as digits. Without this the field
            // would go on showing the typed spelling until a reload.
            'inlineValue' => $field ? (string) $customer->{$field} : null,
            // The header's copy of the name and the facts, and the chat link
            // built from the number: each repeats a field edited here.
            'updatableSlots' => [
                IdentityBar::slot($customer),
                ContactActions::slot($customer),
            ],
        ]);
    }

    /**
     * The palette's preview pane: contact, deals, summary — none of which a
     * colleague thread has, so its row draws its own pane and never asks.
     */
    public function preview(Customer $customer)
    {
        $this->authorize('sell', $customer);

        return response()->json([
            'content' => view('customers.panels.preview', [
                'customer' => $customer->load(['assignedTo:id,name', 'company:id,name', 'latestReadConversationInsight', 'media']),
            ])->render(),
        ]);
    }

    /**
     * What the customer panel reads, server-drawn or fetched alike.
     * A single model fetched by route binding, so strict mode would not catch
     * a relation left out here (AGENTS.md) — the list is the one place to add it.
     */
    private function loadProfile(Customer $customer): Customer
    {
        return $customer->load(['assignedTo:id,name', 'company:id,name', 'latestConversationInsight', 'latestReadConversationInsight']);
    }
}
