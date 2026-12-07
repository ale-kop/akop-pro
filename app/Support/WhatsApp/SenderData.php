<?php

namespace App\Support\WhatsApp;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What a WhatsApp sender wrote, on its way into the database.
 *
 * The sender's phone chooses the text, the file name and the profile name, and
 * messages arrive in batches: one value PostgreSQL refuses must cost that
 * message, never the ones beside it, which may be another customer's. Both
 * channels go through here — Meta's webhook and the direct connection.
 */
class SenderData
{
    /**
     * PostgreSQL stores no NUL: a text column cuts the value there, and the
     * expression indexes over `metadata` refuse the whole row. No message
     * needs one, so it goes and the message stays.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function withoutNulBytes(array $data): array
    {
        array_walk_recursive($data, function (&$value) {
            $value = is_string($value) ? str_replace("\0", '', $value) : $value;
        });

        return $data;
    }

    /**
     * Runs one message's write, and answers `$refused` when the database
     * refuses a value in it (SQLSTATE class 22, "data exception").
     *
     * Only that. A database that is down or a deadlock says nothing about the
     * message, so it still throws and the batch is read again.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @param  string  $where  which channel and line, for the report — never the message
     * @return T
     */
    public static function write(Closure $write, string $where, mixed $refused = null): mixed
    {
        try {
            // Inside somebody's transaction a refused statement aborts all of
            // it, so it gets a savepoint. Outside one it gets nothing: the jobs
            // dispatched here must not run ahead of a commit.
            return DB::transactionLevel() > 0 ? DB::transaction($write) : $write();
        } catch (QueryException $e) {
            if (! str_starts_with((string) $e->getCode(), '22')) {
                throw $e;
            }

            // Never the exception itself: its message carries the bindings,
            // which are the words of somebody's conversation.
            report(new RuntimeException("WhatsApp message refused by the database on {$where} (SQLSTATE {$e->getCode()})"));

            return $refused;
        }
    }
}
