<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Support\Str;

/**
 * Matches `User`'s own e-mail mutator, but ahead of it.
 *
 * Two halves, and the second is the one this trait was originally missing.
 *
 * **Writing.** A `unique` rule compares the *submitted* value against the
 * column, so without this a request carrying `Ana@empresa.example` would pass
 * validation against a stored `ana@empresa.example` and only fail later, on the
 * database's own `LOWER(email)` index, as an unhandled exception instead of a
 * validation message.
 *
 * **Reading.** Every lookup by address — `Auth::validate()`, the password
 * broker, the join and invitation lookups — compares the submitted string to the
 * column with a plain `where`, which knows nothing about case. The mutator does
 * not help here: it normalizes what gets *assigned to a model*, never what goes
 * into a query's bindings. So the stored address is always lowercase and the
 * submitted one is whatever was typed, and the two stop matching the moment
 * somebody capitalizes a letter.
 *
 * That half fails quietly, which is why it went unnoticed: recovery answers
 * `passwords.sent` whether or not an account was found (see
 * `ForgotPasswordController`), so `Recuperar senha` with a capital letter
 * reported success and sent nothing at all.
 */
trait NormalizesEmail
{
    protected function prepareForValidation(): void
    {
        if ($this->has('email')) {
            $email = trim((string) $this->input('email'));

            // Blank is no address, never an empty one: `''` would be stored as
            // an address, and two of them collide on the `LOWER(email)` index.
            $this->merge(['email' => $email === '' ? null : Str::lower($email)]);
        }
    }
}
