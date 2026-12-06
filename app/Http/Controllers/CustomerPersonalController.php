<?php

namespace App\Http\Controllers;

use App\Actions\LinkedDevice\MarkChatPersonal;
use App\Models\Customer;
use App\View\Components\Customers\Timeline;

/**
 * "É pessoal": takes a chat the direct connection wrote out of the CRM, from the customer's
 * own screen. Only the seller whose WhatsApp it came from can, because only
 * their rows are touched (MarkChatPersonal).
 */
class CustomerPersonalController extends Controller
{
    public function store(Customer $customer, MarkChatPersonal $markPersonal)
    {
        $this->authorize('update', $customer);

        $deleted = $markPersonal->handle($customer, request()->user());
        // `visibleTo`: the row may be the seller's colleague thread, which the
        // customer scope would hide and so report as deleted when it is not.
        $gone = ! Customer::visibleTo(request()->user())->whereKey($customer->id)->exists();

        return response()->json($gone ? [
            'message' => 'Conversa pessoal removida do AKOP Pro. Nada mais desse número vai entrar.',
            'redirect' => route('customers.index'),
        ] : [
            'message' => "{$deleted} mensagem(ns) pessoal(is) removida(s). Nada mais desse número vai entrar pelo seu WhatsApp.",
            'updatableSlots' => [Timeline::slot($customer)],
        ]);
    }
}
