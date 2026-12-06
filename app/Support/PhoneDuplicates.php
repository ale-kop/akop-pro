<?php

namespace App\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * The three queries behind "one phone line, one customer record".
 *
 * Extracted from `akop:phone-duplicates` when the weekly digest needed the same
 * counts. The alternative was a second copy of the SQL, which is the one thing
 * that must not happen here: the `FOLD` expression below mirrors
 * `PhoneNumber::variants()`, and two copies drifting apart would not produce an
 * error — they would produce two different answers to "is the data whole", and
 * whichever one somebody happened to read would look authoritative.
 *
 * It reads on `pgsql_migrations`, the owner connection, for the reason the
 * command already documents: RLS would otherwise show only the reader's own
 * organization and report a clean database by hiding everything. Nothing here
 * writes, and nothing here decides — the command reports and the digest counts.
 */
class PhoneDuplicates
{
    /**
     * Mirrors `PhoneNumber::variants()`: 55 + two-digit area code + a ninth
     * digit + eight digits is the one shape that folds. Written out in SQL
     * because grouping millions of rows is what the database is for — and only
     * here, in read-only code that can be corrected in a normal commit, never
     * inside a migration.
     */
    private const FOLD = "regexp_replace(whatsapp_number, '^55(\\d{2})9(\\d{8})$', '55\\1\\2')";

    /**
     * Customers stored twice under the *same* spelling — what makes
     * `CREATE UNIQUE INDEX` abort. Customers only, here and in `split()`: a
     * colleague is a thread under every teammate who talks to them, one per
     * owner by design, and that is no duplicate.
     *
     * @return array<int, object>
     */
    public function blocking(): array
    {
        return $this->db()->select('
            SELECT organization_id, whatsapp_number, count(*) AS n, array_agg(id ORDER BY id) AS ids
            FROM customers
            WHERE kind = \'customer\' AND whatsapp_number IS NOT NULL AND deleted_at IS NULL
            GROUP BY 1, 2 HAVING count(*) > 1 ORDER BY 1');
    }

    /**
     * One line split across both Brazilian spellings — a different string to
     * Postgres, so the index is created without complaint and the two records go
     * on existing side by side. A different problem from `blocking()`, which is
     * why they are never summed into one number.
     *
     * @return array<int, object>
     */
    public function split(): array
    {
        return $this->db()->select('
            SELECT organization_id, '.self::FOLD.' AS line, count(*) AS n,
                   array_agg(id ORDER BY id) AS ids,
                   array_agg(DISTINCT whatsapp_number) AS spellings
            FROM customers
            WHERE kind = \'customer\' AND whatsapp_number IS NOT NULL AND deleted_at IS NULL
            GROUP BY 1, 2 HAVING count(DISTINCT whatsapp_number) > 1 ORDER BY 1');
    }

    /**
     * One handset paired to more than one salesperson — assistant commands then
     * follow whichever row is oldest.
     *
     * @return array<int, object>
     */
    public function sellers(): array
    {
        return $this->db()->select('
            SELECT '.self::FOLD.' AS line, count(*) AS n,
                   array_agg(id ORDER BY id) AS ids,
                   array_agg(organization_id ORDER BY id) AS organizations,
                   array_agg(whatsapp_number ORDER BY id) AS spellings
            FROM users
            WHERE whatsapp_number IS NOT NULL
            GROUP BY 1 HAVING count(*) > 1 ORDER BY 1');
    }

    public function customersCarryingANumber(): int
    {
        return (int) $this->db()->selectOne('
            SELECT count(*) AS n FROM customers
            WHERE kind = \'customer\' AND whatsapp_number IS NOT NULL AND deleted_at IS NULL')->n;
    }

    public function connection(): Connection
    {
        return $this->db();
    }

    private function db(): Connection
    {
        return DB::connection('pgsql_migrations');
    }
}
