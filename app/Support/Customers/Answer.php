<?php

namespace App\Support\Customers;

/**
 * What the record had to say about a question somebody asked.
 *
 * `found` is the field that earns this a class of its own instead of a string.
 * "A Ana não comentou o preço em nenhuma mensagem" and "A Ana achou caro" are
 * both answers, and only one of them is a fact about the customer — flattening
 * them into one paragraph is how the second kind gets repeated back to the
 * customer as though the record said it.
 */
final class Answer
{
    public function __construct(
        public readonly string $text,
        /** Whether the record actually answered the question. */
        public readonly bool $found = false,
        /** The message the answer rests on, when it rests on one. */
        public readonly ?int $interactionId = null,
    ) {}
}
