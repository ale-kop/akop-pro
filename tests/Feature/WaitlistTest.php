<?php

namespace Tests\Feature;

use App\Models\WaitlistEntry;
use App\Support\Tenancy;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The only write a stranger can make: the landing page's waiting list, open to
 * anyone with the URL and no session behind it.
 *
 * `waitlist_entries` is deliberately outside the tenancy — whoever signs up here
 * has no organization yet, and inventing one for them would be inventing a
 * customer. That is why nothing in this class enters a tenant.
 */
class WaitlistTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_a_visitor_joins_the_list(): void
    {
        Tenancy::forget();

        $this->postJson(route('waitlist.store'), [
            'name' => 'Joana',
            'email' => 'joana@example.com',
        ])
            ->assertOk()
            ->assertJsonPath('type', 'success');

        $entry = WaitlistEntry::firstWhere('email', 'joana@example.com');

        $this->assertModelExists($entry);
        $this->assertSame('Joana', $entry->name);
    }

    /**
     * The list is read as "people waiting", one line per person. A second
     * submission — the same visitor coming back to the landing page — must not
     * become a second line, and the message says so in the visitor's words.
     */
    public function test_the_same_email_does_not_join_twice(): void
    {
        Tenancy::forget();

        $payload = ['name' => 'Joana', 'email' => 'joana@example.com'];

        $this->postJson(route('waitlist.store'), $payload)->assertOk();

        $this->postJson(route('waitlist.store'), $payload)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Este e-mail já está na nossa lista de espera.');

        $this->assertSame(1, WaitlistEntry::where('email', 'joana@example.com')->count());
    }

    public function test_it_refuses_an_entry_without_a_name_or_with_a_malformed_email(): void
    {
        Tenancy::forget();

        $this->postJson(route('waitlist.store'), ['email' => 'joana@example.com'])
            ->assertStatus(422);

        $this->postJson(route('waitlist.store'), ['name' => 'Joana', 'email' => 'nao-e-email'])
            ->assertStatus(422);

        $this->assertSame(0, WaitlistEntry::count());
    }

    /**
     * The endpoint is public, unauthenticated and writes a row — exactly the
     * shape somebody scripts to fill the table. `throttle:10,1` is the only thing
     * standing there, and it is declared on the route, which makes it the kind of
     * protection that disappears in a refactor without anything failing.
     *
     * The rejected requests are counted too: the limiter runs before validation,
     * so hammering the endpoint with garbage does not buy extra attempts.
     */
    public function test_it_stops_answering_after_ten_attempts_in_a_minute(): void
    {
        Tenancy::forget();

        foreach (range(1, 10) as $i) {
            $this->postJson(route('waitlist.store'), [
                'name' => 'Pessoa '.$i,
                'email' => "pessoa{$i}@example.com",
            ])->assertOk();
        }

        $this->postJson(route('waitlist.store'), [
            'name' => 'Décima primeira',
            'email' => 'decima-primeira@example.com',
        ])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Muitas requisições. Tente novamente em instantes.');

        // The one that was turned away did not land.
        $this->assertSame(10, WaitlistEntry::count());
    }

    /**
     * The limit counts requests, not successful ones — otherwise a script would
     * get unlimited tries just by sending invalid payloads.
     */
    public function test_rejected_attempts_count_against_the_limit(): void
    {
        Tenancy::forget();

        foreach (range(1, 10) as $i) {
            $this->postJson(route('waitlist.store'), ['name' => 'Sem e-mail '.$i])
                ->assertStatus(422);
        }

        $this->postJson(route('waitlist.store'), [
            'name' => 'Joana',
            'email' => 'joana@example.com',
        ])->assertStatus(429);

        $this->assertSame(0, WaitlistEntry::count());
    }
}
