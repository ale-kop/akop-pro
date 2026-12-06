<?php

namespace Tests\Feature;

use ReflectionClass;
use SplFileInfo;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * An address is stored lowercase and submitted however it was typed.
 *
 * `User`'s e-mail mutator normalizes what is assigned to a model; it cannot
 * touch what goes into a query's bindings, so every lookup by address —
 * `Auth::validate()`, the password broker, the join and invitation lookups — compares
 * the raw submission against a lowercase column with a `where` that knows
 * nothing about case. `NormalizesEmail` on the form request is the one place
 * that gap is closed, and it is opt-in.
 *
 * This class exists because forgetting it makes no noise. Recovery answers
 * `passwords.sent` whether or not an account matched, on purpose (see
 * `ForgotPasswordController`), so `ForgotPasswordRequest` without the trait
 * reported success and sent nothing — for months, to anybody whose keyboard or
 * password manager capitalized a letter. Nothing in the log, nothing in Flare,
 * a green suite: `PasswordResetTest` submitted `$user->email`, which is already
 * lowercase, so it asserted the one casing that could never fail.
 *
 * A missing trait is not reviewable and a list with reasons is, so every
 * request carrying an `email` rule either normalizes or is named below.
 */
class EmailNormalizationContractTest extends TestCase
{
    /**
     * The requests whose `email` is somebody's *contact detail* rather than the
     * key an account is found by. Lowercasing one would rewrite what a
     * salesperson typed into a customer's record, which is a product decision
     * and not this invariant's business — nothing looks a customer up by
     * address.
     */
    private const CONTACT_DETAILS_NOT_ACCOUNT_KEYS = [
        'App\Http\Requests\UpdateCustomerRequest' => 'the customer\'s own e-mail, shown back as typed; nothing resolves a customer by it',
    ];

    public function test_every_request_that_takes_an_email_normalizes_it(): void
    {
        $offenders = [];

        foreach ($this->requestsTakingAnEmail() as $class => $source) {
            if (array_key_exists($class, self::CONTACT_DETAILS_NOT_ACCOUNT_KEYS)) {
                continue;
            }

            if (! str_contains($source, 'use NormalizesEmail;')) {
                $offenders[] = $class;
            }
        }

        sort($offenders);

        $this->assertSame([], $offenders, implode("\n", [
            'These requests accept an `email` and do not normalize it, so an address typed',
            'with a capital letter will not match the lowercase column it is compared against.',
            'Add `use NormalizesEmail;` — or, if the field is a contact detail rather than the',
            'key an account is found by, name it in CONTACT_DETAILS_NOT_ACCOUNT_KEYS with why.',
        ]));
    }

    /**
     * The excused list decays the moment one of its entries stops taking an
     * e-mail — and an entry nobody notices is stale is how the next real
     * offender gets waved through under an old name.
     */
    public function test_the_excused_requests_still_exist_and_still_take_an_email(): void
    {
        $found = $this->requestsTakingAnEmail();

        foreach (self::CONTACT_DETAILS_NOT_ACCOUNT_KEYS as $class => $reason) {
            $this->assertArrayHasKey(
                $class,
                $found,
                "{$class} is excused from normalizing an e-mail it no longer takes — drop it from the list.",
            );

            $this->assertNotEmpty($reason, "{$class} is excused with no reason given.");
        }
    }

    /**
     * Read from source rather than from `rules()`: a form request is built
     * against a live request, and instantiating three dozen of them to ask each
     * one a question this answers exactly as well is a scan that breaks on the
     * first rule set that reads the route.
     *
     * `'email' =>` and not `'email'` alone, so that `email_confirmation`, the
     * `email.unique` message override and a stray `'email'` inside a `mimes:`
     * list are not mistaken for a rule.
     *
     * @return array<class-string, string>
     */
    private function requestsTakingAnEmail(): array
    {
        $found = [];

        foreach (Finder::create()->files()->name('*.php')->in(app_path('Http/Requests')) as $file) {
            /** @var SplFileInfo $file */
            $class = 'App\\Http\\Requests\\'.str_replace(
                ['/', '.php'],
                ['\\', ''],
                $file->getRelativePathname(),
            );

            if (! class_exists($class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }

            $source = file_get_contents($file->getRealPath());

            if (preg_match('/[\'"]email[\'"]\s*=>\s*\[/', $source)) {
                $found[$class] = $source;
            }
        }

        $this->assertNotEmpty($found, 'No form requests with an e-mail rule were found — the scan is looking in the wrong place.');

        return $found;
    }
}
