<?php

namespace App\Actions\Assistant\Commands;

use App\Models\Customer;
use App\Models\User;
use App\Support\Assistant\Reply;
use App\Support\WhatsApp\PhoneNumber;

/**
 * "Qual o telefone da Ana?" — the cheapest and probably most-used question
 * there is. No AI beyond the classification, no generation, one row read.
 */
class ContactCommand implements AssistantCommand
{
    public function handle(User $seller, ?Customer $customer, ?string $words = null): string
    {
        $lines = ["*{$customer->name}*"];

        // Cargo and company read as one fact about where this person sits —
        // "Head de Growth — Acme" — and either half stands on its own.
        $heading = collect([$customer->job_title, $customer->company?->name])
            ->filter()
            ->join(' — ');

        if (filled($heading)) {
            $lines[] = $heading;
        }

        // Counted rather than recomputed below: the heading is one line or
        // none, and asking the same question twice is how the two answers
        // drift apart.
        $headingLines = count($lines);

        $lines[] = '';

        foreach ([
            'Telefone' => $customer->phone ? PhoneNumber::display($customer->phone) : null,
            'WhatsApp' => $customer->whatsapp_number ? PhoneNumber::display($customer->whatsapp_number) : null,
            'E-mail' => $customer->email,
            'LinkedIn' => $customer->linkedin_url,
        ] as $label => $value) {
            if (filled($value)) {
                $lines[] = "{$label}: {$value}";
            }
        }

        // Everything after the name came back empty — say that rather than send
        // a heading with nothing under it.
        if (count(array_filter($lines)) <= $headingLines) {
            return Reply::compose([
                "Não tenho nenhum contato cadastrado do {$customer->name} ainda.",
            ], $customer);
        }

        return Reply::compose($lines, $customer);
    }
}
