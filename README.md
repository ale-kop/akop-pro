# AKOP Pro

AKOP Pro is the CRM that updates itself from the seller's WhatsApp: you talk, it records.
It reads sales conversations and turns them into deals, tasks and promises, for Brazilian salespeople (the interface is in Portuguese).

**License:** MIT, see [`LICENSE`](LICENSE). The name and the logo are not
covered by it ([`TRADEMARKS.md`](TRADEMARKS.md)). The hosted version is at
[akop.pro](https://akop.pro).

**Self-hosting works but is not supported.** The code is the one that runs
akop.pro, with nothing held back, and [Deploying](#deploying) says what a
server needs. Nobody answers questions about running your own copy, and the
Cloud API channel needs a Meta app and a WhatsApp Business account of your own.

### Quick start

You need PHP 8.5, PostgreSQL 15 or later, Redis and Node 24.

```bash
createdb akop_pro
composer dev:db           # the two roles RLS needs: owner and application user
composer setup            # install, .env, key, migrations, assets
php artisan db:seed       # demo organizations and customers
composer dev              # server, queue, logs and Vite
```

To sign in with a password, set `SUPERADMIN_DOMAINS` in `.env` to your e-mail's
domain and run `php artisan akop:setup --account-only`. The AI features need
`ANTHROPIC_API_KEY` (and `OPENAI_API_KEY` for transcription). Tests:
`composer test:db` once, then `composer test` and `npm test`.

The main capability is understanding the customer:
  * their history, wants, how to talk to them, how they buy, how to approach a follow up, etc.
    * every other feature, current or future, must branch out from this understanding or orbit around it.    

---

## Where we stopped

Threads paused on purpose. Each one's reasoning — what was
decided, where to touch, what "done" looks like and the trap that will bite —
is a spec of its own under [`docs-and-specs/`](docs-and-specs/); what belongs here is only which
are live and why somebody would pick one up today.

**Keep this list short, and keep it to links.** An item that closes comes off
this list, and its spec is deleted once what the code keeps doing is written into
the section documenting that feature. This is where work is *paused*, never
where it is catalogued — [Planned improvements](#planned-improvements) is the
catalogue and [What the product answers](#what-the-product-answers-and-what-it-does-not)
is the map of what does not exist yet at all.

1. **[What the scan writes to the agenda](docs-and-specs/scan-entry-quality.md)** —
   the next front, and the gate for any new notice. Its visits and meetings half is
   [a spec of its own](docs-and-specs/scan-appointments.md), built and deployed, waiting for its after-audit.
2. **[Proactive notices](docs-and-specs/proactive-notices.md)** — live; "What is
   left" holds the reading of the numbers from 2026-11-22.
3. **[Billing](docs-and-specs/billing.md)** — priced per connected WhatsApp
   number, nothing charged yet. No seats, no billing on
   `cost_micros`. `usage_events.user_id` names the seller; older rows a queue
   ran carry a null. Checkout is what is open.

---

## What the product answers, and what it does not

The coverage map: the questions a salesperson or a manager would put to a system
like this one, each marked with what AKOP Pro answers **today** and what a gap
would be worth building.

**This is a map, not a plan.** It says what exists and roughly what the missing
pieces are worth; it deliberately carries no design, no schema and no estimate.
Anything with an actual decision behind it — built, rejected, or blocked — lives
in its own section and is linked from the row, and work that is *paused* lives in
[Where we stopped](#where-we-stopped). Keep the three apart: a row here that
grows a paragraph belongs somewhere else.

Ratings are **worth building**, not urgency or effort:

| | |
|---|---|
| ⭐ | decided against, or it undoes something the product deliberately does not do |
| ⭐⭐ | real, but the wrong product or the wrong stage for it |
| ⭐⭐⭐ | worth doing, and something else has to be true first (data, volume, a manager) |
| ⭐⭐⭐⭐ | worth doing, small, and nothing blocks it |
| ⭐⭐⭐⭐⭐ | the product lies or stays silent without it |

Status is `✅` built, `🟡` partly, `❌` absent.

### The questions

| Question | Today | Where | Worth |
|---|---|---|---|
| Which conversations did the customer speak in last with nobody answering? | ✅ | `ScanPendingRequests` → `PendingRequestService`, every 10 min → the agenda. See [The request nobody answered](#the-request-nobody-answered) | ⭐⭐ for a deterministic SQL list beside the read one |
| Which promises are coming due or already past? | ✅ | `AgendaEntryKind::Promise`, written from the customer's own words with the sentence that proves it; read out by the 07:00 digest | — |
| Which negotiations went cold? | ✅ | `DashboardOverviewService::needsFollowUp()` (7 days), `DealStage::stale_after_days` per step, `deals:ask-closings` | ⭐⭐ for falling cadence, which nothing derives |
| How much money is sitting in them? | ❌ | Nothing on the home sums it any more (the pipeline tile was removed as not a useful figure); deals still carry `value_cents` with its `DealValueSource` | ⭐⭐⭐ — the blocker is that few deals carry a confirmed value, not the query |
| What has been agreed with this customer so far? | ✅ | `ConversationInsightService`'s rolling summary + the promises and tasks, each carrying its quote | — |
| Which objections recur, and which answers closed? | 🟡 | Objections are per customer ("Atenção" highlights, `conversation_highlights`); nothing aggregates them across the organization or ties them to won deals | ⭐⭐⭐ — gated on won/lost history existing at all |
| What did this customer ask for, refuse, complain about? | ✅ | Highlights ("Destaques": `conversation_highlights`), the read's `topics` / `tone`, plus the timeline | — |
| Who else decides with them? | ❌ | — | ⭐⭐⭐ one more key on a prompt that already runs — near-zero marginal cost |
| Which competitor was named, and in what context? | ❌ | — | ⭐⭐⭐⭐ same call as the row above; it is what most changes an approach |
| Who promised a discount or a deadline outside policy? | ❌ | There is no model of "policy" to compare against | ⭐⭐ |
| Who is moving a customer to their personal number, or asking for their own PIX? | ❌ | — | ⭐⭐⭐ a strong story for the person who signs, and the wrong stage for it while organizations are one salesperson each |
| Which customers are angry enough to escalate? | ❌ | `tone` is descriptive and deliberately not an alarm | ⭐⭐ false positives are expensive here, and the salesperson already knows |
| Who is in the repurchase cycle? | ❌ | — | ⭐⭐⭐ needs accumulated `Won` deals |
| What is the summary before I call? | ✅ | "Quem é o cliente" (the conversation read), the recommendation, and `briefing <name>` on WhatsApp | — |

### What it does

| Behaviour | Today | Where | Worth |
|---|---|---|---|
| Warns the salesperson on WhatsApp that a promise is due | ✅ | `assistant:daily-digest`, 07:00, one template message | — |
| Warns a manager that a valuable conversation is stalled | ❌ | Nothing in the app notifies a manager about anything | ⭐⭐⭐ |
| Has a follow-up draft ready, with context | ✅ | `Recommendation::opening` — on the customer screen and in the WhatsApp reply | — |
| One tap sends it | ✅ | A `wa.me` deep link carrying the opening as prefilled text: `Customer::whatsappUrl()`, the panel, and `NextStepCommand::sendLink()`. **The salesperson's own app does the sending** — see [Replying to a customer from inside AKOP Pro is not the plan](#replying-to-a-customer-from-inside-akop-pro-is-not-the-plan) for why a Send button is the one shape this must not take | — |
| Fires an approved template once the 24h window closed | ❌ | Same decision as above, plus per-organization template approval and a per-message cost | ⭐ |
| Escalates to a manager | ❌ | — | ⭐⭐ |
| Fills the CRM by itself | ✅ | `RecordDealFromConversation` opens the negócio on the first step with a title and an `Extracted` value; the webhook writes the contact; the scan writes tasks and promises with dates | — |
| Extracts a structured order (item, quantity, address, payment, document) | ❌ | — | ⭐⭐ that is order-taking, a different product |
| Puts a meeting on the agenda when one is agreed | 🟡 | The scan writes only `Task` and `Promise`; an `Event` exists only when the salesperson dictates one | ⭐⭐⭐⭐ the datetime is already in the reading |
| Writes who the customer is before a conversation is resumed | ✅ | `AnalyzeConversationHistory`, on its own after each conversation | — |
| Records whether the follow-up went out and whether the customer replied | 🟡 | Both sides are in `interactions`. Closing an entry is one message — `concluir`, see [Closing one](#closing-one--the-write-that-never-drafts) — but it is still a person's act: the scan closing what it opened is [decided against](#letting-the-scan-close-what-it-opened-is-not-the-plan) | ⭐⭐⭐ for the *reminder* that follows from that decision ("isso ainda está em aberto?"), never an inference |
| Sends the daily summary of what needs action | ✅ | `assistant:daily-digest` | — |
| Sends the manager's weekly report | ❌ | `akop:weekly-digest` is AKOP Pro's **own** operations report — cost, queues, duplicates — and is not this | ⭐⭐⭐ |

### The minimum loop

> Detect a promise coming due and a conversation gone quiet → warn → have the
> draft ready → one tap sends → record the reply.

| Step | Today |
|---|---|
| Detect | ✅ `ScanPendingRequests` |
| Warn | ✅ `assistant:daily-digest` |
| Draft ready | ✅ `Recommendation::opening` |
| One tap sends | ✅ the `wa.me` deep link |
| Record the reply | 🟡 `concluir` — the person marks it, in one message |

All five stand. The last one is deliberately half a step short: the assistant
asks and a person answers, because
[the scan closing what it opened](#letting-the-scan-close-what-it-opened-is-not-the-plan)
would trade a visible wrong entry for an invisible missing one. What is worth
measuring next is whether people actually mark them — if not, the move is a
reminder, never an inference.

---

## Stack

- **Backend:** Laravel 13+, PostgreSQL (production and tests)
- **Frontend:** Blade templates, Vanilla JS (no jQuery), Tailwind CSS 4+
- **Build:** Vite 8
- **AI:** Anthropic via `laravel/ai` — Sonnet 5.5 for what a salesperson reads,
  Haiku 5.5 for the classifier and the background analyses; provider, model
  and effort per feature (`config/services.php`, listed in `.env.example`);
  transcription is the one step that cannot be Anthropic and defaults to
  OpenAI `gpt-4o-transcribe`
- **Auth:** Laravel session guard (web)

---

## Deploying

A server running AKOP Pro needs five things. Each has a section of its own below,
and the files under `deploy/` carry `__PLACEHOLDERS__` for the paths and users
of your own machine.

1. **PostgreSQL with two roles**: one that owns the schema and runs the
   migrations, and one the application connects as, which the RLS policies
   apply to ([PostgreSQL setup (deployment)](#postgresql-setup-deployment)).
   `composer dev:db` scripts the same arrangement for a development machine.
2. **Redis**, for the queue and the cache.
3. **The queue workers**, two lanes under Supervisor
   (`deploy/supervisor/akop-pro-queue.conf`, see [Background work](#background-work)).
4. **The scheduler**: one crontab line running `schedule:run` every minute, as
   the user php-fpm runs as.
5. **Optionally, the direct connection**: the sidecar in `direct-connection/`,
   under its own OS user with egress through a proxy
   ([The direct connection](#the-direct-connection-the-linked-device-sidecar)).
   Read the risk section of `direct-connection/README.md` before turning it on.

`Envoy.blade.php` deploys over SSH and reads where from the deploying machine's
environment: `ENVOY_HOST`, `ENVOY_APP_DIR`, and for the direct connection
`ENVOY_DIRECT_DIR` and `ENVOY_DIRECT_USER` (`ENVOY_APP_USER` defaults to
`www-data`). `envoy run deploy` ships the application; `--direct` also updates
the sidecar. A fork sets `ENVOY_REPOSITORY` too.

### Root stays out of the app's folder

The deploy's SSH session is root, and the app's folder belongs to the user
php-fpm runs as. So whoever breaks into the app can rewrite anything in it, and
anything root runs, reads as configuration or writes there hands them the
machine. Four rules keep the two apart, and `DeployScriptTest` holds the ones
that live in this repository:

- **Root runs nothing from that folder**: not artisan, Composer or npm, and not
  git or a coding agent either, which obey the hooks and settings they find in
  it. By hand it is `sudo -H -u www-data …`. The scheduler is in www-data's
  crontab, never root's.
- **What root installs, it fetches itself.** The supervisor configuration and the
  sidecar come from a fresh clone of the repository in a folder only root can
  write, so they follow the branch on GitHub and not what is deployed.
- **Root writes no log there.** supervisord opens its logs as root and follows a
  link, so they live in `/var/log`.
- **Certificates are renewed without it.** Certbot's `webroot` method has root
  create folders under `public/`; use `--nginx` instead.

The same holds for every other site that runs as the same user on the machine: a
break-in to one is a break-in to all of them.

## PostgreSQL setup (deployment)

The app uses Row Level Security (RLS) for tenant isolation, and **three things
get past a policy silently**: being a superuser, holding `BYPASSRLS`, and owning
the table. So the app and the migrations connect as **separate DB users** — one
that owns the schema and one that only reads and writes through it.

**The two roles carry the same names in production and in development** —
`akop_pro_rls` and `akop_pro_super` — so that `.env` differs between the two
environments only by host and password, and so that nothing in this README has to
say "the equivalent of". The test suite is the one exception, with its own pair on
its own database (see below).

```sql
-- Application user — neither owner nor superuser, so the policies apply
CREATE USER akop_pro_rls WITH PASSWORD '...' NOSUPERUSER NOBYPASSRLS;
GRANT CONNECT ON DATABASE akop_pro TO akop_pro_rls;
GRANT USAGE ON SCHEMA public TO akop_pro_rls;
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO akop_pro_rls;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO akop_pro_rls;

-- Migrations user — owner of the database, the tables and the SECURITY DEFINER
-- functions. Ownership is what lets it migrate and see past the policies;
-- SUPERUSER would add nothing, and most managed hosts do not grant it anyway.
CREATE USER akop_pro_super WITH PASSWORD '...' NOSUPERUSER;
ALTER DATABASE akop_pro OWNER TO akop_pro_super;
ALTER SCHEMA public OWNER TO akop_pro_super;

-- Every table a later migration creates is born readable by the app user.
-- Without this, the next deploy ships a table the app cannot select from.
ALTER DEFAULT PRIVILEGES FOR ROLE akop_pro_super IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO akop_pro_rls;
ALTER DEFAULT PRIVILEGES FOR ROLE akop_pro_super IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO akop_pro_rls;
```

Set `DB_USERNAME=akop_pro_rls` in the app `.env` and use `akop_pro_super` only in the CI/CD migration step — via `DB_MIGRATIONS_USERNAME` / `DB_MIGRATIONS_PASSWORD` and `php artisan migrate --database=pgsql_migrations`. The `pgsql_migrations` connection points at the same database with the owner user; **never use it in application code**, because a query through it ignores isolation.

Development is the same arrangement, scripted: `composer dev:db` creates both roles
and reassigns ownership of whatever already exists. The section below is worth
reading anyway — it is where the *why* of the split is written out.

### Validate RLS

```sql
-- Every SECURITY DEFINER function, with the two properties each one must carry.
-- `migrate:fresh` does NOT drop functions (db:wipe drops tables, views and
-- types only), so one removed from a migration lingers in every database that
-- ran the old version — asserted by
-- RowLevelSecurityTest::test_the_security_definer_functions_are_the_ones_meant_to_be
SELECT p.proname, p.proconfig, pg_get_userbyid(p.proowner) AS owner
FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
WHERE n.nspname = 'public' AND p.prosecdef ORDER BY p.proname;

-- Policies must exist on these tables — the same list RowLevelSecurityTest
-- asserts in test_the_policies_exist_on_every_tenant_table
SELECT tablename, policyname FROM pg_policies
WHERE tablename IN ('companies', 'conversation_insights',
                    'agenda_entries', 'customers', 'interactions',
                    'media', 'opportunities', 'organizations', 'whatsapp_accounts',
                    'whatsapp_numbers');

-- Without the session variable: 0 rows (blocked by RLS)
SELECT * FROM companies;

-- With org set: only rows for that org
SET app.organization_id = '1';
SELECT * FROM companies;

-- The webhook resolver must be owned by the migrations user (table owner),
-- otherwise it can't see through RLS and every WhatsApp event is dropped.
SELECT proname, prosecdef, pg_get_userbyid(proowner) AS owner
FROM pg_proc WHERE proname = 'whatsapp_account_organization_id';
```

### PostgreSQL setup (development)

The local environment uses the **same two roles as production**, under the same
names, for the same reason. Running the app in the browser with your personal PostgreSQL
account — superuser *and* owner of the tables — means PostgreSQL never evaluates
the policies: RLS stays `ENABLE`, the policies exist, and a leak across
organizations shows up on screen as if it were the correct behavior. With the
split, what you see while browsing is production isolation.

| User | Role |
|---|---|
| `akop_pro_super` | Owner of the database, the tables and the `SECURITY DEFINER` functions. Runs the migrations (`pgsql_migrations` connection). `NOSUPERUSER` here and in production alike: it is **ownership**, not superuser, that bypasses RLS, so the extra privilege would make no difference. |
| `akop_pro_rls` | The application user in the browser (`pgsql` connection, the default). Neither superuser nor owner: the policies actually apply. |

```bash
composer dev:db      # psql -d postgres -f database/setup-dev-database.sql
```

In `.env`:

```dotenv
DB_USERNAME=akop_pro_rls
DB_PASSWORD=akop_pro_rls
DB_MIGRATIONS_USERNAME=akop_pro_super
DB_MIGRATIONS_PASSWORD=akop_pro_super
```

The script is idempotent and non-destructive: besides creating the roles, it
**reassigns ownership** of the tables, sequences and functions that already
existed. In a database created by your own role the tables belong to your
personal account — and the owner bypasses RLS, so without that reassignment the
split would exist only in `.env`.

**Local migrations require the owner connection** — the application user has
no `CREATE` on the schema. Use `composer migrate` (which already passes
`--database=pgsql_migrations`) or the flag by hand:

```bash
php artisan migrate:fresh --database=pgsql_migrations
```

To go from an empty database to one you can sign into, use `php artisan
akop:setup` instead — it is the migrate/GRANT/seed order plus the support
account, in one command. See [Rebuilding the database](#rebuilding-the-database)
just below.

> `--database` takes the name of a **connection** from `config/database.php`, not
> of a database — Laravel's flag is badly named. `pgsql` and `pgsql_migrations`
> point at the same `akop_pro` database; the only difference between them is the
> user. `composer migrate` exists so you do not have to remember this.

Unlike the test suite, here you **do not need to reapply GRANTs after every
`migrate:fresh`**: the script ends with `ALTER DEFAULT PRIVILEGES`, so every new
table created by the owner is born accessible to `akop_pro_rls`. Running the
script once is enough.

To check that the arrangement is standing:

```sql
-- As the application user: must return f | f, and the owner must be someone else
SELECT current_user,
       (SELECT rolsuper FROM pg_roles WHERE rolname = current_user)      AS super,
       (SELECT rolbypassrls FROM pg_roles WHERE rolname = current_user)  AS bypassrls,
       (SELECT tableowner FROM pg_tables WHERE tablename = 'customers')  AS owner;

-- Without the session variable: 0 rows, even when there is data
SELECT count(*) FROM customers;
```

### Running a migration: always on the owner connection

```bash
php artisan migrate --database=pgsql_migrations
```

Not `php artisan migrate`. The default connection is the **application** user,
which owns nothing on purpose, so it cannot issue DDL — the command fails on the
first statement that touches an existing object, naming the object rather than
the cause:

```
SQLSTATE[42501]: Insufficient privilege: 7 ERROR:  must be owner of function akop_usage_by_feature
SQLSTATE[42501]: Insufficient privilege: 7 ERROR:  must be owner of table customers
```

The connection name is **plural**. `pgsql_migration` answers `Database connection
[pgsql_migration] not configured`, which at least says what is wrong; the
privilege error above does not. `TenantDatabase::OWNER_CONNECTION` holds the same
string for code that needs it.

Nothing in the schema is a special case here: the rule is about who is allowed to
change it, not about which command is asking. `akop:setup` below applies the same
rule to `migrate:fresh`, which is where it was first hit.

### Rebuilding the database

`migrate:fresh`, `db:seed` and `akop:superadmin` all existed on their own. What
did not exist outside the test harness is **the order and the two connections**,
and two of the three steps fail in a way that does not name its own cause.
`php artisan akop:setup` is that order, written down once:

```
php artisan akop:setup
│
├─ 1. migrate:fresh --database=pgsql_migrations        as the OWNER
│      The application user owns nothing on purpose — that is what makes the
│      policies apply to it as in production. Run this on the default
│      connection and it dies at the first statement: "must be owner of table"
│      (the same is true of a plain `migrate` — see below)
│
├─ 2. TenantDatabase::grantApplicationUserPrivileges() as the OWNER
│      A GRANT in PostgreSQL is per object, not per name: dropping the tables
│      dropped the application user's privileges with them. Without this step,
│      seeding hits "permission denied" before any policy is consulted —
│      which reads exactly like an RLS bug
│
├─ 3. db:seed                                          as the APPLICATION user
│      The owner bypasses every policy, so a seeder run as owner inserts rows
│      that RLS then hides: right there in psql, invisible in the app
│
└─ 4. akop:superadmin <e-mail>                         support account
       The account is created here (nothing else could), the role still comes
       from that command — see below
```

Steps 1 and 2 live in `App\Support\TenantDatabase`, shared with
`Tests\Concerns\RefreshesTenantDatabase`, which had been the only place either
was written down. A drifted second copy of them would be debugged as a policy
problem.

> Step 2 is unconditional, and in a healthy local database it changes nothing:
> both setup scripts end with `ALTER DEFAULT PRIVILEGES`, so tables created by
> the owner are born reachable. It is there for the database that predates that
> line — where the symptom is `permission denied` and the first guess is always
> the policies. Reissuing a privilege that is already held costs nothing, so the
> command does not try to tell the two cases apart.

| Flag | |
|---|---|
| `--account-only` | Skips the destructive half entirely: a support login on a database you already have. `akop:superadmin` cannot do this — it grants the role to an account that exists and has never been able to create one |
| `--no-seed` | Fresh schema, no demo data |
| `--no-superadmin` | Stops after seeding |
| `--email=` / `--name=` | Answer the two prompts up front. **There is deliberately no `--password`** — it is asked for interactively, so it never reaches the shell history or a CI log |
| `--force` | Skips the confirmation (`ConfirmableTrait`, like the framework's own destructive commands) |

**The support role still comes from `akop:superadmin`**, called by this command
rather than a `forceFill` here. `users.is_superadmin` keeps exactly one writer,
and the domain check applies without being restated: an address outside
`SUPERADMIN_DOMAINS` leaves a working account that plainly reports having no
support role, instead of a flag `User::isSuperadmin()` would ignore anyway.
`SUPERADMIN_DOMAINS` is empty unless the `.env` sets it, and empty means no
support role for anybody: a fresh install grants nothing until its operator
names their own domains.

`--account-only` is also the only half of this that can be tested. The command
migrates on the owner connection while a test holds its own transaction open on
the application one, so `drop table` waits on locks that only that test's
rollback would release — it does not fail, it hangs. The destructive half needs
no test of its own: the suite performs exactly those two steps, through the same
helper, before every test in it.

### PostgreSQL setup (testing)

The suite runs on PostgreSQL with RLS. A `withoutGlobalScopes()`, a `DB::table()` or a forgotten scope would leak across organizations with the test still green if RLS were absent.

The test database mirrors production's two users, for the same reason: superuser **and table owner** both bypass the policies silently.

| User | Role |
|---|---|
| `akop_pro_test_owner` | Owner of the database, the tables and the `SECURITY DEFINER` functions. Runs the migrations (`pgsql_migrations` connection). Ownership bypasses RLS — it is the equivalent of the superuser migrations user in production. |
| `akop_pro_test` | The application user in the tests (`pgsql` connection, the suite default). Neither superuser nor owner: the policies actually apply. |

Prepare once, as superuser:

```bash
composer test:db     # psql -d postgres -f database/setup-test-database.sql
composer test
```

The script creates both roles and the `akop_pro_testing` database (idempotent); the credentials live in `phpunit.xml`, not in `.env`. Every `migrate:fresh` recreates the tables and drops the GRANTs with them, so `Tests\Concerns\RefreshesTenantDatabase` — the trait that replaces `LazilyRefreshDatabase` in the tests — reapplies the privileges after migrating.

**`RowLevelSecurityTest` is the guard of this arrangement.** It asserts that the current user is not a superuser, does not have `BYPASSRLS` and does not own the tables, and it also checks that the policies exist on the 8 tables. Without that test, running the suite as a privileged user would leave everything green while exercising no isolation at all.

Practical consequence when writing tests: **`withoutGlobalScopes()` does not get through RLS**. To check what was written in another organization, enter it — `Tenancy::use($org)` / `Tenancy::useId($id)` — which is what the application does.

### `organizations` is under RLS; `users` is not

The `organizations` policy (`id::text = current_setting('app.organization_id', true)`)
applies to reads, UPDATE and DELETE — nobody renames or deletes someone else's
organization. Two consequences in the code, both because of the **order** of
operations:

- **Reading the organization requires already being in the tenant.**
  `$user->organization` before `set_config` returns null. That is why
  `SetCurrentOrganization` (and the webhook job) use `Tenancy::useId($id)`, which
  sets the variable and *then* loads the model. Loading through the relation
  again reintroduces the bug silently.
- **Sign-up creates the organization with no tenant** — it *is* the tenant. A
  permissive INSERT policy would not solve it: Eloquent inserts with
  `RETURNING id`, and RETURNING goes through the read policy, so the row would
  have to be visible immediately. `App\Actions\Organizations\CreateOrganization`
  inverts the order — it reserves the id (`nextval`), enters that tenant and only
  then inserts, with the row already born inside it. Every new sign-up must go
  through that Action.

The policies are created **on pgsql only** (`DB::getDriverName()` in the
migrations), and the suite runs on PostgreSQL too, with a user subject to the
policies (see
[PostgreSQL setup (testing)](#postgresql-setup-testing)). What passes green there
is production isolation.

#### Why `users` is left out

This is not a pending item: it is **deliberately left open**, for a structural
reason, written here so the decision is not made from scratch again.

**What protects `users` today** — three application layers, all tested:

- the `BelongsToOrganization` global scope, which the model uses like any other;
- `UserPolicy::manage()`/`delete()`, which compare `organization_id` explicitly
  instead of trusting the scope, precisely because the route receives the id
  through the URL (`test_it_refuses_to_manage_a_member_from_another_organization`);
- `AssignWhatsappNumberRequest`, whose `Rule::exists(...)->where('organization_id', …)`
  closes the only point that receives a user id through the request body
  (`test_it_refuses_to_assign_a_number_to_someone_from_another_organization`).

**Why the policy cannot simply be created.** `users` has to be readable *before*
the organization is known — the organization comes from the user itself. There
are four tenant-less reads, and none of them is our code:

| Read | Who does it | Key available |
|---|---|---|
| Login | `EloquentUserProvider::retrieveByCredentials()` | e-mail |
| Every session request | `retrieveById()` (session guard) | user id |
| "Remember me" | `retrieveByToken()` | id + remember_token |

A policy `organization_id::text = current_setting('app.organization_id')` takes
down all three: with no tenant, zero rows — nobody gets in. Actually closing it
would require (a) a `SECURITY DEFINER` function mapping e-mail/id →
`organization_id` and (b) a custom `UserProvider` that enters the tenant before
delegating.

**Why the conclusion is not to do it.** The price is surgery on the login path,
whose failure mode is *nobody can authenticate* — and which only manifests on
PostgreSQL, meaning a dev on SQLite would not see it. In exchange, we would gain
a second layer on a table that already has three, all tested.

Add to that the fact that the strongest argument in favor of RLS — "the global
scope disappears when there is no tenant, and it disappears **silently**" — does
not apply today: every HTTP route goes through the `web` group, and
`SetCurrentOrganization` runs **after** `Authenticate` in the priority list, so
an authenticated request always has a tenant. Outside of a request, whoever reads a tenant table is our own code and
enters the tenant explicitly (`RecordWhatsAppEvent`, `CheckWhatsAppTokens`).

**What took the policy's place.** The premises above became tests in
`RowLevelSecurityTest` — `users` isolated under a tenant, and authentication
reading `users` without a tenant. They do not replace a policy, but they
guarantee the decision does not expire silently: when one of them stops holding,
the red test brings the discussion back.

**When to revisit.** The calculation changes if anything shows up that reads
`users` outside an authenticated request with an id coming from outside: a
support/impersonation panel, a reporting layer in raw SQL, a worker that resolves
a user by an id in a payload, or a second app sharing the database. On that day,
the path is the one described above — and the right order is to start with the
`UserProvider`, not with the migration. It is also worth revisiting if
user↔organization membership stops being 1:1: the policy's condition changes
shape along with it.

---

## Background work

Two processes run outside the request cycle. They are independent in every way
that matters — different supervisors, different failure modes — and **neither
one notices the other stopping**, which is why each has its own watch.

| | runs | started by | goes quiet when | watched by |
|---|---|---|---|---|
| Scheduler | `schedule:run`, every minute | the system crontab | the crontab line is missing or the box's cron is down | `SchedulerPulse` |
| Queue workers | `queue:work`, always on | Supervisor | the program crashes, Redis is unreachable, or `supervisorctl update` was never run | `QueuePulse` |

### The cron line

One entry, and everything scheduled below depends on it:

```cron
* * * * * cd <app-dir> && php artisan schedule:run >> /dev/null 2>&1
```

`schedule:run` fires every minute and decides for itself which entries are due —
so this line never changes when a command is added, moved or removed. Verify it
on the server, not locally:

```bash
crontab -l -u <app-user>        # the line above must be there
php artisan schedule:list       # what it will fire, and when
```

**This is checked on the server because it was missing there once.** Everything
in `routes/console.php` was correct and tested, and nothing had run since the
first deploy — `schedule:list` on a laptop answers about the laptop, and the
commands themselves only write when they find something, so the silence looked
exactly like a quiet month. That outage is what `SchedulerPulse` exists to
report, and it is why the pulse's own entry is `everyMinute()`.

### The schedule

Every entry lives in [`routes/console.php`](routes/console.php), with the
reasoning for its hour beside it.

| Command | When (São Paulo) | Does | Writes |
|---|---|---|---|
| `scheduler-pulse` | every minute | writes the cache key that proves cron is alive | never — read by web traffic |
| `queue:prune-failed --hours=720` | 03:00 daily | forgets `failed_jobs` rows past `akop.queue.failed_retention_days` (30) | nothing |
| `superadmin:prune-audit-log` | 03:30 daily | forgets support visits past `akop.audit_retention_months` (24), by the visit's *last* event | nothing |
| `whatsapp:check-tokens` | 04:00 daily | warns on tokens expiring and on numbers gone silent (`--silent-days`, default 10) | queues mail, only when it finds something: to each affected line's owner and to the admins |
| `akop:weekly-digest` | Monday 07:00 | every figure AKOP Pro keeps, for the week | mails `akop.ops_email` **always** — the one exception below |
| `akop:phone-duplicates --mail` | Monday 07:30 | the standing check on "one phone line, one customer record" | mails `akop.ops_email`, only when it finds something |
| `assistant:scan-pending-requests` | every 30 min | reads conversations that went quiet with the customer still waiting, and writes what it finds onto the agenda | nothing — what it writes is read out by the digest below |
| `assistant:daily-digest` | 07:00 daily | today's agenda, one WhatsApp message per salesperson | sends, only to salespeople with something on today |

**Every time above is bare local time and none of them carries a
`->timezone()` call.** `config('app.timezone')` is already `America/Sao_Paulo`,
so `dailyAt('07:00')` is seven in the morning where the salespeople are. The
file is uniform and the uniformity is the point — see
[Dates & timezone](AGENTS.md#dates--timezone) for why no entry carries a pin.
The consequence to know is that
changing `config('app.timezone')` moves every entry at once, which is what
`ScheduleTest` guards: it asserts each entry's firing *instant* in UTC, so a
rewrite meaning the same moment stays green and a three-hour shift does not.

Note what most of them have in common: **they only speak when they find
something.** That is deliberate — a weekly "0 duplicates" mail trains the reflex
that files it unread — and it is exactly what makes a stopped scheduler
invisible without the pulse.

`akop:weekly-digest` is the single deliberate exception, and it is described
below.

### Queue workers — two lanes

Production runs `QUEUE_CONNECTION=redis` with always-on workers managed by
Supervisor, instead of `composer dev`'s `queue:listen` (dev only: it restarts on
every code change and is not process-supervised).

Config lives at
[`deploy/supervisor/akop-pro-queue.conf`](deploy/supervisor/akop-pro-queue.conf).
`envoy run supervisor` takes it from `main` on GitHub, writes it into
`/etc/supervisor/conf.d/` and reloads — run it **only when the `.conf` changes**,
it is deliberately outside the deploy story:

```bash
supervisorctl reread
supervisorctl update
supervisorctl status akop-pro:*        # both lanes
supervisorctl restart akop-pro:        # the group, whatever it contains today
```

There are two programs, and the split is about head-of-line blocking rather than
importance:

| Program | Drains | Longest job | `stopwaitsecs` |
|---|---|---|---|
| `akop-pro-queue` | `default`, then `webhooks` as a fallback | `DeliverNextStep`, 220s | 260 |
| `akop-pro-webhooks` | `webhooks` only | `ProcessWhatsAppWebhook`, 60s | 90 |

Everything on `default` is work somebody asked for and is willing to wait on:
the next step delivered on WhatsApp runs up to 220 seconds, a transcription 180.
An inbound WhatsApp message is the opposite — it has to become a `Customer` and
an `Interaction` while the salesperson is still looking at the conversation.
With one queue and one process, a customer's message would wait behind whatever
AI call happened to start first.

**Naming a second queue fixes nothing on its own.** Priority ordering
(`--queue=webhooks,default`) only helps a worker that is *free*; a single
process already busy with a 220-second reading ignores priority entirely. What
makes the lane real is `akop-pro-webhooks` being dedicated to it and nothing
else. The fallback on the other program is the reverse case: if the dedicated
one is down, webhooks still drain — just behind whatever `default` has.

### The three numbers that have to agree

They live in three files, in three languages, and none of them fails loudly:

- **`retry_after` > every job's `$timeout`.** Under it, the broker decides the
  job is lost and hands it to a second worker while the first is still running:
  the reading runs twice and is **billed twice**, with no error anywhere.
  `config/queue.php` defaults every connection to `300`; the slowest job is
  `DeliverNextStep`, at `220`, because it chains two sequential AI calls
  (`AnalyzeConversationHistory::runNow()`'s catch-up read, then the
  recommendation).
- **`stopwaitsecs` > every job the lane can pick up.** Supervisor sends SIGTERM,
  the worker finishes the job in hand and exits, and whatever is still running
  when the clock runs out is SIGKILLed — no `failed()`, no `failed_jobs` row,
  the record left on `processing` until `retry_after` releases it. The
  `default` lane's is `260`, above the 220-second `DeliverNextStep`.
- **Every queue a job dispatches to is drained by some program.** A job pointed
  at a lane nobody consumes dispatches successfully and simply sits in Redis.
  The screen polls, and the work never starts.

`QueueConfigurationTest` asserts all three by reading the job classes and
parsing the supervisor `.conf`, because nothing else connects them. It found a
live one on its first run: `REDIS_QUEUE_RETRY_AFTER=130` in a local `.env` — the
old `stopwaitsecs`, copied into the wrong setting.

What that test **cannot** see is the server's `.env`, which is the only one that
bills anybody. Check it there when changing any of the three:

```bash
php artisan tinker --execute="echo config('queue.connections.redis.retry_after');"
```

### Neither process can report its own death

A command that never starts throws nothing, and a worker that is not running
throws nothing either — so the log stays as empty during either outage as it does
on a good day. Every check that could have noticed runs *inside* one of the two
processes and stops with it.

The answer is a clock neither process owns: **ordinary web traffic**, which
arrives because salespeople are using the product. Each process writes a pulse,
and `App\Http\Middleware\WatchBackgroundWork` reads both on every `web` request.

| | writes the pulse | how often | stale after |
|---|---|---|---|
| `SchedulerPulse` | `Schedule::call()` in `routes/console.php` | every minute | `akop.scheduler.stale_after_minutes` (30) |
| `QueuePulse` | `Queue::looping` in `AppServiceProvider` | every pass of the worker's daemon loop — ~3s, idle included | `akop.queue.stale_after_minutes` (15) |

Both then send one mail to `akop.ops_email` and log `critical`, at most once per
`realert_after_hours` (24). Four things about this are load-bearing:

- **The trigger is every web request, so the throttle is the whole design.**
  Unthrottled, a stopped process sends one message per page view and buries the
  one that mattered. `Cache::add` is the lock and the record in one atomic
  operation.
- **The throttle is cleared the moment a pulse returns**, so next month's outage
  is reported instead of being swallowed by this one's 24-hour window.
- **A missing pulse is seeded, never reported.** A `cache:clear` and a process
  that has never run both leave no entry, and they are opposite situations —
  writing `now()` lets the *next* window tell them apart instead of paging
  somebody for every deploy.
- **Neither alert is queued.** `SchedulerStalled` and `QueueStalled` are the two
  Mailables in this application that are not `ShouldQueue`: handing the alarm
  about the machinery to the machinery is how it arrives never. They are sent
  synchronously from a web request, which is why the middleware wraps everything
  in `rescue()` — a monitoring check that 500s the salesperson's dashboard has
  done more damage than the outage it was looking for.

The `QueuePulse` beat is written from `Queue::looping`, which fires on every
pass of the daemon loop **including the passes where the queue is empty**. That
is what makes it liveness and not throughput: it stops when the process stops,
not when the work runs out. One trap comes with it — `daemonShouldRun()`
dispatches that event through `until()` and reads a `false` from any listener as
"pause this worker", so a monitoring hook there can stop the thing it monitors.
`QueuePulseTest::test_the_beat_can_never_pause_the_worker` is the guard.

**What is deliberately not covered:** a machine that is fully down produces no
traffic and therefore no alert. That case needs none — an app nobody can open
announces itself within minutes, and loudly. The silent failure is the other
one: the app serving perfectly while nothing scheduled has run, or nothing
queued has been picked up, for a week.

`SCHEDULER_WATCH` and `QUEUE_WATCH` turn each watch off; both default to on
everywhere except `local` and `testing`, where there is no cron and no
supervised worker and the alarm would be the only thing they ever sent.

### The weekly digest is the one thing that writes on a quiet week

Everything else here reports by exception. `akop:weekly-digest` sends every
Monday at 07:00 whether or not anything happened, which breaks that rule on
purpose — and the rule is right, so the exception needs a reason.

**It is not an alarm.** It carries the numbers decisions get made from: what the
week cost and to whom, how many organizations are still active, whether
anything failed. A decision needs the quiet weeks as
much as the loud ones — a baseline with the boring weeks removed is not a
baseline, and an exception report can only ever show the loud ones.

**The cost is real and does not go away by being explained.** It lands in the
same inbox as the two stall alarms, which *are* exception reports, and a filter
trained on the digest catches those too. Two things push back, and neither is a
guarantee:

- the subject carries `⚠` on a week that has something to look at, so the list
  view distinguishes them without opening anything;
- it is expected to be read. If nobody is reading it, the honest answer is to
  delete it, not to keep sending it.

**Every cross-tenant number goes through something that already exists.** Usage
and the organization directory come from `SupportConsoleService` and its two
`SECURITY DEFINER` functions; the phone checks come from `App\Support\PhoneDuplicates`
on the owner connection, shared with `akop:phone-duplicates` so the two can never
answer "is the data whole" differently. Nothing here opens a new way past a
policy — a report is the most tempting place to do that and the worst place to
have done it, because it runs unattended and nobody reads the SQL again.

**The two money columns are never added.** `WeeklyFigures` has no `total()`, for
the same reason `OrganizationUsage` has none: one column is what AKOP owes its
providers, the other what customers owe Meta through their own WABAs, and a
single figure mixing them is nobody's invoice. A table with two money rows is
exactly where somebody would add one because the layout looks unfinished
without it, so the absence is asserted rather than trusted.

**It also carries the checks a model change needs** (2026-11-06), so nobody
runs them by hand:

- **Modelos de IA** — every AI feature, with the model and effort configured
  on the server, the week's calls, the cost and the unpriced count. Idle
  features stay listed at zero. The model is the configured one, not read off
  each call (`AiFeatureWeek` says why), so the unpriced count is what shows a
  model the price table does not know.
- **Varredura de conversas** — from `scan_tallies`, per model and effort:
  readings, and kept/proposed for tasks, promises and highlights. Only
  highlights are judged, because only they are checked word for word. With at
  least 20 proposed under the configured setting and under 70% kept, the week
  gets its `⚠` and the e-mail says to raise `PENDING_REQUEST_AI_EFFORT`. The
  model calls from `usage_events` sit beside the readings, and the gap is
  named: answers that never reached PHP's checks, a refusal or broken JSON.
  Whole days, Monday to Sunday, because a per-day row cannot answer "since
  07:00".

`scan_tallies` is outside RLS for the reason its migration gives — a day, a
model and counts, no tenant data, read across every organization — and is
written in `rescue()`, so a lost count never costs the reading. The
follow-up report stays out, for the reason "Measuring the questions" gives.

```bash
php artisan akop:weekly-digest --show     # the same figures, sent to nobody
```

`--show` works with no address configured, so inspecting the numbers never
depends on being able to mail them.

### What a stalled queue looks like on screen

Worth knowing because it is the symptom that reaches a customer first. A
conversation read leaves its record on `pending`,
and `poll-slot.js` asks for the result every three seconds. `data-status` only
leaves `pending` when something writes a final state — and the job's `failed()`
is what writes it, so when the worker itself is what died, nothing ever does.

The polling is bounded at **20 minutes** (three attempts of the slowest job plus
its backoff, plus room for a deep queue), after which it stops and shows a
toast. The toast says the work is taking longer than usual, not that it failed:
from the browser, a stopped worker and a badly backed-up queue look identical,
and the work may well still be running. A slot with no final state to reach —
the WhatsApp evidence screen's live message log — opts out with
`data-poll-endless`.

### Pruning

`failed_jobs` keeps payloads, so it is emptied past
`akop.queue.failed_retention_days` (30) by `queue:prune-failed` at 03:00. There is no `queue:prune-batches` alongside it:
this application dispatches no batches, and an entry pruning a table nothing
writes is a line the next reader has to check before they can ignore it.

Thirty days is long enough that a failure worth retrying is still there when
somebody notices, and short enough that `queue:failed` stays a working surface.
It is not an env var, for the same reason the audit window is not: how long AKOP
Pro keeps a failed payload is one decision, and staging forgetting sooner would
make a rehearsal of the purge prove nothing.

```bash
php artisan queue:failed              # what is waiting to be understood
php artisan queue:retry <uuid>        # or `all`
php artisan queue:prune-failed --hours=720
```

One job's failure is worth watching for by name: `ProcessWhatsAppWebhook`. Meta
redelivers only while it is getting a non-200, and the controller answers 200
immediately — so three exhausted attempts mean a customer's message never became
an `Interaction` and there is nothing left to redeliver. Its `failed()` logs
`critical` with the WABA ids, because the `failed_jobs` row that holds the
payload has a shelf life (see [Pruning](#pruning)).

So what the sender's phone chose never fails it. NUL bytes are removed from the
payload (PostgreSQL refuses a whole row over one in a file name), a profile name is
cut at the column's 255 characters, and each message is written on its own: one the
database still refuses for a value in it (SQLSTATE class 22) is reported without its
words, and the messages beside it are kept. `SenderData` holds both rules, for this
webhook and for the direct connection. Any other database error still fails the job,
which is what gets it retried.

---

## Logs

Written by two different things, in two places.

| File | Written by | Rotates |
|---|---|---|
| `storage/logs/laravel.log` | the app, through the `stack` → `single` channel | **no** |
| `/var/log/akop-pro-queue.log` | supervisord, from `akop-pro-queue`'s stdout | at 50 MB |
| `/var/log/akop-pro-webhooks.log` | supervisord, from `akop-pro-webhooks`'s stdout | at 50 MB |
| `/var/log/akop-pro-direct.log` | supervisord, from the sidecar's stdout | at 20 MB |
| `/var/log/akop-pro-direct-drain.log` | supervisord, from `akop-pro-direct-drain`'s stdout | at 50 MB |

### `LOG_STACK` and `LOG_LEVEL` are the two production settings

Both ship as laptop values and neither belongs on a server:

- **`LOG_STACK=single` is one file that grows forever.** Production's
  `laravel.log` reached 16.9 MB before anybody looked, and nothing was ever
  going to stop it — the same shape as `failed_jobs` growing unpruned. Use
  `daily`, which keeps `LOG_DAILY_DAYS` (14 in `config/logging.php`).
- **`LOG_LEVEL=debug` is what makes it grow that fast, and almost none of it is
  ours.** This application writes three `Log::info` calls and no `Log::debug` at
  all, so what `debug` adds on a server is framework and vendor chatter around
  the exception traces. Use `info` — **not** `warning`, which would also drop
  the two assistant-pairing diagnostics, the ones worth having the day a
  salesperson reports that pairing does not work.

  `info` is also where the one piece of customer data in this file lives: those
  two lines record the sender's phone number. No message text is written here by
  anything of ours.

Both are env-only. Change them on the server and re-cache — no deploy, and the
existing `laravel.log` is not lost, it just stops growing:

```bash
php artisan config:cache
```

### The worker logs belong to supervisord, not to Laravel

The four in `/var/log` are `stdout_logfile` targets in
[`deploy/supervisor/`](deploy/supervisor). The worker never opens them: it writes
to a pipe and **supervisord**, running as root, writes the file and rotates it.
That is why they are not in `storage/logs`: www-data could leave a link there,
and root would write wherever it points.

### Everything in the app's folder is www-data's

Root-owned files under `storage/` and `bootstrap/cache/` are a real problem for
php-fpm and the workers, which run as www-data and cannot rewrite them. The
deploy creates none: `Envoy.blade.php` runs git, every artisan call, `composer
install`, `npm ci` and the build as www-data, after handing it whatever in the
app's folder is `root:root`. `.env` should be `root:www-data` with mode `640`,
which that step leaves as it is.

Security is the second reason. Composer and npm run code that came from the
registries, and git runs what the repository's own `.git` tells it to (hooks,
`core.fsmonitor`), a `git status` included. As root, one bad package or a
break-in to the app would own the machine
([Root stays out of the app's folder](#root-stays-out-of-the-apps-folder)).
www-data fetches over HTTPS with no credential, since the repository is public; a
private fork has to give that user a read-only one, and root too.

---

## The direct connection (the linked-device sidecar)

`direct-connection/` is the direct connection: our own implementation of WhatsApp's linked-device protocol, and the way every
new number connects — a WhatsApp Business app and a personal WhatsApp alike;
Coexistence stays only for the lines connected through it before, and wins
wherever both could read a number. It runs as a service holding every seller's
session, and Laravel pulls what it receives into the CRM. The design, the risk
and every decision are in [`direct-connection/README.md`](direct-connection/README.md);
this section is only how to run it.

It is not a Laravel process and the deploy does not touch it. Three things set it
apart, and each is on purpose:

- **One runtime dependency, `protobufjs`.** Everything else is `node:crypto`,
  `node:sqlite` and code of ours; no WhatsApp client library runs in it.
  Dependencies are installed with `npm ci --ignore-scripts`, always.
- **Its own OS user (`<direct-user>` below)**, which cannot read the Laravel release, reaches the
  internet only through the egress proxy (  WhatsApp hosts only), and owns the auth store — a credential that can read and
  send as the person who paired. The code itself is `root:<direct-user>`, so the
  process cannot rewrite it.
- **Its store is never copied, moved between machines or restored from a
  backup.** An old copy of a Signal state is how a client ends up failing to
  decrypt everything. On loss, pair again.

**Install or update on the server**: `envoy run direct --direct`, or
`envoy run deploy --direct` together with a deploy. `<direct-user>` and its home,
`<direct-dir>`, have to exist. As root, it clones the repository into a folder of
its own, runs `npm ci` there (`<direct-user>` has no route to the npm registry),
gives the result to `root:<direct-user>` and copies it over `<direct-dir>/app`.

`<direct-dir>` itself is `root:<direct-user>` with mode `1770`, which the same
command sets: the service creates its stores and keys there, and the sticky bit
keeps it from renaming `app/` or `control.key`, which are root's. The restart at
the end fails on a first install, until the program below exists.

**The spike**, phase 0's hand-run client, still works for checking the
protocol against one number, outside the service. Interactive, so from your own
terminal with `ssh -t`:

```bash
# pair: prints an 8-character code to type under Aparelhos conectados →
# Conectar com número de telefone
ssh -t <host> 'sudo -u <direct-user> -H node --no-warnings <direct-dir>/app/spike/run.mjs --proxy <proxy> --pair 55DDNNNNNNNNN'

# every later run logs in with the stored creds; Ctrl+C prints the summary
ssh -t <host> 'sudo -u <direct-user> -H node --no-warnings <direct-dir>/app/spike/run.mjs --proxy <proxy>'

# remove this device from the phone and wipe the store
ssh -t <host> 'sudo -u <direct-user> -H node --no-warnings <direct-dir>/app/spike/run.mjs --proxy <proxy> --unlink'
```

The store, its key and `stanzas.jsonl` (the shape of every stanza in and out —
tags and protocol attributes, never ids, numbers or content) live in
`<direct-dir>/.akop-direct-spike`, or wherever `--dir` points. One `--dir`
is one linked device: two runs on the same directory at once are two sockets on
the same creds, which the server answers with a 440. `--browser "os,browser,version"`
and `--full-history` choose how the device presents itself; decision 3 in
`direct-connection/README.md` says why that choice is measured rather than assumed.

The same commands work on a development machine without `--proxy` and without
`sudo`, the store then in `~/.akop-direct-spike`. `npm test` in `direct-connection/`
runs its suite, which CI runs on Node 22 beside PHPUnit and Vitest.

### As a service

The sidecar runs under supervisor as `akop-pro-direct`
([`deploy/supervisor/akop-pro-direct.conf`](deploy/supervisor/akop-pro-direct.conf)),
holding every session, and Laravel drives it through a loopback control port
(127.0.0.1:18450) with every request and every answer HMAC-signed. Laravel
calls; the sidecar never calls Laravel. Once, as root:

```bash
# 1. The control key, in two places and nowhere else.
openssl rand -hex 32 > <direct-dir>/control.key
chown root:<direct-user> <direct-dir>/control.key && chmod 0640 <direct-dir>/control.key
#    …and the same value as AKOP_DIRECT_CONTROL_KEY in Laravel's encrypted
#    environment, with AKOP_DIRECT_ENABLED=true.

# 2. The program (after the install above; `which node` must match the conf).
#    From GitHub, never from <app-dir>, and with every __PLACEHOLDER__ filled in.
curl -fsSL -o /etc/supervisor/conf.d/akop-pro-direct.conf \
    https://raw.githubusercontent.com/ale-kop/akop-pro/main/deploy/supervisor/akop-pro-direct.conf
nano /etc/supervisor/conf.d/akop-pro-direct.conf
supervisorctl reread && supervisorctl update akop-pro-direct
supervisorctl status akop-pro-direct
```

The same file carries `akop-pro-direct-drain`, Laravel's half: `php artisan
direct:drain` as `www-data`, pulling status and events from the sidecar every
ten seconds. It is outside the workers' group too, and it exits on the
deploy's `queue:restart` signal the way `queue:work` does, so a deploy brings
it back on the new code without restarting anybody's WhatsApp. It beats
`LinkedDevicePulse` only when the sidecar answered, so the third stall alert
(*"A conexão direta parou"*, not queued) means either program stopped.

When a seller is removed, moves organization, re-pairs their handset to
another number or unpairs it, their device is ended in the same transaction
and `UnlinkLinkedDeviceFromPhone` removes it from the phone after commit,
retrying for a day while the sidecar is down.

The tables come with the ordinary deploy's migrations. Then, from Laravel:

```bash
sudo -u www-data php artisan direct:pair <user-id>    # prints the code, waits for the phone
sudo -u www-data php artisan direct:status            # syncs every live device, prints the fleet
sudo -u www-data php artisan direct:unlink <user-id>  # removes it from the phone
sudo -u www-data php artisan direct:resume-fleet      # clears a fleet stop, after reading why
```

**A data-deletion request.** The public `/data-deletion` page promises that
deleting an account also ends its direct connection, wipes the session's keys
kept on our server and removes the messages that came in through it. Only part
of that has a command:

1. `direct:unlink <user-id>` ends the device and removes it from the phone, and
   the sidecar wipes the session's store on `ended` — the Signal keys, any held
   history, the exclusion codes. Run it first, so nothing more arrives while
   the rest is done.
2. Removing the account's data — the user, the customers and interactions
   associated with it — has no command and no screen. It is a manual write in
   production. The one deletion the product does by itself is per chat: "É
   pessoal?" on a customer (`MarkChatPersonal`) deletes what the direct connection wrote for
   that chat, its files, summaries and scanned agenda entries, and excludes the
   number in the sidecar.

`www-data` has to reach the control port, which the `<direct-user>` egress
rules must allow back out: replies on an established connection need an
`ESTABLISHED,RELATED` accept ahead of the REJECT. `direct:status` answering
is the check; `The direct-connection sidecar is not answering` with the program
running is the firewall.

A deploy does not restart the program (it is outside `[group:akop-pro]`), and
restarting it reconnects every seller, so updating it is opt-in:
`envoy run deploy --direct` runs the install above
and restarts it after the deploy. The plain deploy warns when `direct-connection/`
changed and `--direct` was not passed; `envoy run direct --direct` then updates
the sidecar alone, without deploying again.

A session that stopped on its own — the decryption breaker (`breaker_open` in
the log), a replaced connection, a reconnect storm — stays stopped until a person
reads why (`direct:status`) and runs `php artisan direct:resume {user}`. On
Mondays, `akop:protocol-upstream --mail` tells the ops inbox when the reference
project changed a file our client was read from, or a watched path no longer
exists there; after reading the diff and adjusting our client, move
`akop.direct.upstream.pinned`, and `akop.direct.upstream.paths` with it when the
reference moved its files. Its log is
`/var/log/akop-pro-direct.log`, with the same no-numbers, no-content rule as the
spike's.

Before trusting a change to the client, run the live checklist at the end of
`direct-connection/README.md` with the owner's number.

If a run stalls after `starting`, the firewall or the proxy refused something:

```bash
journalctl -k --since "-5 min"                 # what the firewall dropped, if it logs
journalctl -u <proxy-service> --since "-5 min"  # what the proxy refused
```

---

## Commands

```bash
# Start dev environment (all services in parallel)
composer dev
# Runs: php artisan serve, queue:listen, pail, and vite

# Rebuild the database end to end: fresh migrations (on the owner connection),
# the application user's GRANTs, the demo seed (on the application connection)
# and a support account. See "Rebuilding the database" below for why the order
# and the two connections are the whole point
php artisan akop:setup
php artisan akop:setup --account-only   # just add a support login to the one you have

# Grants the support role to an account that already exists (--revoke takes it
# back, and ends any visit already in flight)
php artisan akop:superadmin voce@akop.pro

# Forgets support visits older than akop.audit_retention_months (24)
# Scheduled daily at 03:30; --pretend reports the cutoff without deleting
php artisan superadmin:prune-audit-log

# Forgets failed_jobs rows older than akop.queue.failed_retention_days (30)
# Scheduled daily at 03:00 with --hours=720. Read them before they go:
php artisan queue:failed
php artisan queue:retry all

# How the home's "Para decidir hoje" questions were answered, per kind of
# question: accepted / put off / dismissed / undone (--days=30 by default)
php artisan akop:follow-up-report --days=7

# Prepare the test database (once — roles + akop_pro_testing)
composer test:db

# Run tests (PHPUnit — this project does not use Pest)
composer test
# or: php artisan test tests/Feature/MyTest.php --filter test_name

# JS modules (Vitest + jsdom, tests/js/*.test.js)
npm test

# Warns about expired or expiring WhatsApp tokens, and about numbers gone quiet
# Queues an e-mail to each affected line's owner and to the admins; --no-mail
# runs the log only
# Scheduled daily at 04:00 São Paulo, written as bare local time like every
# other entry — see "The schedule" above and "Dates & timezone" in AGENTS.md
php artisan whatsapp:check-tokens --days=7 --silent-days=10

# Every figure AKOP Pro keeps, for the last seven days. Scheduled Mondays 07:00
# and sent whether or not there is news — the one exception to this project's
# report-by-exception rule, see "The weekly digest" above. --show sends nothing
php artisan akop:weekly-digest --show

# The standing check on "one phone line, one customer record"
# Scheduled Mondays at 07:30 with --mail, which writes to akop.ops_email and
# only when there is something to report
php artisan akop:phone-duplicates

# What the schedule will actually fire, and when. On the server, not here —
# a laptop's answer is about the laptop
php artisan schedule:list

# Code style
./vendor/bin/pint

# Build for production
npm run build && php artisan optimize
```

### Required environment variables

```env
# ── AI providers ───────────────────────────────────────────────────────────
ANTHROPIC_API_KEY=sk-ant-...
# OPENAI_API_KEY=sk-...   (only for a feature pointed at 'openai')

# Per feature: provider ('anthropic' or 'openai'), model and, for some,
# effort (how hard the model thinks: low, medium, high). Sonnet for what a
# salesperson reads, Haiku for the classifier and for the two analyses that
# run unasked on every conversation. The full list, with the value each
# feature runs on, is the AI block of .env.example — written out even where it
# equals the default, so the deployed .env reads as the list too.
# ModelCallContractTest holds .env.example equal to config/services.php, so
# the list is kept in one checked place rather than repeated here.

# ── Transcription of WhatsApp voice notes ──────────────────────────────────
# The one AI step that cannot use Anthropic: no Claude model accepts audio
# input and the API has no transcription endpoint. laravel/ai supports
# 'openai', 'elevenlabs' and 'mistral' here. `language` is not an
# optimization — told the audio is Portuguese, the model stops guessing
# between pt and es on the short, noisy recordings WhatsApp is full of.
TRANSCRIPTION_AI_PROVIDER=openai
TRANSCRIPTION_AI_MODEL=gpt-4o-transcribe
TRANSCRIPTION_AI_LANGUAGE=pt

# ── WhatsApp Cloud API (Meta Graph) ────────────────────────────────────────
# Test assets: App Dashboard → WhatsApp → API Setup
WHATSAPP_GRAPH_VERSION=v23.0
WHATSAPP_ACCESS_TOKEN=
WHATSAPP_WABA_ID=
WHATSAPP_PHONE_NUMBER_ID=

# Arbitrary token, chosen by you and repeated in Meta's dashboard when
# registering the webhook URL.
WHATSAPP_WEBHOOK_VERIFY_TOKEN=

# Meta app — exchanges the Embedded Signup code for the customer's token and
# validates the webhook signature.
META_APP_ID=
META_APP_SECRET=

# Embedded Signup configuration (Dashboard → WhatsApp → Configuration).
# Without it the popup has nothing to open, and Embedded Signup is the only
# way for a customer to connect their WABA. The configuration alone does not
# select Coexistence — what replaces the WABA selection screen with "connect
# an existing account" is `featureType: 'whatsapp_business_app_onboarding'`
# in the FB.login extras (resources/js/modules/whatsapp-signup.js).
WHATSAPP_SIGNUP_CONFIG_ID=

# ── WhatsApp assistant (AKOP Pro's own number) ─────────────────────────────
# The number salespeople write *to*, as opposed to the customers' numbers
# above. Each falls back to the corresponding WHATSAPP_* value when unset, so
# a single-number development setup needs none of them.
WHATSAPP_ASSISTANT_WABA_ID=
WHATSAPP_ASSISTANT_PHONE_NUMBER_ID=
WHATSAPP_ASSISTANT_ACCESS_TOKEN=

# The dialable number, E.164 without "+". PHONE_NUMBER_ID above is Meta's
# internal handle and cannot be written to; this is what builds the wa.me link
# the salesperson taps to pair, so with it unset the pairing card has nothing
# to point at and says so.
WHATSAPP_ASSISTANT_NUMBER=

# Signing up by messaging AKOP Pro's own number.
#
# `ENTRAR` is always answered — it arrives prefilled from a wa.me link, so
# nobody types a keyword. This governs the *other* case: one short hint to a
# handset that wrote something else. It is the only outbound message in the
# application that goes to somebody who has never identified themselves, and
# the first thing to switch off if the WABA's quality rating moves. The cap is
# a tripwire, not a capacity limit. Both default sanely.
ONBOARDING_COLD_REPLY=true
ONBOARDING_COLD_REPLY_DAILY_CAP=200

# The assistant's classifier (ASSISTANT_AI_*) is in the AI block of
# .env.example with the other features. Only what the shortcut table does not
# already recognize reaches it — see "WhatsApp assistant" below.
```

Every account is created from a handset — messaging the assistant's number,
directly or through an organization's join link — and **no way in sets a
password**. See [One door: the handset](#one-door-the-handset).

Importing the phone's history has **no** env var: it is each organization's LGPD
decision and lives in `organizations.import_whatsapp_history`. See
[Things to watch → Embedded Signup](#things-to-watch) for the decision gate and
why it is a disabled button rather than a dialog.

The model behind every call is recorded in `usage_events.model`, which is how
an audit of which provider produced what is answered.

---

## Multi-tenancy — Organizations

Every user belongs to an `Organization`. The `BelongsToOrganization` trait
automatically:

- **Scopes all queries** to `organization_id = currentOrganization()->id` via a global Eloquent scope
- **Sets `organization_id`** on record creation if not explicitly provided
- **Refuses the query outright** when no organization has been entered, outside
  production — see [Anything outside a request enters the tenant
  itself](#anything-outside-a-request-enters-the-tenant-itself--and-leaves-it)

Twenty-one models carry it: `AgendaEntry`, `AssistantMessage`, `Company`,
`ConversationHighlight`, `ConversationInsight`, `ConversationShare`,
`Customer`, `Deal`, `DealStage`, `FollowUpAnswer`, `Interaction`, `Media`,
`NoticeSend`, `OrganizationInvite`, `UsageEvent`, `User`, `WhatsappAccount`,
`WhatsappLinkedDevice`, `WhatsappLinkedDeviceEvent`, `WhatsappNumber` and
`WhatsappSignupSession`.

**The trait is not the same list as RLS, and the gap is one model.** Twenty of
those twenty-one sit on tables under a `tenant_isolation` policy, so the global
scope and the database agree. `User` is the exception — `users` is deliberately
outside RLS (the section linked above says why), which means it is the one table
where the PHP scope is the *only* boundary, and the
`withoutGlobalScope('organization')` sites that read across organizations are
mostly on it. Read those with that in mind.

Two models deliberately do **not** carry the trait even though they have an
`organization_id` column, and both say so in their own docblock:
`WhatsappOnboarding` (for most of its life the row predates the organization it
will create) and `SuperadminAuditLog` (the column names the organization a
support visit entered, not the tenant the row belongs to — the log is AKOP Pro's
record, not the customer's).

The current organization is resolved by the `SetCurrentOrganization` middleware (runs on the `web` routes) — from `auth()->user()->organization_id`, **never** from the relation: `organizations` is under RLS and `$user->organization` before `set_config` would return null. See [`organizations` is under RLS; `users` is not](#organizations-is-under-rls-users-is-not).

### Anything outside a request enters the tenant itself — and leaves it

`SetCurrentOrganization` resolves the organization from `$request->user()`. A
queue worker, a scheduled command and a webhook handler have no request, so
`app.organization_id` is empty there — and an empty variable matches no policy.
The failure makes no noise whatsoever: a `find()` returns `null` (reads as "the
row was deleted") and an `update()` matches zero rows (reads as "saved"). Nothing
in the log.

So a job carries the `organization_id` in its payload — never resolves it by
loading a model first, which is the read the policy is already blocking — and
enters the tenant through **`Tenancy::runFor()`**, the only sanctioned way in:

```php
public function handle(ConversationInsightService $service): void
{
    Tenancy::runFor($this->organizationId, fn () => $this->maybeRun($service));
}
```

Two properties, and the second is the one a hand-written `try/finally` gets
wrong:

- **It always leaves.** `set_config` is session-scoped and does not roll back, so
  a tenant left standing is inherited by whatever the worker picks up next, which
  then reads and writes into the wrong organization.
- **It restores what it found, rather than clearing.** Entering a tenant nests in
  practice: a job may run inline (the `sync` connection, or a chained command),
  and a `forget()` on the way out clears the tenant its *caller* is still
  standing in — every write after that point refused by the policy, silently,
  after the salesperson has already been told the work is on its way.
  `HandleAssistantCommand::run()` carried a defensive re-assert for exactly that
  until the restore made it unnecessary.

**`failed()` needs the same treatment, and no framework mechanism will do it for
you.** Marking a row failed is an UPDATE, filtered like everything else. Job
middleware is the obvious way to remove the repetition and cannot reach here:
`CallQueuedHandler::failed()` calls `$command->failed($e)` directly, outside
`dispatchThroughMiddleware()`. A middleware-based tenant would work in `handle()`,
do nothing in `failed()`, and leave the record sitting on `processing` with
nothing raised anywhere.

Three things back that up, and none of them replaces getting it right:

- **Forgetting is never silent, in any environment.**
  `Tenancy::onMissingTenant()` in `AppServiceProvider` decides how loud.
  Outside production it is `Throw`: the `organization` global scope raises
  `MissingTenantException` instead of filtering nothing, and the bug stops the
  world where a developer is standing. In production it is `Report`: the
  exception goes to the log and the query is left to run, so RLS filters it to
  nothing exactly as it did before the guard existed.

  The asymmetry is the point, and it is **not** the `Model::shouldBeStrict()`
  bargain of "off where it would be seen". What the guard is for is the *alert*;
  raising is only how development delivers it. The query in production was
  already returning empty, so raising there would convert a quiet bug into a 500
  for the customer — worse than the silence it replaces — while reporting leaves
  behaviour untouched and still tells us. Under `Report` each table is reported
  once per process, because the scope runs on every query and a loop over a
  thousand rows would otherwise make the alert the outage.

  Which of the two a process gets is `MissingTenantAction::forProcess()`, and it
  reads the **audience** rather than the environment — the concession above is
  spent on the customer waiting at the far end of the work, so a process with no
  such customer does not get to spend it. There is one today: `artisan tinker`
  raises in production too. A person is at the prompt, and reporting there costs
  twice — they read the empty collection as the state of the database and act on
  it, and the log files the session as a product error against nothing. The
  scheduler and the queue worker stay on `Report`, which is why the check is
  `runningConsoleCommand('tinker')` and not `runningInConsole()`.

  A cross-tenant look from `tinker` on production needs
  `Tenancy::runFor($id, …)` or the owner connection
  (`Model::on(TenantDatabase::OWNER_CONNECTION)`). Dropping the scope is not
  enough there: `withoutGlobalScope('organization')` removes the *Eloquent*
  half, and RLS still filters the application connection to zero rows.
- **The escape hatch is the one already in use.** A read that is global on purpose
  drops the scope by name (`withoutGlobalScope('organization')`) and never reaches
  the guard — there are 28 such sites, and they are why the guard sits in the
  scope rather than deeper. Deliberately the only opt-out: with two of them the
  next author picks the one that means "silence this" over the one that means
  "this read is global".
- **The worker clears a leaked tenant between jobs**, on `Queue::looping`. Not
  `after`/`failing`/`exceptionOccurred`: those fire around *a job*, and under
  `sync` a job runs nested inside its caller's tenant, so clearing there would
  reintroduce the exact bug the restore fixes. `Looping` is the boundary where
  "no tenant" is the only correct answer, and the check only writes when
  something actually leaked — it also fires on the passes where the queue is
  empty.

A method that genuinely runs with no organization carries
`#[WithoutTenant('why')]`, and `TenancyContractTest` asserts that set in full,
reasons included — five today, across `ProcessWhatsAppWebhook`,
`SendOnboardingReply` and `ImportWhatsAppBusinessAppData::failed()`. The same
test refuses a bare `useId()`/`forget()` pair anywhere under `app/Jobs`, so the
shape `runFor` replaced cannot come back one job at a time.

Two files legitimately keep a different shape, and this README describes them as
they are: `RecordWhatsAppEvent` and `RecordAssistantEvent` switch tenants per
webhook entry inside a loop and clear once at the end, which is the webhook's own
shape; `CheckWhatsAppTokens` enters tenants only to *name* them in a log line,
under one outer `finally`.

### Registration flow

On sign-up, an `Organization` is **created automatically** from the user's name — no extra form field required:

```
POST /cadastro
    │
    ├─ CreateOrganization->handle($request->name)
    │     ├─ Tenancy::reserveOrganizationId()   nextval + enters the tenant
    │     └─ Organization->save()               the row is born inside it
    └─ User::create(['organization_id' => $org->id, 'role' => 'admin', ...])
```

A direct `Organization::create()` does **not** work: the RLS policy on
`organizations` requires the row to belong to the current tenant already at
INSERT time. Every new sign-up goes through
`App\Actions\Organizations\CreateOrganization`.

The org name defaults to the user's full name and can be renamed later in Settings.

### One door: the handset

Every account is created from a handset. There is no web sign-up, no join
form on `/entrar/{code}` and no "add member" on the team screen; the way in is
`ENTRAR` on WhatsApp, and **not one way in sets a password** — a
password is optional and only ever chosen through a signed link to a verified
inbox, asked for from the profile.

| Way in | What the person proves | What it creates |
|---|---|---|
| **`ENTRAR` on WhatsApp** | possession of a handset | a new organization, its administrator |
| **`ENTRAR <código>`** — what `/entrar/{code}` and the team link send | the same, plus a live team link | a salesperson on that team |
| `/register` | — | nothing: the page's one action is the `ENTRAR` link |
| `/entrar/{code}` | — | nothing: the page's one action is the `ENTRAR <código>` link |

Both pages name the other door — *Foi convidado para a equipe de alguém? Não
crie uma conta nova — abra o link que a pessoa te enviou.* — because the commonest
mistake is somebody invited founding an organization of their own; the bare
`ENTRAR` reply says so too, and `ENTRAR <código>` then `TROCAR` undoes it (see
*Changing organization*).

### Sign-up over WhatsApp

The shortest path in, and the only one: the person taps a `wa.me` link, sends
the message it has already written for them, and says their name.

```
inbound "ENTRAR"                      (or "ENTRAR <código>" to join a team)
    │
    ├─ ProcessWhatsAppWebhook           entry.id says this is our own WABA
    ├─ RecordAssistantEvent             no seller behind this number →
    └─ AdvanceWhatsappOnboarding        the script, deterministic, no AI
          │
          ├─ "Isto cria uma organização nova… só preciso do seu nome"
          │
          └─ CompleteWhatsappOnboarding
                ├─ CreateOrganization  (or JoinOrganization, with a code)
                ├─ User::create([name — no password, no address])
                └─ PairSellerNumber->bind()       the handset, already verified
```

The reply is three lines, the same for a founder and a joiner: *AJUDA* opens the
help menu, a one-time link opens the site, and the next step is connecting the
account to the person's WhatsApp to sync their messages. That step is only
*named* — where to do it, and the history decision that comes before it, are the
site's to show once the person is in. A connect link and an explanation of
Organização → WhatsApp were here before, and they were more than a simple
onboarding should carry.

#### The sign-up ends with a sign-in link

`MagicLoginLink` puts `/login/link/{token}` in the welcome, so the person goes
from the chat to the site in one tap instead of a second trip to the login page.
The reply to a `LOGIN` code carries the same link, for the reason given under
"Signing in from the handset". Those are the only two messages that mint one.
It is a bearer credential in a thread that can be forwarded, and it is
acceptable because of how little it can do:

| Property | Where | What it prevents |
|---|---|---|
| 15 minutes, single use (`Cache::pull`) | `MagicLoginLink` | a forward found later opening anything |
| GET only shows an *Entrar* button; POST redeems | `MagicLoginController` | a link preview or scanner spending it, or another page firing it |
| re-reads the account, refuses an unpaired handset | `MagicLoginLink::user()` | a link outliving the phone it was sent to |
| refuses the hardened mode | `MagicLoginController::store()` | a way around the password for accounts that chose one |
| announced on the handset with `ENCERRAR` | `SendAccessNotice` | a sign-in nobody hears about |
| refuses a token issued at or before `sessions_revoked_at` | `MagicLoginLink::user()` | a forward outliving the `ENCERRAR` meant to end it |

The token is kept hashed in the cache. A redelivery that reaches completion again
does not mint another link; it gets the login page and *Entrar com WhatsApp*.

The account is usable from the chat immediately — the number is bound and
verified, so the assistant answers on it from that moment, and the same handset
signs in on the web.

**It bends one documented rule, narrowly.** `RecordAssistantEvent` answers an
unrecognized number with silence, because an auto-responder is a spam amplifier
carrying our name and our quality rating. Sign-up cannot be silent, so the
opening is narrowed instead of removed: **`ENTRAR` is the second thing an
unrecognized number may send**, next to `PAREAR`. It arrives prefilled from
`wa.me?text=`, so nobody types a keyword — what it buys is that merely *learning*
the number is not enough to make AKOP Pro emit anything.

Everything else still gets the silence it used to, bar **one hint per handset per
day**, under a global daily cap, switchable off from the environment
(`ONBOARDING_COLD_REPLY`). Three more ceilings bound a conversation that has
started:

| Ceiling | Where | What it prevents |
|---|---|---|
| 3 unusable answers | `WhatsappOnboarding::MAX_INVALID_ANSWERS` | one outbound message per inbound one, forever |
| 6 hours | `STALE_AFTER_HOURS` | a message tomorrow read as the name asked for yesterday |
| repeated `wa_message_id` | `last_wa_message_id` | Meta's redelivery running completion again |

**No classifier anywhere on this path.** The assistant pays a model to read free
text because a salesperson's question has unbounded shape; "what is your name"
does not. A model here would be a paid call and a few seconds per step, sitting
between a stranger and an account, behaving unpredictably.

**`whatsapp_onboardings` is outside RLS, and it is the strongest case in the
application for it.** `users` and `superadmin_audit_log` are readable across
tenants; this one has no tenant *to be outside of*. For most of its life the row
predates the organization it will create, so `organization_id` is not merely
unset — a nullable column under `tenant_isolation` would be invisible to the very
process writing it, and the sign-up would fail by reading its own state back as
absent. `RowLevelSecurityTest::test_the_tables_outside_rls_are_the_ones_meant_to_be`
names all five so a sixth is a deliberate edit rather than an omission.

The fourth is `whatsapp_service_counters`, for the opposite reason: not a
tenant that does not exist yet but one that must not be split — see
"The 1,000 is a count" under the price tables. The fifth is `scan_tallies`,
AKOP Pro's own measurement of the conversation scan's model, read by the weekly
digest across every organization: a day, a model, an effort and counts, with no
tenant data in it — see "The weekly digest is the one thing that writes on a
quiet week".

Its `replies_sent` column is a cost meter that exists because the ordinary one
cannot reach here: `usage_events` is under RLS and needs an organization, and
there is none yet by definition. Every line of a sign-up conversation is billed
at the service rate, and this column is the only place that cost can be counted.
Even the completion message, which
does have an organization by then, is counted there rather than billed to the new
tenant: what it cost to acquire a customer is AKOP Pro's own number, and putting
it on that organization's first invoice would be charging them for their own
sign-up.

### The e-mail is optional, and counts only once verified

An address is contact data — recovery and notices — and not the key of the
account (`users.email` is nullable). With the handset as identity, an address is
something anybody holding the phone can type, so **it is used for nothing until
it is verified**: `User::mailableAddress()` returns it when `email_verified_at`
is set and null otherwise, and every send to a user goes through it.
`MailRecipientContractTest` refuses a `Mail::to()` under `app/` that does not,
unless it is on an excused list with its reason — the verification code and the
change notice, which must reach an unproven or departing inbox by design, and the
staff alerts.

```
PATCH /{user}/email                 profile.email.update    (self only)
    └─ VerifyEmailAddress::request()   pending_email + a 6-character code, 30 min
                                       mailed to the new address — `email` untouched

POST  /{user}/email/confirmation    profile.email.confirm   (self only)
    └─ VerifyEmailAddress::confirm()   email = pending, email_verified_at = now
                                       └─ EmailAddressChanged to the verified
                                          address the account just left
```

Five things hold it up:

- **`email` never changes before the code comes back.** It is what signs in with a
  password and what recovery mails, so a typo written there would take both at
  once. The request waits in `pending_email`.
- **The code is answered only from inside the account.** There is no public page
  for it. An administrator who types their own address onto a member receives
  the code and still cannot use it, which is what keeps "edit a colleague's
  e-mail, then *esqueci a senha*" from being an administrator choosing somebody
  else's password. An address typed on the team screen goes through the same
  code (`UpdateMember` → `VerifyEmailAddress::request()`).
- **Asking never says whether an address is taken.** Neither form checks, so
  nobody signed in can find out who else has an account; `confirm()` says it, to
  whoever proved they read that inbox. The reset page answers a bad token and an
  unknown address with the same sentence, as `ForgotPasswordController` does.
- **Opening the signed password link verifies the address it was mailed to**
  (`InvitationController::store()` → `markConfirmed()`), so an invitation or a
  WhatsApp sign-up needs no code.
- **Recovery is verified-only at both ends.** `ForgotPasswordController` finds
  only verified addresses, so no token is minted for a mail that will never go,
  and `User::sendPasswordResetNotification()` refuses too. An unverified address
  is answered exactly like an unknown one.

Where a verified address is missing, things degrade rather than break: the
weekly duplicate report skips that salesperson, the token and silence alerts skip
that line owner or administrator — and log an error (`AlertHasNoRecipient`)
when neither the line's owner nor any administrator can be reached, because an alert that reaches
nobody is the outage it exists to announce. Screens that name the account use
`User::accountLabel()`, which falls back to the handset.

There is no deadline on verifying: an account with no confirmed address keeps
working, and the assistant keeps answering its handset — an optional field must
not be able to switch the product off.

### The signed password link

Nobody joins a team by being added: people come in through the team's link,
from their own handset. The signed link reaches one person: an account with no password asking for one from its own
profile (`SendPasswordSetupLink`, to a verified address).

```
POST /{user}/password/link                     profile.password.link — self only
    └─ SendPasswordSetupLink->handle($user)
          ├─ URL::temporarySignedRoute('invitation.create', 7 days, [user])
          └─ Mail::queue(PasswordSetupLink)      to the verified address only

GET  /convite/{user}?expires=…&signature=…     the person opens the link
POST /convite/{user}?expires=…&signature=…     sets the password, lands signed in
```

**`users.password` is nullable, and every account starts without one.** No extra
column, no token table. What falls out of it:

| Property | Why |
|---|---|
| the link is single-use | accepting fills the password; a second visit finds it filled |
| no password, no password sign-in | `EloquentUserProvider::validateCredentials()` refuses a null hash |

Things worth knowing before touching it:

- **The signature is the whole authorization.** Binding on that route runs with no
  tenant, and `BelongsToOrganization`'s scope adds no constraint without one — so
  unsigned, the endpoint would resolve any user in the database by id and set
  their password. GET and POST share the URI so one signature covers both, and the
  form posts to `request()->fullUrl()`; `current()` would drop the signature.
- **A signature cannot be revoked.** The one way to take back a live link is to
  remove the member — binding excludes soft-deleted users, so both verbs 404.
- **It is refused to an account that has a password.** The link sets one without
  asking for the current one, so there it would be a way around "Alterar senha";
  and it goes only to a *verified* address, so an administrator who edits a
  member's e-mail cannot point it at their own inbox.
- The route sits **outside** the `guest` group on purpose: the person asking for
  it is usually signed in from their handset, and must not be bounced away.

### The team's permanent join link

The only way anybody joins a team: one link the administrator shares. It leads
the Equipe section of `/organizacao`, with a copy button, a `wa.me` variant, and
the number of people who have come in through it.

```
POST /organization/join-link                   admin presses "Gerar link"
    │
    └─ IssueJoinLink->handle()                 one transaction
          ├─ OrganizationInvite::live()->update(revoked_at)   the old one dies
          └─ OrganizationInvite::create([code, created_by])

GET  /entrar/{code}                            a page whose one action is the
                                               "ENTRAR <código>" link — creates nothing
inbound "ENTRAR <código>" → the sign-up script → JoinOrganization->handle()
          └─ User::create([role: salesperson — no password, no address])
             then the handset is bound
```

It is a **bearer credential** — no signature, no expiry, and it names an
organization rather than a person. So what makes it acceptable is not that it
goes stale but what holding it is *unable* to do:

- **It cannot confer authority.** `JoinOrganization` hard-codes
  `UserRole::Salesperson`, and there is deliberately no `role` column on
  `organization_invites`: a stored role puts "whoever holds the URL becomes an
  administrator" one bad afternoon away. Promotion stays an explicit act on the
  team screen, by somebody who already holds the role.
- **It cannot produce a session.** The page creates nothing, and the account the
  WhatsApp conversation creates signs in only from the handset that held that
  conversation — the code alone gets nobody in.
- **It rotates rather than expires.** Issuing revokes the previous row in the same
  transaction, so there is never a moment with two live codes — two would make
  revoking the first feel like it did nothing. The retired rows are kept, because
  "which link did this person come in through" is asked *after* something has
  gone wrong.

**Resolving a code is the seventh `SECURITY DEFINER` function.** The visitor has
no tenant and `organization_invites` is under RLS, so a plain read returns
nothing and a perfectly valid link would read as a typo.
`akop_organization_invite_organization_id(text)` returns an organization id and
nothing else; the caller enters that tenant and reads the invite back through the
ordinary policy. It answers for revoked codes too, on purpose — the caller
already holds the code, so an id tells them nothing new, while the state read a
line later is what turns "invalid link" into "this link was replaced, ask for the
new one". A mistyped character and a revoked link are different problems.

The route constrains `{code}` to the alphabet invites are minted from, so a
probed URL is a 404 at the router rather than a database lookup. An unknown code
never names the organization — otherwise guessing would be a way to discover who
uses AKOP Pro.

### Changing organization — from the handset, join first

A person belongs to one organization. Somebody who already has an account — a
test, a mistake, a bare `ENTRAR` from the sign-up page — and is then invited to a
real team sends that team's `ENTRAR <código>` from the same handset:

```
inbound "ENTRAR <código>" from a known number     RecordAssistantEvent, before the classifier
    └─ RequestOrganizationMove                     replies throttled per account
          ├─ no code            → "Esse número já tem conta… na {X}"
          ├─ dead / own team    → said so
          ├─ MoveToOrganization::refusal()        the rule for leaving
          └─ hold() + "…Responda TROCAR"           cache, 10 min, one per person

inbound "TROCAR" with a request pending           else ordinary text
    └─ MoveToOrganization::handle()                Cache::pull — runs once
          ├─ refusal() again, invite re-read
          ├─ JoinOrganization (no address) + bind() the handset   ← join first
          └─ RevokeSessions + RemoveMember on the old row          ← remove second
```

**The rule for leaving** is one sentence: afterwards the old organization is
either empty or still has an administrator. Refused beside it, both about a Meta
connection with nobody behind it: a person whose login handset *is* a connected
line, and an organization that would be left empty with a connected account.

**Join first, remove second.** If the join fails nothing has changed; if the
removal fails the person has two accounts and the handset on the new one — never
none. The name and the handset go along; the data, the password, the hardened
mode, the address and the role do not. The old organization is left standing with
its data, and `RemoveMember::retireLastMember()` — named, and called only from
here — is the one way an organization is ever emptied. `TROCAR` is recorded under
the account the handset belongs to *after* the move, because that is the tenant a
redelivery resolves to, and the unique index on `wa_message_id` sees every tenant
while the redelivery guard sees one.

On the web, `/entrar/{code}` offers no form to somebody already signed in: it says
they are already on that team, or offers the same "Entrar pelo WhatsApp".

The model stays **one person, one organization**. Out of it on purpose:
bringing the old organization's data along, merging organizations, belonging to
two at once, and nested organizations (head office and branches). Nothing in the
schema models a parent.

### Setting up WhatsApp — one card on the home

Putting somebody's WhatsApp into AKOP Pro is two steps — registering the
handset (`PAREAR`) and connecting it through the direct connection — and they live together,
in order, on the person's own home, so whoever sets it up sees both and how
many are left. `App\View\Components\Profile\WhatsappSetup` draws them:

| Step | What it is | Done when |
|---|---|---|
| 1 · **Cadastre e confirme seu telefone** | the pairing, polled while a code is outstanding | `User::hasVerifiedWhatsapp()` |
| 2 · **Conecte seu WhatsApp** | the direct connection: the risk notice, then the pairing by code or QR Code | the device is `connected` |

**The connection is the same for a WhatsApp Business app and a personal
WhatsApp** (owner, 2026-11-28). Meta's Embedded Signup asked for a Facebook
login administering a Business Portfolio, and that is where sellers gave up;
The direct connection reads either app, records which one it is (`platform = smbi` marks a
Business app), and shows both the same risk words (`RiskNotice`). No role waits
on another: there is no history question before it.

**The organization's history decision governs the direct connection too, read at pairing
and fixed there** (`PairLinkedDevice::importsHistory()`, sent to the sidecar
and kept on the device as `imports_history`). "Não importar" pairs without
history: the seller still triages — the list of chats is the one up-front way
to keep a personal one out — and the kept chats enter from the connection on,
with none of what was on the phone. "Importar" and undecided both go to the
triage with 90 days of history (owner, 2026-11-28): the seller's per-chat
consent is finer than an all-or-nothing import, and an undecided organization
keeps nobody waiting for an administrator. The sidecar is what enforces it —
`Capture::submitTriage()` reads the mode from the session's own state, never
from the request. A decision changed afterwards applies to the next pairing;
nothing fetches history after one. `/organizacao` is where an administrator
decides or revises it, the radios unchecked and an answer required, so an empty
Salvar records no "não importar" nobody chose.

Each screen is a function of the facts on record (`screen()`):

| Facts | Screen |
|---|---|
| no verified handset | `phone` |
| a device pairing | `linked-pairing`, polled |
| a device the fleet stop holds (`stop_reason = fleet_stop`) | `linked-held` — it comes back with the resume, so no Desconectar |
| a device otherwise stopped | `linked-stopped`, with Desconectar |
| a line connected, either channel | `done` |
| a Coexistence line `token_expired` or `silent` | `reconnect` — Meta's popup |
| nothing, the direct connection taking pairings | `connect` |
| nothing, the channel switched off or the fleet stopped | `unavailable` |

**Meta's popup is only for renewing a line already connected through
Coexistence.** That screen keeps what a Coexistence connection needs: the
organization's history decision before the popup (Meta's import window governs
it and never reopens — asked of an administrator, shown as a wait to everybody
else), the number named before the popup opens, and who may open it —
both through the session-backed `whatsapp.signup.*`, open to an
administrator or to the line's own holder (`WhatsappAccountPolicy::renew`).
The server holds the rule the screens follow: `ConnectWhatsappAccount` refuses a
number the organization does not already read, before anything is kept
(`guardOnlyRenewals()`), except for the superadmin on the App Review evidence
screen.

**A stop of the channel is a screen, not a refusal.** With the direct connection the one way
in, the config switch off or a fleet stop means nobody new connects, so the
flow says the connection is paused and the home shows one line with no button.
`App\Support\LinkedDevice\FleetState` is how Laravel knows about a fleet
stop: `direct:drain` records the sidecar's `GET /fleet` on every pass, a cold
cache reads as running, and a stop is mailed to `akop.ops_email` once per stop
(`LinkedDeviceFleetStopped`, not queued). `php artisan direct:resume-fleet`
clears it, after reading why it happened.

A change of state moves rather than blinks: the step that finished settles, its
bar fills, its tick lands, the next step rises in. The card is re-rendered whole
by the pairing poll every three seconds, so the motion cannot simply play on
render — the Blade names each part by what it says (`data-ak-step-key`,
`step1:done`, `bar1:on`) and `step-progress.js` animates only the names that
were not on screen the last time this card was seen, remembered in
sessionStorage so the reload that ends Meta's popup counts too. Under
`motion-safe`, and nothing on a first sight.

The account modal's "Meu WhatsApp" keeps only what there is to adjust once the
handset is registered — notices, the hardened sign-in, disconnecting — and
points at the home otherwise. `WhatsappSetupTest` holds every state.

### Renewing a Coexistence line — the line is the login handset

Embedded Signup is kept for one thing: renewing a line already connected
through Coexistence, whose token expired or that went quiet. A new number
connects through the direct connection ("Setting up WhatsApp", above), and the server holds
that rather than the screens: `ConnectWhatsappAccount::guardOnlyRenewals()`
refuses, before anything is kept, a connection whose WABAs are all new and
whose number is not a line the organization already reads. The superadmin is
the one exception, for the App Review evidence screen (`/whatsapp`), which
demonstrates the flow on AKOP Pro's own organization.

```
setup flow, `reconnect` screen       an administrator, or the line's own holder
POST /whatsapp/signup/session        Meta's session logging     (WhatsappAccountPolicy::renew)
POST /whatsapp/signup/finish         the code → CompleteEmbeddedSignup → ConnectWhatsappAccount
```

**The line is the renewing person's login handset, and nothing else.** Meta's
popup cannot be told which number to accept, so the screen names the number
before it opens and the connection is **refused afterwards** for any other,
between the reads from Meta and the first write: no token stored, no number
recorded, no webhook subscribed, no history import. With a number reported by
the popup that number must match the handset (`PhoneNumber::matches()`, both
Brazilian spellings); with none, a WABA must hold it — unless every WABA is one
the organization already has, which is a token being renewed. Somebody with no
paired handset is offered no button and refused before Meta is called. A
refused line stays connected *at Meta* (a Coexistence number cannot be
deregistered through the API), so the refusal names both numbers and where to
disconnect in the app. Holding one line therefore renews that line and reaches
no other.

A connection never touches the login number: `ClaimNumberForSeller` writes
whose the line is and nothing more. And the reverse holds — pairing a
different handset, or unpairing, releases the lines the person owned.

**The organization's history decision still gates a renewal**, because Meta's
import window governs it and never reopens: with nothing on record the screen
renders the button disabled *and* `CompleteEmbeddedSignup` refuses regardless
— the gate belongs to the server, not to a disabled button.

**A shared line is one account's.** A reception or sales-desk number used by
several people is connected by making it an account of its own, signed in by
whoever sits at that phone. `users.whatsapp_number` is unique, so it cannot
also be several people's login.

`CompleteEmbeddedSignup` holds the import fan-out, the one piece here with no
second chance — Meta's window is 24h from the connection and does not reopen,
so a branch that got the target numbers wrong would lose a customer's entire
history with nothing to retry.

### Removing a member hands back their identity

`users.email` and `users.whatsapp_number` are **globally** unique, on plain
indexes that know nothing about `deleted_at`. Removal is a soft delete — the row
stays, because `interactions.user_id` still points at it and that history is the
reason to keep it. A member who left would go on holding both columns from a row
nothing in the product can see, and the next account to claim either would hit a
unique violation — a corporate phone passed to the next salesperson would answer
`PAREAR` with one.

`RemoveMember::releaseIdentity()` hands both back inside the same transaction.
The number is nullable and simply goes. The address is **parked, not erased** —
`joao@empresa.example.removido-42.invalid`, using the TLD RFC 2606 reserves so it
can never resolve, and the id so uniqueness does not depend on the address it
was built from. The name is already stored in plain text, so parking the address
exposes nothing new and keeps the row readable as a record of who it was.

`PairSellerNumber::claim()` also releases a handset from a soft-deleted holder
(`withTrashed()`: the index does not care about `deleted_at`, so neither can
that query), so a removed row still holding a number lets go of it on the next
pairing. It is idempotent.

### Changing your own password

Lives inside the account modal (`profile.edit`, opened from the header's
account popover — see [Architecture → Layout](#layout)), behind a collapsed
"Alterar senha" toggle instead of three fields shown on every visit; most
visits never touch it. The endpoint:

`PATCH /{user}/password` (`profile.password.update`), self-only by
`UserPolicy::update()`. It asks for the current password — holding the session is
not the same as knowing the account, and an unlocked machine is the ordinary way a
session outlives its owner.

It also closes what the old password opened — the other browsers and their
"lembrar de mim" cookies — through
`App\Actions\Auth\RevokeSessions`, the same lever a reset, a change of handset,
unpairing and the *Sair dos outros dispositivos* button pull (see
[Revoking sessions](#revoking-sessions)). The browser that made the change stays
signed in.

`App\Http\Middleware\AuthenticateWebSession` is the older half and still runs: it
drops a session whose stored password hash went stale. It subclasses Laravel's
`AuthenticateSession` only to skip itself when the default guard is not `web`:
the parent's `viaRemember()` has no meaning off the session guard, so acting
there would be useless at best and a 500 at worst.

### Revoking sessions

Laravel's lever for ending somebody's other sessions compares a password hash, and
returns early when the account has none (`AuthenticateSession::handle()`, first
condition); `logoutOtherDevices()` likewise needs a password to rewrite. The
session store cannot be asked either — Redis keys sessions by id, not by user. So
an account without a password, which is every account born from a handset,
would have no way to end the notebook left open.

The lever is a stamp. `users.sessions_revoked_at` records the last revocation;
`App\Listeners\StampSessionSignIn` writes the sign-in time into the session on
`Login`; `App\Http\Middleware\EndRevokedSessions` drops a session signed in before
the column — and one with no stamp at all, once the column is set, since that is
every session from before the lever existed. `App\Actions\Auth\RevokeSessions`
sets the column and rotates `remember_token`; its `exceptThisBrowser()` then
signs the asking browser in again, which is how the person pressing the button
stays.

| Trigger | Keeps the browser asking? |
|---|---|
| Changing the password (`ChangePassword`) | yes |
| Resetting it (`ResetPasswordController`) | there is none — the page is `guest` |
| Pairing a different handset (`PairSellerNumber::claim()`) | no — it arrives on the webhook |
| Unpairing (`PairSellerNumber::forget()`) | yes |
| *Sair dos outros dispositivos* (`profile.sessions.destroy`) | yes |

The column keeps microseconds (`User::sessionsRevokedAt()`), because at whole
seconds a session signed in a fraction of a second before a revocation would
compare equal to it and survive. The alternative to all of this was the
`database` session driver, whose table carries `user_id` and makes revoking one
`DELETE`; it was not chosen because it puts a Postgres write on most requests and
changes infrastructure this feature has no business changing.

Forgot-password answers identically whether the account exists or not, throttled
case included: a differing status or message turns the recovery form into a way of
finding out who is a customer here.

That silence has a cost. Because the screen says `passwords.sent` whatever
happened, **the two ways this flow can go wrong are both invisible from the
outside**, and each has its guard:

- The account not being found. `users.email` is stored lowercase (`User`'s
  mutator, and the `LOWER(email)` index behind it) while the broker looks it up
  with a plain `where` on the submitted string, so one capital letter would mean
  success on screen and nothing sent. `NormalizesEmail` applies to every request
  that reads an address as well as every one that writes one, and
  `EmailNormalizationContractTest` refuses a request carrying an `email` rule
  that neither normalizes nor is excused with a reason.
- The mail arriving in English. `Illuminate\Auth\Notifications\ResetPassword`
  is a message the app never wrote, and it would arrive in Laravel's own words
  while `lang/pt_BR/passwords.php` announced it in Portuguese.
  `App\Mail\PasswordResetLink` takes its place, in the app's own livery.

**The recovery mail is queued**, like every other Mailable here, which puts
recovery behind the worker: with the
queue stopped, the link is written to Redis and never sent, and the screen still
says it was. `QueuePulse` is what notices, and it is the reason the alarm
Mailables are the two that are *not* queued.

`password_reset_tokens` is the artifact that tells the two failures apart after
the fact: a row means the account was found and the mail was handed off, no row
means the lookup missed. Nothing prunes it — `auth:clear-resets` is not
scheduled — so the evidence outlives the token.

### Signing in from the handset — "Entrar com WhatsApp"

The login page leads with it, and for an account with no password it is the only
way in. The code names **no account**: whoever answers it from a verified handset
is who comes in.

```
POST /login/whatsapp                 ChallengeWhatsappLogin->open()     throttled per IP
    └─ cache: the code, 10 min; session: {mode: unbound, code, from}

inbound "LOGIN <código>"             → RecordAssistantEvent → confirm()
    └─ no account holds that code → answer(): sender = User::forWhatsappNumber($from)
          first answer wins (Cache::add); throttled per sending handset, silent past it
          └─ not hardened → reply(): SendAccessNotice "Código confirmado… toque para
                            entrar: /login/link/{token} … Responda ENCERRAR."

GET  /login/whatsapp/status          polled, one at a time, 3s apart
    ├─ hardened account   → challenge spent, page sent to e-mail + senha
    └─ otherwise          → Auth::login(remember: true), challenge spent

POST /login/link/{token}             the link in the reply, in whichever browser opened it
    └─ MagicLoginController → Auth::login(remember: true), SendAccessNotice "Novo acesso…"
```

**The code is answered where sending it left the person.** On a phone the
`wa.me` link takes them into WhatsApp, and the tab that opened the challenge sits
frozen in the background, often in a browser that nothing links back to
(Instagram's, an e-mail app's). So the moment a code that will sign somebody in is
answered, the reply carries a `MagicLoginLink`, which signs in whichever browser it
opens in. There are **two doors, each good once**: the tab still completes on its
own poll, and the link is independent of it. Neither spends the other, because on
Android a backgrounded tab can complete while the person is still in WhatsApp, and
a link that died then would leave them where they started. The reply hangs off the
`Cache::add` that records the answer, so a redelivered `LOGIN` sends nothing.

The reply is also the sign-in's announcement, which is why the tab's completion
sends none: one message per sign-in, sent when the code is answered rather than
when the tab polls. Redeeming the link announces again, and that second message
is the price of the one risk the link adds, a forward within its fifteen minutes.
A wrong code, an unknown number and a hardened account get no reply.

A button that *asked* for a message with a link was considered and refused: the
browser would have to name the account, which lets anybody make AKOP Pro's number
message any number, and a message we start is outside the 24h window, so it
needs a template — billed per attempt.

It is a device-code flow, and gives up what those give up: a relayed code — somebody
persuaded to tap a prefilled `LOGIN` — signs the relayer in, and so does a recycled
number. What answers it is the notice, billed to AKOP under its own
`UsageFeature::AccessNotice`, and the lever it names: `ENCERRAR` from the handset
(`EndSessionsFromHandset`) ends every session through `RevokeSessions`. Not
`sair`, which already means "stop the notices". After a
minute the page says what silence means — *"Se nada aconteceu, esse número ainda
não tem conta"* — to everybody alike, since it cannot tell the cases apart.

A password is optional. The hardened mode below needs one, so it cannot be turned
on without; an account without one asks for the link that sets it from the profile
(`SendPasswordSetupLink`, the invitation's signed link to a verified address).

#### Every way in returns to the page that asked for it

A link into the app — a notice on WhatsApp naming one customer — reaches a guest
as a redirect to the login page, and `redirect()->guest()` in `bootstrap/app.php`
keeps the URL they wanted. The password, the handset, the hardened mode and the
magic link all finish through `ReturnsToTheRequestedPage::afterSignIn()`, which
sends the browser there, or to the home when nothing was asked for. Until
2026-11-06 every one of them went to the home, so a notice whose session had
lapsed landed on the wrong screen.

Notice links carry no credential, by decision: the session `remember: true`
leaves on the phone usually opens them directly, and the magic link stays in
the two messages that sign somebody in, the sign-up's welcome and the reply to a
`LOGIN` code (fifteen minutes, single use, announced). Only the step that
grants the session reads the URL — `intended()` pulls it — so the hardened mode's
password step leaves it for the handset step that finishes. And only a page
navigation is remembered (`Sec-Fetch-Dest: document`): an attachment the timeline
lazy-loads after the session lapsed is a GET behind `auth` as well, and kept as the
destination it made the next sign-in open a bare image.

### Second factor over WhatsApp — inbound, and that is a cost decision

Opt-in, from the WhatsApp card on the profile ("modo protegido"). The screen shows
a code and the person sends it from their own handset; nothing is sent to them. An
account with it on is never signed in by "Entrar com WhatsApp" — the button would
otherwise be a way around its password.

```
POST /login                          password checks out
    │
    ├─ Auth::validate()              NOT attempt() — see below
    ├─ $user->wantsWhatsappTwoFactor()
    └─ ChallengeWhatsappLogin->issue()
          └─ session: {user_id, code, remember, from}     the *intent* to sign in

GET  /login/whatsapp                 shows the code + a wa.me link
inbound "LOGIN <código>"             → RecordAssistantEvent → confirm()
GET  /login/whatsapp/status          polled, one at a time, 3s apart → Auth::login() → redirect
```

**The direction is the whole design, and it is a cost decision before it is a
security one.** An outbound one-time password is an AUTHENTICATION template: billed
on *every* attempt, forever — every mistyped code and every abandoned login — and
it would force `WhatsAppCategory::Authentication` into existence, a category this
codebase leaves out on purpose so that a send which somehow became one lands
*unpriced* and visible rather than priced by a number nobody checked.

Inbound costs nothing and **keeps costing nothing after 2026-10-01**, when Meta
starts charging for free-form messages inside the 24h window. Not because the
window is free — it stops being — but because **there is no outbound leg at all**:
the browser is polling, the screen advancing is the confirmation, and a wrong code
gets the same silence a wrong pairing code already gets. A "você entrou!" message
would be a billed message telling somebody what their own screen just told them.
`WhatsappTwoFactorTest::test_confirming_sends_no_whatsapp_message_at_all` asserts
that, so it goes red the day one is added.

Four things carry it:

- **The code alone is not enough.** It has to arrive from the handset already
  paired to that account, which is what stops somebody who can *see* the login
  screen — over a shoulder, on a shared machine — from finishing it from their own
  phone.
- **`Auth::validate()`, never `attempt()`.** A correct password must not produce a
  session for an account carrying a factor. `attempt()` signs them in and leaves
  the factor as something to undo afterwards, one early `return` away from being
  skipped.
- **Unpairing turns it off in effect.** `wantsWhatsappTwoFactor()` requires a
  verified number, so a factor cannot outlive the handset able to answer it — that
  would be a lockout with no way out but support. It is not a way around anything
  either: unpairing takes the password, and so does turning the mode off (see
  [Changing the handset](#changing-the-handset-takes-more-than-a-session)). Arming
  it without a paired handset is refused for the mirror reason.
- **Unpairing is refused when the handset is the only way in.** An account with no
  password and no confirmed address (`User::hasWayInWithoutHandset()`) would be
  left with a login nobody can finish, and `ENTRAR` over WhatsApp creates a new
  account rather than returning the old one. The profile says what to do first —
  create a password or confirm an e-mail — instead of offering the button, and
  `destroyWhatsappPairing` refuses the request regardless of what was rendered.

The challenge is spent the moment the session is granted, so a tab that kept
polling cannot replay one confirmation into a second sign-in. The columns holding
it are absent from `User::$fillable`, like `is_superadmin` — they are written by
`ChallengeWhatsappLogin` and by nothing else, so no `update()` anywhere can mark a
challenge confirmed.

**The page has one poll out at a time** (`whatsapp-login.js`), and the first final
answer is the only one it reads. On a phone the person leaves the tab for
WhatsApp and the browser freezes it; an interval would hand back its missed ticks
at once on the way back, as several polls carrying the same guest cookie. The
first signs in and sets the new session's cookie; the rest find the challenge
spent, answer `expired`, and send the guest session's cookie back over it.
Whichever lands last decides the cookie and the redirect, so the person is signed
in, notified on the handset, and left on the login page. So the next poll waits for the previous answer, and coming back to
the tab (`visibilitychange`) asks at once rather than at the next tick.
`tests/js/whatsapp-login.test.js` holds both.

---

### Changing the handset takes more than a session

Whoever holds the handset holds the account, so an unlocked computer must not be
enough to change it. Three requests take the current password when the account has
one (`App\Http\Requests\Concerns\ConfirmsCurrentPassword`):

| Request | Route | Asked |
|---|---|---|
| Disconnect the number | `profile.whatsapp.destroy` | always |
| Issue a pairing code | `profile.whatsapp.pairing.store` | unless a live code is already on screen — whoever is there can use that one |
| Turn the hardened mode off | `profile.whatsapp.two-factor.update` | off only; turning it on takes nothing away |

They share one counter with the password change (`throttle:5,1,password-check`).
Limited one by one, each route would be five more guesses a minute.

**The owner is told by mail** (`AnnounceHandsetChange`, `HandsetChanged`), on a
replacement and on a disconnection, at the account's verified address. An account
without one is not told, and no WhatsApp message goes to the old number (owner,
2026-12-07). An account with no password has nothing to be asked for, so for it the
mail is the whole answer.

### Losing the handset

The handset is the identity, so losing it is the case the rest of this section
has to answer. There are three situations:

1. **With a live session:** pair the new handset (`PAREAR` from it), with the
   password if the account has one. That moves the number, revokes every session (the change of handset is a trigger)
   and releases the lines the person owned.
2. **No session, a verified address:** the ordinary password reset. *Esqueci a
   senha* mails the link to a verified address whether or not the account ever
   had a password, and the reset only writes the new one
   (`ResetPasswordController`, which pulls `RevokeSessions`). The person signs
   in with address and password, then pairs the new handset as in case 1. A
   dedicated "link a new number" page that also asked for the new handset was
   designed and dropped on 2026-11-05: it would guard nothing the reset does not
   already open to whoever holds the inbox.

   **Except in the protected mode.** There the password is followed by a code
   from the paired handset, which is the one that was lost, and unpairing needs
   a session. Such an account cannot be recovered. That is what a second factor
   is for, so it is accepted rather than worked around.
3. **No session and no verified address:** not recoverable by self-service, and
   not by support either. Rewriting somebody's identity is the class of act
   `GuardSupportSession` refuses throughout a visit. An account with no address
   says so on the profile: "Confirme um e-mail para recuperar a senha mesmo se
   perder o celular."

Also out of scope: passkeys or TOTP for the protected mode.

## WhatsApp Cloud API

Integration with Meta's Graph API. It covers two independent paths that use the
same HTTP client:

| Path | Token used | What for |
|---|---|---|
| **Test assets** (`WHATSAPP_*` in `.env`) | the app's own token | the `/whatsapp` screen, used to record the App Review video evidence |
| **Embedded Signup** | the customer's system token, saved in `whatsapp_accounts` | the customer connects their WABA; webhooks feed Customers/Interactions |

### HTTP client

`Http::whatsapp($token)` — macro registered in `AppServiceProvider::registerWhatsAppClient()`:
base URL `graph_url/graph_version`, `connectTimeout(5)`, `timeout(30)`.
With no argument it uses `services.whatsapp.token` (test assets); with a token it
operates on behalf of a connected customer; with an **empty string**
(`Http::whatsapp('')`) it goes without `Bearer` — that is how the OAuth endpoints
(`/oauth/access_token`, `/debug_token`) are called, since they authenticate
through the query string.

### 1. Embedded Signup

Through the **popup** (JS SDK) only. The redirect-hosted flow was removed: it
could never serve Coexistence — with no popup there is no session event and no
import trigger — and it connected the account from the `code` in a GET query
string, with no `state` nonce.

The two channels arrive in no guaranteed order and neither is enough on its own:
the event says what happened, the code is what allows acting.

```
Conectar button is born DISABLED                  resources/js/modules/whatsapp-signup.js
        │   while organizations.import_whatsapp_history_decided_at is null
        │
        ├─ admin chooses to import (or not) the phone's history
        │     PATCH organizacao/historico-whatsapp → 200 → button enables
        │     only the server opens the gate; the JS never enables on its own
        ▼
Admin clicks Conectar → popup hosted by Meta
        │
        │   extras: featureType 'whatsapp_business_app_onboarding' is what asks
        │   for the Coexistence screen; without it the popup runs the standard flow
        │
        ├── channel 1: postMessage (sessionInfoVersion: '3')
        │   origin validated by host (.facebook.com, https)
        │   │
        │   ▼
        │   POST /whatsapp/cadastro/sessao        auth  (whatsapp.signup.session)
        │   └─ EmbeddedSignupController@session
        │      ├─ authorize('create', WhatsappAccount::class)
        │      └─ RecordSignupSession@handle   records the whole event, raw
        │             CANCEL/ERROR never produce a code — and are what support reads
        │
        └── channel 2: FB.login callback → code
            │
            ▼
            POST /whatsapp/cadastro/concluir      auth  (whatsapp.signup.finish)
            └─ EmbeddedSignupController@finish
               ├─ authorize('create', WhatsappAccount::class)
               ├─ RecordSignupSession@handleOnce   backstop: if channel 1 failed,
               │      idempotent by session_id + event
               │
               ├─ has the org decided about the history?  no → 422, and it stops here
               │      the session above is already recorded; the code is NOT exchanged
               │
               ├─ ConnectWhatsappAccount@handle($code) → Collection<WhatsappAccount>
               │  ├─ GET /oauth/access_token       code → the customer's system token
               │  │        no redirect_uri: sending it would make Meta refuse the exchange
               │  ├─ GET /debug_token              granular_scopes → ALL target_ids
               │  │        ├─ scope whatsapp_business_management = the authorized WABAs
               │  │        │  (none → WhatsAppApiException)
               │  │        └─ expires_at → token_expires_at (0 = no expiry → null)
               │  ├─ per authorized WABA, BEFORE any write:
               │  │  ├─ WABA already connected by ANOTHER organization → WhatsAppApiException 409
               │  │  ├─ GET /{waba}/phone_numbers  ALL numbers (id, display, verified_name)
               │  │  │        └─ any number already belongs to ANOTHER organization → 409
               │  │  └─ GET /{waba}                owner_business_info.id
               │  ├─ POST /{waba}/subscribed_apps  subscribes webhooks for EVERY WABA
               │  │        └─ only after all of them pass: nothing half-done
               │  └─ DB::transaction   (no HTTP inside: no lock waiting on the network)
               │     ├─ WhatsappAccount::updateOrCreate(['waba_id' => …], [...])  one per WABA
               │     │      access_token → 'encrypted' cast, $hidden
               │     └─ syncNumbers()  one whatsapp_numbers row per number
               │            user_id = whoever connected, on CREATION only
               │
               └─ is it a Coexistence event? → ImportWhatsAppBusinessAppData (queued)
                      the announced number counts in the WABA that lists it; in the
                      others, all of theirs. Nobody recognizes it → goes to all of
                      them, because /phone_numbers can lag behind the onboarding
                      │      takes importHistory in the constructor: the decision in
                      │      force NOW, not whatever the column holds when the queue drains
                      │
                      └─ SyncSmbAppData   contacts always; history only if authorized
        │
        ▼
JSON { message, type: 'success', reload: 1 }
```

**Every way this ends without a connection says so.** The popup closing with
no code would otherwise be entirely silent — `onLogin()` returns, the window
vanishes, and the page is byte-identical to before. Three different stories end
there, and `reportUnfinished()` separates them:

| What happened | On screen | Recorded |
|---|---|---|
| Meta sent `ERROR` | Meta's own `error_message`, verbatim — rewriting it would cost support the code | Meta's event |
| Meta sent `CANCEL` | "interrupted, nothing changed, you can start over" | Meta's event, with `current_step` |
| Meta sent **nothing** | "the window closed without saying why; if an error appeared inside it, it came from Meta" | `CLOSED_WITHOUT_RESULT`, ours |

The third row is the one nothing else would show. Meta renders some failures
**inside its own window** — an invalid business id, for one — and emits no
postMessage at all: no FINISH, no CANCEL, no ERROR. The person is left with an
error code that is not in Meta's published list, and without this row support
would have nothing to read.
`WhatsappSignupEvent::ClosedWithoutResult` is the only value in that enum Meta
does not send; it carries `source: akop-pro` in the payload, and Meta's own events
keep being recorded exactly as they arrive, so the session logging App Review
reads is untouched.

### 2. Webhook — event intake

```
GET /whatsapp/webhook                             public (whatsapp.webhook.verify)
└─ WhatsAppWebhookController@verify
   ├─ hub_mode === 'subscribe' && hash_equals(verify_token)   otherwise 403
   └─ returns hub_challenge as text/plain

POST /whatsapp/webhook                            public, CSRF-exempt
└─ VerifyWhatsAppWebhookSignature (middleware)
   └─ 'sha256='.hash_hmac('sha256', raw body, META_APP_SECRET)
      vs X-Hub-Signature-256 → hash_equals, otherwise 403
└─ WhatsAppWebhookController@receive
   ├─ ProcessWhatsAppWebhook::dispatch($request->all())
   └─ response('', 200)                           immediate, without processing
        │
        ▼
Queue: ProcessWhatsAppWebhook     timeout 60, tries 3, backoff [10,30,60]
└─ RecordWhatsAppEvent@handle($payload)
   │
   foreach entry:
   ├─ WhatsappAccount::organizationIdForWaba(entry.id)
   │      pgsql → SECURITY DEFINER function (returns organization_id only)
   │      → not found? skip the entry
   ├─ Tenancy::use($organization)               binding + RLS set_config
   ├─ WhatsappAccount::where('waba_id', …)      already in the tenant, under the policy
   │
   foreach changes:
   ├─ value.metadata.phone_number_id → WhatsappNumber   whose conversation it is
   │      missing and not another tenant's → creates it ownerless (new number in the WABA)
   │
   match(field):
   ├─ 'messages'            messages received from the customer     → direction 'in'
   │                        + statuses[] of what we sent (same field) → updates metadata
   │                          sent→delivered→read | failed, by wa_message_id
   │                          statusRank(): an out-of-order webhook never regresses state
   ├─ 'smb_message_echoes'  echo of what the salesperson sent in the app → direction 'out'
   └─ 'smb_app_state_sync'  contacts created/changed in the address book → Customer only
        │
        ├─ Customer::where('whatsapp_number')->first()
        │     └─ missing → Customer::create(source = WhatsApp,
        │            created_by = number.user_id ?? account.user_id
        │                         ?? first user in the org,
        │            name = profile ?: '+'.number)
        │     └─ exists and name is still '+'.number → promotes the real name
        │
        └─ Interaction::create(type = WhatsApp, occurred_at = timestamp,
               user_id = number.user_id ?? account.user_id,  ← which salesperson
               metadata = { wa_message_id, wa_phone_number_id, direction, type })
              └─ skips if metadata->wa_message_id already exists  ← idempotency
   │
   finally → Tenancy::forget()                   the worker must not inherit a tenant
```

`Tenancy::use()` (`app/Support/Tenancy.php`) was extracted from
`SetCurrentOrganization` precisely because of this job: outside a request nobody
sets up the `currentOrganization` binding or the `set_config('app.organization_id')`,
and without both the global scope does not fill `organization_id` and RLS blocks
the write.

`set_config` is **session**-scoped, and the worker keeps the connection open
between jobs — which is why `Tenancy::use(null)` (= `Tenancy::forget()`) writes an
empty string instead of writing nothing: without it the next job would inherit the
previous one's tenant. Empty matches no `organization_id::text` in any policy, so
"no tenant" still means zero rows. `RecordWhatsAppEvent` calls `forget()` in a
`finally`, including when the job fails.

**How the webhook finds the organization without punching through RLS.** The POST
is public and the only identifier is the `waba_id` in `entry.id` — meaning the
first read happens before `app.organization_id` exists, and there the policy
(correctly) returns zero rows. `withoutGlobalScopes()` does **not** help: it
removes Eloquent's scope, not PostgreSQL's policy. The way out is the
`whatsapp_account_organization_id(text)` function (migration
`add_whatsapp_account_organization_resolver`), `SECURITY DEFINER`, created by the
migrations user — owner of the tables, and therefore exempt from RLS inside it. It
returns **only the `organization_id`**; the token and customer data remain entirely
under the policy, and all the rest of the job runs inside the tenant.

`whatsapp_number_organization_id(text)` (migration
`add_whatsapp_number_organization_resolver`) is its sibling, used in the Embedded
Signup conflict check: whoever connects sees only their own organization, so
without it a number already connected by another tenant would surface as a raw
unique-violation error on screen.

`whatsapp_accounts_expiring_before(timestamp)` (migration
`add_whatsapp_account_expiring_token_resolver`) is the third, for the same reason:
the `whatsapp:check-tokens` command runs from the scheduler, with no tenant, and
under RLS would see no account at all — the watch would pass green exactly when a
token is expiring. It returns only `organization_id`, `waba_id` and
`token_expires_at`.

Two operational consequences: the migrations have to run as the table owner
(`akop_pro_super`, the `pgsql_migrations` connection), and `FORCE ROW LEVEL
SECURITY` on `whatsapp_accounts` or
`whatsapp_numbers` would break the resolvers — if you use FORCE to test isolation
locally, revert it afterwards.

### 3. App Review evidence screen (`/whatsapp`)

All routes under `EnsureSuperadmin` *instead of* `auth`, as `/components` is, and
the navigation item is shown only to a superadmin. The screen spends AKOP Pro's
own credentials — a message or a template created here comes out of the
platform's number, not the organization's — so it is a support tool rather than
a screen of the product: anybody else, an organization's administrator included,
gets a 404. People connect their numbers from the setup card on the home
(`x-profile.whatsapp-setup`); an administrator's popup talks to the two Embedded
Signup endpoints under plain `auth`, a salesperson's to their own signed ones.
This screen keeps `<x-whatsapp.connect-card>` for App Review.
They use the updatable slots pattern — no reloads.

```
GET  /whatsapp                    demo.index            ListMessageTemplates
POST /whatsapp/mensagens          demo.messages.store   SendWhatsAppMessage
POST /whatsapp/modelos            demo.templates.store  CreateMessageTemplate
POST /whatsapp/registro/limpar    demo.log.clear        ActivityLog::clear()
```

```
SendWhatsAppMessage                       whatsapp_business_messaging
├─ from($number, $to, $body)              through the customer's OWN connected number
│  ├─ handle(…) below, with that number's token
│  └─ RecordOutboundMessage@handle        the outgoing Interaction (see below)
│
└─ handle($to, $body)                     through AKOP Pro's number — THIS screen,
   │                                      and the salesperson nudges. Records nothing.
   └─ POST /{phone-number-id}/messages    type: text, E.164-normalized number without '+'
      └─ ActivityLog::record(...)  → updatableSlots [ApiLog]

CreateMessageTemplate                     whatsapp_business_management
└─ POST /{waba-id}/message_templates      name, language, category, components
   ├─ {{1}}, {{2}} placeholders in the body → generates example.body_text automatically
   └─ ActivityLog::record(...)  → updatableSlots [TemplateList, ApiLog]
```

`ActivityLog` (`app/Support/WhatsApp/ActivityLog.php`) keeps the last **20** calls
**in the session** — endpoint, payload and Meta's raw response — so the reviewer
sees everything on the screen itself, with no console. It is not message
persistence: it disappears when the session changes.

#### What we send is only recorded because we record it

This is about `from()` — a send through a **customer's** connected number — and
therefore not about this screen, which goes through `handle()`. It sits here
because this is where `SendWhatsAppMessage` is documented.

Nothing brings a sent message back. `smb_message_echoes` mirrors **only** what
the salesperson types in the phone app, so a message the Cloud API sent returns
exclusively as `statuses` receipts — and `recordStatuses()` attaches a receipt to
an existing Interaction, matched on `metadata->wa_message_id`. With no row to
find, the receipt is dropped.

So `SendWhatsAppMessage::from()` calls `RecordOutboundMessage` right after Meta's
200. It writes the Interaction with `direction: 'out'` and the `wa_message_id`
from `messages[0].id` — which is exactly the key the receipt arrives looking for,
so delivered/read starts working with no extra wiring. It also creates the
customer when the number is unknown (writing to someone opens a record the same
way hearing from them does) and queues the same `AnalyzeConversationHistory`
re-read the inbound path queues.

**`from()`, deliberately, and not `handle()`.** The two differ by whose number
sends: `from()` goes out through the customer's own connected number, `handle()`
through AKOP Pro's (`WHATSAPP_PHONE_NUMBER_ID`). And AKOP Pro's number does not
talk to leads — it talks to the **salesperson**, with the nudges the product is
actually built around ("time to talk to Fulano", "here is what to say"). Those
messages go to a *user*. Recording them as Interactions would open a customer
whose phone number is the salesperson's own, on every reminder.

This matters beyond the timeline: the recommendation, the conversation read
and the scan all read Interactions, and without the salesperson's side they
would read one side of a dialogue while believing they saw all of it.

Two consequences worth knowing before they surprise someone:

- deduplication is by `wa_message_id`, which is what stops a send retried after a
  timeout — and the history import, which does carry what the business sent —
  from doubling the line;
- **this screen writes nothing to the timeline.** It sends with the platform's
  credentials, through `handle()`, which is exactly the path that does not
  record. A test message fired from `/whatsapp` shows up in the API log and
  nowhere else — the screen exists to record App Review evidence, not to feed
  anyone's dossier.

Graph API errors become `WhatsAppApiException`, self-contained with `report()`
(warning log) and `render()` (JSON `{message, title, type}` in `Toast`'s standard
shape), preferring `error_user_msg` over Meta's `message`.

### 4. Organization management (`/organizacao`)

A single screen, three blocks, all under `auth` and authorized by policy:

```
GET   /organizacao                        organization.index      admin | gestor
PATCH /organizacao                        organization.update     admin
GET   /organizacao/equipe/{member}/editar members.edit            admin      (panel)
PATCH /organizacao/equipe/{member}        members.update          admin
DELETE /organizacao/equipe/{member}       members.destroy         admin
```

No route sets a number's owner. A line's owner reads every message that comes
through it (`Interaction::textVisibleTo()`), so the owner is whoever pairs that
handset (`PairSellerNumber::bind()`) — never somebody an administrator or a
manager picked. The number list shows an unowned line as a status. See
[A message's words are its line owner's](#a-messages-words-are-its-line-owners).

The page reads as a sheet, not as a stack of widgets: a 680px reading column
between symmetric flanks, the right one holding
`x-customers.section-nav-desktop` (and `section-nav-mobile` below `xl`) — the
same two navs a customer's panel carries.
One rule under the masthead and none between the sections after it.

- **Identity** — the logo and the name, centered, each saving on its own: the
  picker submits the moment a file is chosen (`x-forms.avatar`'s
  `auto-submit-form`) and the name is an `x-forms.inline-edit`, the same idiom as
  the account modal. There is no form around the masthead and no Salvar for it.
  This is why `UpdateOrganizationRequest` rules `name` as `sometimes|required`:
  a save that carries no name means the name was not touched. Demanding it on
  every save forced the logo forms to carry a hidden copy of it — and a copy
  rendered before an inline rename is stale, which quietly reverted the rename
  on the next logo change.
- **O negócio** — `business_description` and `products_services`, the two long
  texts the AI reads before writing anything. They stay a normal form with a
  Salvar: inline editing is for short values.
- **Team** — led by the team's join link, the only way anybody joins; then the
  people, their role (`UserRole`) and how many numbers each one handles.
- **WhatsApp numbers** — the ones with no owner come first, which is the only
  state that calls for action. Assigning a number is `whatsapp_numbers.user_id`,
  which is where the `user_id` of the next interactions comes from
  (`RecordWhatsAppEvent::userId()`). Connecting is **not** here any more: each
  person connects their own number from the setup card on the home (see
  [Setting up WhatsApp — one card on the home](#setting-up-whatsapp--one-card-on-the-home)),
  and an administrator sends a teammate their link from the member's panel.

  What stays is the organization's side of it: the history decision, as
  `x-organization.history-import`. An administrator revises it there, with a
  Salvar of its own; before it exists the card says where it will be asked
  instead of offering an empty form whose Salvar would record a "não importar"
  nobody chose. Anybody else reads it, and never gets
  `organization.history-import.update` rendered.

Editing always happens through the side panel (content over AJAX) and the
response carries `updatableSlots` — assigning a number refreshes the number list
**and** the team list, because the per-person count changes along with it.

**Things to watch**

- `SetCurrentOrganization` runs **before** `SubstituteBindings` — appending it to
  the `web` group is not enough, which is why `bootstrap/app.php` also calls
  `prependToPriorityList()`. So the tenant is already set at binding time and the
  global scope filters there: a member from another organization is a **404**,
  which does not confirm the id exists either. The explicit `organization_id`
  comparison in `UserPolicy::manage()` stays as the second barrier, for the day
  somebody fetches the model without the scope. `users` is **not** under RLS, so
  on that table those two are the whole story;
  `OrganizationManagementTest::test_it_refuses_to_manage_a_member_from_another_organization`
  and `ProfileTest` pin both.
- Assigning a number to someone from another organization is blocked by the
  validation rule (`AssignWhatsappNumberRequest`), for the same reason.
- `users` uses SoftDeletes, so the FKs' `nullOnDelete` **does not fire**:
  `RemoveMember` releases that person's numbers by hand. Old interactions keep
  their `user_id` — it is a record of what happened, not the current org chart.
- The organization must keep at least one admin: demoting or removing the last
  one returns 422 (`UpdateMember` / `RemoveMember`).
- **The admin never sets anybody's password, and adds nobody.** People join
  through the team's link, from their own handset; a password is optional and
  only ever chosen through a signed link to the person's own verified inbox. See
  [The signed password link](#the-signed-password-link).
- Whether or not to import the app's 6 months of history is each organization's
  **irreversible** decision (`organizations.import_whatsapp_history`, off by
  default): it takes on LGPD responsibility over retroactive data. Only an admin
  changes it, and it applies only to future connections — see
  [Things to watch → Embedded Signup](#things-to-watch) for the decision gate and
why it is a disabled button rather than a dialog.

### 5. Agenda (`/calendar`) — the week as a board

Seven columns, Monday to Sunday, in the same shape as the "Meus clientes"
kanban on the dashboard — which is where the link to it has always been, and
where it pointed at `#` until this existed.

```
/calendar   CalendarController@index  → Calendar\Board  (slot)
              ?filter[week]=YYYY-MM-DD   any day inside the week to show
              ?filter[scope]=mine|team   whose work
```

**Each column contains dated agenda entries:** tasks, events and customer
promises, including those extracted from conversations. Completed entries stay
on their date. Raw interactions belong on the customer's timeline and are
neither queried nor counted on this board.

Three rules hold it up:

- **Agenda entries are never capped.** A hidden commitment is worse than a long
  column. `CalendarTest` verifies that a busy day retains every entry while
  interaction history stays absent from both the page and its AJAX slot.
- **"Minhas" is the customer's `assigned_to`.** It is also the rule
  `weeklyAgenda()` uses, and it has to stay the same one: a board showing a
  different set than the preview it was opened from reads as data going missing.
- **"Equipe" widens to the tenant and stops there**, which needs no extra
  filtering — the global scope and RLS already answer "which organization".
  There is a test that says so out loud anyway.

**"Atrasadas" goes in front, with the current week only** (owner, 2026-11-10):
tasks and promises past a day somebody said, not finished, within
`FollowUpQueue::OVERDUE_HORIZON_DAYS` (`CalendarService::overdue()`). Each shows
once: an overdue task leaves the past day of this week it slipped from. A day
the scan filled in is not a debt and never lands there. Every column is the
same width, an empty weekend included (owner, 2026-11-11). The page has no navbar row
(`:navbar="false"` on the layout): it only repeated "Agenda" over the heading.

**Each column is one hue** (owner, 2026-11-11, after MeisterTask's board): a
solid pastel head with the day's short name ("Seg", "Ter"… or "Atrasadas"),
the date and the count, over a lighter body of the same hue where white cards
sit (`x-agenda.lane`), all of it nearly square (`rounded-lane`, 4px), as
MeisterTask draws it. Today carries an accent "Hoje" pill in its head; a day
gone by keeps its colour, quieter.

**Which hue is the browser's choice**, kept the way the page's background is
(`localStorage`, `akop.agenda-lanes`, `agenda-lanes.js`): each column's ⋮ menu
offers every `App\Enums\LaneColor` and "Cor padrão". The defaults are the
weekdays in a quiet neutral, the weekend in lilac and "Atrasadas" in red
(`LaneColor::defaultFor()`). The choice is per column, not per week — Saturday
is Saturday whatever week is on screen.

- **A pick asks the server for nothing.** The column carries every colour as a
  `data-[lane=…]` variant (`LaneColor::bodyClasses()`/`headClasses()`), and
  picking sets `data-lane`. Each variant is a whole literal in the enum, never
  assembled from the value, or Tailwind would purge it.
- **The server draws the default, the browser puts the choice back** in
  `init()` — on load and after each redraw of the board, before it is painted.
  A stored colour the column no longer offers falls back to the default.
- The tokens are `--color-lane-*` in `app.css`, named for the colour, each with
  a `-body` and an `-ink` (the head's text, dark enough to read on its own
  pastel). The chips are `x-forms.swatch`, the account menu's background picker's
  own component.

#### One modal for an entry, from every list of it

The board's card, the home's "Agenda da semana" and "Me devem", and the
customer's agenda all open the same `#main-modal`
(`customers.agenda.show`, `Agenda\EntryDetails`): when, the customer, the
seller, the details (the customer's quote only for whoever may read the
message), where it came from with "ver no histórico", and Concluir and Apagar
(two taps). A list's rows carry only the box that finishes a task, on the
title's first line, above the card's own click area.

The title, the day and the details are **edited where they are read**
(owner, 2026-11-11): each is an `x-forms.inline-edit` — the day with the
`display` it reads as ("Sexta-feira, 04/09"), the details `multiline` — with no
"Editar" to press first. Two things about that are easy to undo:

- **They send PUT.** The entry's PATCH is `toggle`, so the component's default
  verb would finish the task instead of saving its title. Each field is
  `sometimes` in `UpdateAgendaEntryRequest`, and an event's day is required
  only by a save that sends the day.
- **A field's save does not redraw the modal.** It answers with the screen
  underneath, `inlineValue` (and `inlineDisplay` for the day) for the field
  itself, and `Agenda\EntryStatus` — the word beside the day — as a slot of its
  own. Redrawn, the modal would take the person out of the next field they had
  already clicked into.

- **What the modal does comes back as the screen underneath.** The modal is
  opened with `context[page]` (and, from the board, the week and the scope on
  screen), every form in it sends that back, and the answer is that screen's
  slot (`Support\Agenda\EntryContext::slots()`) plus the modal itself. The
  customer's agenda slot always goes too; a slot not on the page is skipped by
  `ajax-slot.js`. Deleting closes the modal.
- **Finishing animates, and nothing about it is the server's.** The box flips
  `data-done` at once (`agenda-entry.js`) and a small burst of confetti leaves
  the point that was pressed (`celebrate.js`, ~70px around it, in a
  `popover="manual"` so it draws above the modal's `<dialog>`); reopening
  throws none. When the slot comes back, the row carrying that id is marked
  `data-just="done"` once and the check lands with a small overshoot while the
  row glows (`animate-entry-check`, `animate-entry-done`; `edited` after a
  field's save). Under `prefers-reduced-motion` only the state changes.
  `agenda-entry.js` listens in the **capture** phase: `ajax-post.js` stops a
  `data-ak-ajax` click at `<body>`, so a bubbling listener on `document` never
  hears a press, while its tests pass.
- **The answer is said on the entry, not in a toast.** "Tarefa concluída.",
  "Alterações salvas." come back with `messageLabel` (`Agenda\MessageLabel::key()`),
  and `message-label.js` writes them into every `x-agenda.message-label` of that
  entry on the page — a pill in the toast's tone, absolutely placed so nothing
  moves, gone after a few seconds. The toast sits in the page's flow at the top
  and pushes everything under it down, far from where the person was looking.
  With no such label on the page the toast says it; deleting has no
  entry left to say it on and names none.

#### The agenda holds two kinds of thing

`agenda_entries` is named for both kinds on purpose: "a task of kind event" is a
sentence nobody should have to read.

| | Task | Event |
|---|---|---|
| what it is | something to finish | something that happens |
| `done` | the whole point of it | never — refused at three levels |
| overdue | carries over, and goes red | never; a day gone by is not a debt |
| needs a date | no — "ligar quando sobrar um tempo" is a legitimate note to self | yes |

`AgendaEntryKind::completable()` is the only rule that separates them, and it is
stated in three places because each catches a different mistake: the panel draws
no checkbox, `AgendaEntryController::toggle()` refuses one anyway (a button is
not a permission), and `agenda_entries_events_are_never_done` refuses it in the
database, where the caller nobody has written yet will end up.

Everything else they share, which is why they share a table: a customer, a day,
an optional hour, a description, and where the row came from.

- **`due_date` kept its name.** On a task it is a deadline and on an event it is
  the day the thing happens, which is what "due" means in both readings — "the
  train is due at 15:00". Renaming it would have touched every query in the app
  to buy nothing.
- **`start_time` is a `time`, not a timestamp.** `due_date` stays the single
  answer to "what day is this on"; a second column that also carried a date is
  how two screens end up disagreeing about which day an entry belongs to. It
  applies to both kinds — "ligar às 15h" is a perfectly ordinary task — and
  ordering by it inside a day is just `orderBy('start_time')`, since PostgreSQL
  sorts NULLs last on an ascending order, which puts the fixed points of the day
  above the things that can happen any time.
- **`source` says who put the row here** (`manual`, `assistant`, `auto`), and it
  is not derivable from `created_by`: that column is null for an automatic entry
  *and* for one whose author was force-deleted. A salesperson has to be able to
  tell what they wrote from what a model inferred — deleting an automatic entry
  is how somebody disagrees with it, and disagreeing with your own note makes no
  sense. Only `auto` gets a badge; one on every row would bury the one row that
  needs it.

#### The week rule moved, and it was wrong once on the way

`App\Support\Week` is Monday to Sunday in one place. It was a private constant
on `DashboardOverviewService`, and a second copy of "a salesperson's week runs
Monday to Sunday" is how two screens end up disagreeing about which week a
Sunday task belongs to.

The trap it carries a test for: **`startOfWeek()` takes the day a week
*begins* on and `endOfWeek()` the day it *ends* on.** Passing the same constant
to both produces a Sunday-to-Sunday week that
reads almost right in a label and puts every Monday task in the wrong column.
Both ends are stated explicitly for that reason.

Navigation is the ordinary filter mechanism: the arrows, the date field and the
scope toggle all live in one `filter[…]` form, so `execute-filters.js` mirrors
the state into the address bar and a week somebody navigated to is a URL they
can send to somebody else. The arrows use `setFilters`, which writes a value
into the form and submits it — the week they move to is decided on the server
and rendered into the button, so the browser only has to carry it.

**That form is inside the slot**, along with the label. It was outside for one
release, which made the arrows carry the neighbours of whatever week the page
first opened on: the board moved once and then stopped, behind a run of
perfectly good 200s. See [A slot has to contain everything derived from what it
shows](#a-slot-has-to-contain-everything-derived-from-what-it-shows).

**The page escapes the document shape on both axes**, through two independent
props on the layout — a wide data table would want the first alone, and a chat
the second:

- `fluid` removes `main`'s `max-w-[1180px]`. Seven columns wide enough to read a
  task title do not fit in it, and this is the one screen that is scanned
  sideways rather than read. Columns are `w-76` — 304px, on the spacing scale
  rather than an arbitrary value — and the row scrolls horizontally, exactly
  like the kanban it borrows its shape from.
- `full-height` stops the page's scroll container from scrolling and makes
  `main` fill it (`flex-1 min-h-0`, under a frame that is `h-dvh`) instead of
  growing, and drops its `pb-20` — bottom padding on a page that must end
  exactly at the fold only pushes it past one. `dvh` and not `vh` so mobile
  browser chrome does not cut the last row off.

Then every column is `h-full` with its own `overflow-y-auto`, so **a busy
Thursday scrolls inside its own column** rather than making the whole week
taller than the window.

The piece that is easy to leave out and hard to diagnose is `min-h-0`. A flex
child's default minimum is its *content*, so without it the board refuses to
shrink into the space left over and the busiest day of the week decides how tall
the page is — the exact thing the fixed height was meant to stop, defeated
silently. `CalendarTest` pins all four: `main` filling the frame, the absent
bottom padding, the `min-h-0`, and one scrollport per day — and `LayoutChromeTest`
that the container around it does not scroll as well.

### 6. Customers (`/clientes`) — where the webhook becomes a screen

The first screen to read a real `Interaction` from the database. It is the
destination of everything `RecordWhatsAppEvent` records: who spoke, what they
said, and — on outgoing messages — the **delivery receipt**.

```
/clientes            CustomerController@index  → Customers\CustomerList  (slot, search + stage)
/clientes/{id}       CustomerController@show   → Customers\Timeline      (slot)
                        ├─ a form that logs what happened off WhatsApp
                        └─ per interaction: type, direction, content, author
                           and, if it is an outgoing message, the delivery badge:
                           Enviada · Entregue · Lida · Falhou (+ Meta's reason)

POST   /clientes/{id}/interactions            InteractionController@store
DELETE /clientes/{id}/interactions/{id}       InteractionController@destroy
```

#### Logging a call, and the hole it filled

For most of this app's life the only writers of `interactions` in application
code were `RecordWhatsAppEvent` and `RecordOutboundMessage` — the webhook and
our own sender. `InteractionType` has always carried `Call`, `Meeting`, `Note`,
`Email`, `LinkedIn` and `Other`, and **six of the seven cases were unreachable
in production**: the only thing that ever wrote one was a demo seeder, which is
exactly why the gap was easy to miss on a seeded database. A salesperson who
works the phone had nowhere to put any of it — and, because every staleness read
in the app goes through `Customer::latestInteraction()`, was told about those
customers in the morning digest forever.

Two rules hold the form up, and they are the same rule on both sides of the
screen:

- **`WhatsApp` is the one type nobody may type in.** A row of that type is a
  message that went through Meta: the timeline draws a delivery receipt on it,
  `MessageLog` counts it, and the silence alert reads it as traffic. Entered by
  hand it would be a message that looks delivered and never left.
  `InteractionType::loggable()` is what the form and `StoreInteractionRequest`
  both read.
- **One writer, two entry points.** The row is created by
  `App\Actions\Customers\LogInteraction`, which the assistant's `registro`
  command also calls. As two `create()` calls they drift: the same phone call
  is filed under the deal when it is dictated and under "contato geral" when it
  is typed. Three decisions live there — no `direction`, the `source` stamp,
  and the sole open context — and none of them is obvious from a call site.
- **Only what a person logged can be deleted.** `Interaction::loggedByHand()`
  reads `metadata->source` (`manual` from the screen, `assistant` from
  WhatsApp), the timeline draws the button only for those, and
  `InteractionController::destroy()` enforces it — a button is not a
  permission. A message a customer actually sent is a record of what was said,
  and removing one would leave the history disagreeing with the conversation it
  came from.

Rows written here carry **no `direction`**, which is not an omission: it is what
makes `ConversationInsightService` label the line `registro` rather than
`cliente`, so a salesperson's own account of a phone call is never read as the
customer's own words. The same fields are written by the assistant's
`registro` command — see [Writing](#writing).

The badge comes from `Interaction::deliveryStatus()`, which reads
`metadata->wa_status` and returns a `MessageStatus`. The enum concentrates label,
icon, color **and `rank()`** — the same scale `RecordWhatsAppEvent` uses to keep a
late `sent` from overwriting a `read`. Keeping both ends on the same source is the
point: apart, they would drift without anyone noticing.

An interaction with no receipt (note, call, received message) simply shows no
badge — `deliveryStatus()` returns `null`, and the absence is the correct
behavior, not a state to invent.

**The list is split by who needs a reply.** `Customers\CustomerList::render()`
partitions the query result into two groups: "Aguardando você" — the customer's
`latestInteraction` is inbound, i.e. their last message came in and nobody
replied since, oldest first — and "Todos os clientes", the rest, by name. Each
row (`x-customers.list-row`) opens `GET /clientes/{id}/preview`
(`CustomerController::preview`, `customers.preview`) in the side panel: avatar,
contact facts, the anchor line, and who the customer is — the standing record's
`summary` and `wants` — with an escape hatch ("Ver perfil completo") to the
full page. Modals stay for short actions; reading a customer's whole record is
not one.

**No advice on this panel, deliberately.** Advice is a model call against the
live record, and this panel renders on every row click — so it belongs one click further in, on the
customer's own screen, where pressing for it is a decision somebody made.

**A customer is the side panel, and only the side panel** — there is no
customer page. `/customers/{id}` is the customer list with that customer's panel
drawn open by the server, and every link to a customer in the app opens the
same panel over the screen it was pressed on, with the customer's address in
the bar so Back closes it (`x-customers.link`; `.agents/rules/frontend.md`, "A
customer is the side panel"). Inside, it is single-column and section-based
(`x-customers.profile` + its partials), not a grid of cards — see
"Content-heavy screens read like a notebook page" in
`.agents/rules/frontend.md`. Where the panel is wide enough (a container query
on the panel, not the window), `x-customers.section-nav-desktop` is a rail on
the right and the content takes the rest; narrower, `x-customers.section-nav-mobile`
is a "Nesta página" pill in the panel's header. Both scroll-spy via
`resources/js/modules/section-nav.js`, which probes the section sitting right
under the top edge of the panel's own scroll container rather than a fixed
guess, so a short customer (little history yet) still highlights every section
correctly instead of jumping straight to the last one.

**Six sections, in the order somebody asks the questions**: `O que fazer
agora` · `Destaques` · `Quem é o cliente` · `Negócios` · `Agenda` · `Atividade`.

"Quem é o cliente" is the conversation read — see [One section about the
customer](#one-section-about-the-customer-quem-é-o-cliente-is-the-conversation-read).
It is also a billing decision: `AnalyzeConversationHistory` runs on every
inbound message and meters `UsageFeature::ConversationInsight` each time, so the
section is what lets somebody notice that paid call degrading — a read with no
human surface would go bad unseen. `UpdatableSlotTest` would not
catch a slot losing its surface — it renders components standalone, so a slot
keeps passing while pointing at DOM that no longer exists.

**The panel is the customer's agenda**, and it holds both kinds — see
[The agenda holds two kinds of thing](#the-agenda-holds-two-kinds-of-thing).
Both carry an optional `due_date` and an optional `start_time`
(`agenda_entries`, indexed), under `StoreAgendaEntryRequest`, and both surface
on the dashboard's "Agenda da semana" list (see
[Dashboard overview](#5-dashboard-overview-visão-geral-perfil) below).

#### A message's words are its line owner's

Decided by the owner on 2026-11-03: "block only the raw message text … keep the
full conversation private from a viewing perspective", with no exception for an
administrator or a superadmin, and with the line's owner as the only person who
may let somebody else read it.

A WhatsApp message's text is shown only to the person it is attributed to,
`interactions.user_id` — the owner of the line it came through. An
administrator, a manager, a colleague and a support visit (writes unlocked or
not) are not shown the message on the timeline at all, and elsewhere see it
with "Conteúdo da mensagem privado." in place of the words and no attachment. A
row with no owner shows its words to nobody. One method decides it,
`Interaction::textVisibleTo()`, and every surface that shows the raw `content`
asks it:

| Surface | A viewer who is not the owner sees |
|---|---|
| The timeline ("Atividade"), page and every AJAX refresh | nothing: the row is not listed (owner, 2026-11-10) |
| A task or an event the scan wrote, on the customer and on the team calendar | the description without the customer's quoted words (`AgendaEntry::descriptionFor()`, owner, 2026-11-10); saving it keeps them |
| The customer list's last-message line | the contact line a customer with no history shows |
| The assistant's last contact (`LastContactCommand`) | the date, without the quote |
| The `/whatsapp` log — superadmin-only, but a support visit lists the visited organization there | the row, with the notice |

A fifth surface that prints `content` verbatim joins this list or breaks the
rule. Never by blanking `content`: notes and calls a person logged stay visible
to everybody.

**What is derived reads the customer's own seller's line** (owner, 2026-11-10).
One number is one customer, and it can write to more than one seller's line: in
production on that day 16 customers did, 353 messages in all. Every model input
— the dossier behind the recommendation and the assistant's
answers; the scan behind tasks, promises, events, highlights and the deal; the
conversation summary — reads the records and the messages of the line of
`assigned_to`, through `Interaction::scopeOnTheSellersLine()`, and so does what
decides whether each is worth reading. Another seller's conversation with the
same number therefore produces nothing on this customer: no task, no event, no
line in the summary. The derived artifacts are shown to whoever sees the
customer (owner, 2026-11-10). The
last-contact signals follow the same line: `Customer::latestInteraction()` is the
latest on the seller's line, records included, so "Aguardando você", "Para
decidir hoje", the stale strip and the assistant's last contact never count
another seller's chat as this one's. An attachment follows the words (owner,
2026-11-09): the timeline leaves it out and `MediaPolicy` refuses the file, since
a photo says as much as a sentence and the media ids are sequential. A voice
note keeps no file, so withholding the transcript withholds the audio. The assistant's free-form answers come from a model reading the
dossier and can quote a message, which is why the product describes this as
restricted viewing of message text, never as secrecy of what a conversation said.

**The rule is only as good as `user_id`**, so every writer of it ends at a
handset its holder proved. The webhook writes the line's owner and nobody else;
The direct connection writes the paired device's user; `RecordOutboundMessage` writes the
line's owner, never whoever pressed send. A line's owner is never chosen by a
person — see [Organization management](#4-organization-management-organizacao)
and AGENTS.md, "The business line is the login handset". Nothing rewrites an
existing row's `user_id`: a message keeps the owner it was written with, and one
written while its line had no owner is read by nobody, ever. The single exception
was a one-shot on 2026-11-09, by the owner's decision: the 28 messages recorded
while the owner's own line was released during testing.

**"Compartilhar conversa" is the owner's one exception** (`ConversationSharing`),
offered on a customer — never a colleague thread — to somebody who owns WhatsApp
rows there (`CustomerPolicy::share`). A period, a preview, and a link. What holds
it, each one load-bearing:

- **Ids and hashes, never text.** `conversation_shares.items` is the previewed
  rows' ids with the SHA-256 of each one's words. Issuing keeps only the rows
  that still match the preview, and opening re-reads them and shows only those
  that still match. The direct connection rewrites `content` in place on an edit and on
  "apagar para todos" (`ApplyLinkedDeviceChange`; the sender's command stands,
  owner, 2026-10-27), so a copy would keep showing words their sender took back
  — and would be a second plaintext copy of the conversation. Receipts are not
  hashed, so "lida" never drops a row.
- **Bounded and short.** At most 500 messages, refused rather than cut; 24 hours;
  only the owner issues, lists and revokes. The URL exists in the one response
  that created it — only the token's hash is stored.
- **The GET shows no words.** `/conversa/{token}` names who shared and until when,
  so a link preview, a scanner or an untapped forward reads nothing.
- **The POST writes nothing.** `/conversa`, token in the body, answers with the
  conversation as a slot and touches no session: two links in two tabs stay two,
  and a visitor's login, tenant and support visit are what they were.
- **The token stays out of our records.** A support visit records every non-GET
  request's path (`GuardSupportSession`), so the token is never in a POST path;
  the open route is in `GuardSupportSession::ALWAYS` so a read-only visit can read
  a link without unlocking writes. The server's access log does record the GET path; that is outside what
  this promises, under the same boundary as encryption against infrastructure
  operators.
- **Resolved like the team join link**: `akop_conversation_share_organization_id`
  returns the organization id and nothing else, and everything after it is read
  inside `Tenancy::runFor()`. Expiry, revocation and the owner still being a live
  member are checked on every request, which is how removing or moving the owner
  ends their links with no hook in either. `RevokeSessions`, `ENCERRAR` and
  unpairing do not end a link: they are about sessions and handsets.

It is a bearer credential: whoever holds the link, or a forward of it, reads the
selection while it is valid, and revoking recalls nothing already read. The
issuing screen says so.

#### Colleague conversations

A message between two people on the team is recorded too, because those
conversations carry work: "me manda a planilha do Grupo X até sexta" is a task
like any a customer gives. `ReservedNumbers` still refuses a colleague's handset
as a *customer*; the conversation is a thread instead, under three decisions of
the owner's (2026-11-03):

1. **Only the person whose channel heard it sees it.** Not the colleague's side,
   not the administrator, not the team, not support. An internal chat is not a
   customer record, and it is where people say what they would not say to a
   customer.
2. **Only tasks come out of it.** No negócio, no "O que fazer", no
   conversation insight, no follow-up, no highlight, no kanban, and it is never
   a cliente ativo. The decision said "tarefas e destaques" when the agenda's
   heading read "Agenda e destaques", so "destaques" there meant the agenda.
3. **Both channels**, the direct connection and Coexistence. They share one resolver, and a
   rule on one of them would file the same conversation differently depending
   on which channel heard it.

AKOP Pro's own number, the organization's numbers and the seller's own number
(the "message to myself" chat) stay reserved. Recording B's messages in A's
thread shows A nothing A's phone does not already hold. The model reading them
for tasks is new processing of personal data, which the privacy policy has to
state.

**Shape.** A thread is a `customers` row with `kind = colleague` and
`colleague_user_id` (nullable, `nullOnDelete`) for the other person. `assigned_to`
and `created_by` are the owner. There is one row per pair *per side*: A's view
of the conversation is `(owner A, colleague B)` and B's own is `(owner B,
colleague A)`, written by B's channel if B has one, and nothing is shared
between them. It is a `customers` row rather than a table of its own because
the timeline, the agenda, attachments, transcription and the dedup key all
hang off a customer, and a second copy of each would drift. The cost is a
customer row that must never behave like one, which is what "Privacy" below
pays for.

- **The name is a synced copy** of the colleague's `users.name`, updated when
  theirs changes (`User`). Read live through a relation, every list, the
  calendar and the digest would need it eager-loaded, and one missed would be a
  lazy load strict mode does not catch on a single-row fetch.
- **Two partial unique indexes** replace the one on the number:
  `(organization_id, whatsapp_number)` for `kind = customer`, and
  `(organization_id, assigned_to, whatsapp_number)` for `kind = colleague`, both
  keeping `whatsapp_number IS NOT NULL AND deleted_at IS NULL`. B can be a
  thread under A and under C, and is still never a second customer.
- `Customer::$attributes` defaults `kind` to `customer`, and
  `isColleagueThread()` **fails closed**: a row loaded without `kind` reads it
  from the database. Production strict mode is off, and a null `kind` would let
  the policy treat a thread as an org-wide customer.

**Privacy.** RLS stops at the organization, so the isolation is
application-level. Its fixed shape is in AGENTS.md ("A `customers` row is not
always a customer"): one global scope on `Customer` only, relations that drop
it, children with no scope, and `ColleagueThreadContractTest` listing every
reader. What a person meets:

| Surface | A thread |
|---|---|
| Customer list | A "Colegas" group after the customers, the viewer's own threads only, each with a `Colega` badge. A row opens what its page shows, in the side panel, and draws its own preview — it never asks for the customer preview (`customers.preview`) |
| Customer page | The badge, "Agenda" and "Atividade" (timeline and manual log), and "Pessoal" for direct-connection rows. No O que fazer, Quem é, Negócios, company or fact line. An empty timeline says "nesta conversa" |
| `/customers/{id}` | Found for its owner, 404 for everybody else (`resolveRouteBinding()` with `visibleTo()`) |
| Calendar "Minhas", dashboard agenda and recent activity, the 07:00 digest, `concluir N`, `desfazer` | Included: they constrain to the person, and the relation does not hide the thread |
| Calendar "Equipe", `MessageLog` | The viewer's own only (`visibleTo()`). These were the two team-wide readers that would have leaked |
| Follow-ups, kanban, companies, the assistant's `ResolveCustomer`, support | Never: the customer scope |
| `media.show` | Media on an interaction defers to the customer's `view` policy |

`CustomerPolicy::view`/`update` allow a thread to its owner and nobody else,
which leaves out a support visit on purpose. **`sell`** is false for a thread
and guards every route that treats the record as a customer: the
recommendation and the conversation read (both paid), highlights, deals,
follow-ups, update, the company, the preview panel. Hiding the panels was not enough while the routes
answered.

**Writing.** `ResolveWhatsAppCustomer` takes the owner as its own argument
(`?int $ownerId`), beside the seller callable, because on the webhook the two
differ exactly when the fallback user is in play. The order:

1. AKOP Pro's number: nobody.
2. **An existing thread of the owner's.** While the number is a teammate's, it
   is found by `colleague_user_id`, so a colleague on a new phone does not
   become a second thread. Once the number is nobody's, it is found by the
   number over `PhoneNumber::variants()`. This comes before the
   organization-number check: `RemoveMember` releases the person but leaves
   the line, so a Coexistence colleague who left would otherwise be dropped.
3. One of the organization's numbers: nobody.
4. **A member's handset** (`ReservedNumbers::matching()` checks teammates
   before the organization's lines, so a colleague whose handset is also their
   business line is a thread). The owner's own is nobody: that is the "message
   to myself" chat. Anybody else's is a new thread, `createOrFirst` on the
   partial index, **only with a definite owner**. On the webhook the owner is the
   number's `user_id`, then the account's. When only the organization's oldest
   user is left, nothing is written and it is logged, because a thread owned by
   a fallback is the leak decision 1 forbids.
5. Otherwise, the customer.

`find()`, which `ApplyLinkedDeviceChange` uses for revokes and edits, answers
the thread first the same way. A corporate phone handed on to the next
salesperson starts their own thread: the old one keeps its history and lets go
of the number, or the unique index would hand the new person's messages to it.
`RecordOutboundMessage` goes through the same resolver, never a copy of its
own — a copy is the one that forgets the reserved numbers.
`AnalyzeConversationHistory::queueFor()` skips threads, one check for every
writer. `PhoneDuplicates`, raw SQL on the owner connection, states
`kind = 'customer'` in every query, or B under A and under C would be a weekly
false alarm. `UpdateCustomerRequest` refuses a colleague's number typed
into a customer by hand.

**Deriving.** Tasks come from the conversation scan, and a thread goes through
it like a customer, past the scope through the system hatch, with the same
criterion. The prompt has a colleague variant: the other side is "colega", both
directions still apply, and it asks for no negócio and no highlights.
Skipping only the deal write would still pay for the deal half of every
reading. The cut is at `"\n## Fields\n"` (see "Destaques — how a highlight gets
written"). Metering is unchanged: a quiet colleague conversation with an
inbound message is a paid reading, billed to the organization.

**When the owner leaves.** `RemoveMember`, and the move between organizations,
**force-delete the member's threads** (interactions, files and entries, through
the models, so MediaLibrary takes the files). Kept, a thread would be retention
nobody can sign in to read or delete. Threads where the member is the
*colleague* belong to their owners and stay, as customers (next paragraph).

**When the colleague leaves.** The person is not on the team any more, so the
conversation with them is a customer's (owner's decision, 2026-11-10).
`ConvertColleagueThreads`, called by `RemoveMember` after it released the
person's number, turns every thread that names them into a customer of its
owner: the thread itself when nobody else holds the number, otherwise merged
into the customer that has it (the oldest, the one every lookup answers with),
messages and entries moved and the thread row gone. Two owners with a thread on
the same person end up with one customer and both histories. It has to happen,
because the resolver finds a thread *before* anything else: left as one, every
later message from that number would go into a private thread no pipeline,
conversation read or follow-up reads, while they might well be somebody to sell
to.

- **Who reads the words does not change.** A moved message keeps its `user_id`,
  the line's owner, and that is what decides (`textVisibleTo()`).
- **A number that is still somebody's stays a thread**: an organization line
  (Coexistence leaves the line standing when the person goes) or another
  teammate's handset. The resolver refuses those as customers, so a customer
  made of one would receive nothing.
- **A phone handed on** to the next salesperson starts their own thread; the
  person who left keeps the conversation as a customer, number
  included.

What it does not do:

- **No backfill.** A colleague conversation is recorded from the first message
  the channel hears as a thread; nothing reconstructs older ones.
- **No merge of the two sides.** That would be the shared record decision 1
  rules out.
- **No assistant commands about colleagues** ("tarefas do Pedro"):
  `ResolveCustomer` stays blind to threads. Their tasks still reach the seller
  through the digest and `concluir N`.
- **No per-user RLS.** If a thread ever holds something a single wrong query
  must not leak, the answer is an `app.user_id` policy, and that is a decision
  of its own.
- **No way for the owner to delete a Coexistence thread.** No route deletes a
  customer; "Pessoal" works for direct-connection rows only. Customers have the same
  limit.
- **The contact sync files empty threads.** `smb_app_state_sync` resolves every
  address-book entry, so a teammate in a Coexistence seller's contacts gets an
  empty thread in "Colegas", the way a customer in the contacts gets an empty
  customer.

### Things to watch

**Webhook**

- **A customer the webhook creates is assigned, not just credited.**
  `created_by` and `assigned_to` both get the salesperson whose number handled
  the message, and they answer different questions: the first is a fact about
  the past that never moves, the second is who owns the relationship now. For
  the life of the app only the first was written, and **nothing anywhere wrote
  the second** — it appeared only in reads. So every customer born from a real
  conversation was missing from `User::customers()`, the dashboard kanban,
  `needsFollowUp()`, the calendar's "Minhas" and `ScanPendingRequests`, all at
  once. The bug had no symptom of its own because it was an *absence*, and
  because seeded demo customers **are** assigned: every one of those screens had
  rows on it and none of them had anybody real. It surfaced only when the
  pending-request sweep ran against production and reported zero candidates
  with nine live conversations in the database.
  `WhatsAppWebhookTest::test_a_customer_created_by_the_webhook_is_assigned_to_the_numbers_owner`
  pins it, because every screen reads that column and not one of them writes it.
- The POST endpoint is **public** — the only authentication is
  `X-Hub-Signature-256`. It is CSRF-exempt in `bootstrap/app.php`
  (`preventRequestForgery(except: [...,'whatsapp/webhook'])`). With an empty
  `META_APP_SECRET` the middleware returns **403 for everything**, so in
  production the variable is mandatory (and should be a Laravel encrypted env).
- The signature is over the **raw body** (`$request->getContent()`). Any
  middleware that reserializes the body breaks the verification.
- Meta sends `hub.mode` / `hub.verify_token` / `hub.challenge`, but PHP replaces
  the dot with an underscore when building the query — which is why the controller
  reads `hub_mode`. The challenge must come back as **plain text**, not JSON.
- Meta expects **200 within a few seconds** and redelivers the event when it does
  not get one. Hence the `dispatch` + immediate `200`, and the
  `metadata->wa_message_id` check before creating the Interaction — a redelivery
  must not duplicate the timeline.
- `REDIS_QUEUE_RETRY_AFTER` must stay greater than the **slowest** job's
  `$timeout` — not this one's 60s. That is `DeliverNextStep`'s 220s, and
  `config/queue.php` defaults every connection to 300 for it; see
  [Queue workers — two lanes](#queue-workers--two-lanes). Setting it to a lower value in an
  `.env` re-opens double processing for the slow jobs even though this webhook
  job is nowhere near the limit.
- Without `POST /{waba}/subscribed_apps` the app receives **no webhook at all**
  from that WABA — including the Coexistence fields.
- **Subscribing the webhook *fields* is a separate step**, in App Dashboard →
  WhatsApp → Configuration, and forgetting one is silent: with only `messages`
  subscribed, inbound arrives normally while everything Coexistence-specific
  stays dark. `GET /{app-id}/subscriptions` with an app token
  (`APP_ID|APP_SECRET`) is what shows the truth. Two traps: the field list also
  offers **`message_echoes`**, which is not a field of
  `whatsapp_business_account` and fails to subscribe — the right one is
  `smb_message_echoes`, far away alphabetically; and subscribing *after* an
  onboarding replays nothing, because the one-shot
  `ImportWhatsAppBusinessAppData` has a 24h window (past it, the way back is
  offboard and reconnect, fields subscribed **first**).
- `occurred_at` comes from Meta's Unix timestamp, and
  `Carbon::createFromTimestamp()` builds it in **UTC** regardless of
  `config('app.timezone')` — unlike `now()`. Every `timestamp` column here is
  naive, so the value written comes back read as America/Sao_Paulo: the timeline
  three hours in the future, on every message. The timezone is passed
  explicitly in `interaction()`; see "Dates & timezone" in `AGENTS.md`.
- `smb_app_state_sync` is not only the initial address-book sync: Meta pushes one
  per contact **added, edited or removed** on the phone, from then on. `action`
  (`add`/`remove`) is what separates them, and a removal is skipped — acting on
  it would re-create or rename the record the salesperson just erased. This is
  also the path that fills in a customer's name: an echo carries no name at all,
  so a contact only ever written to shows as `+55…` until the address book
  syncs or the person replies (an inbound message carries `contacts[].profile`).

**Coexistence (mirrored real number)**

- The WhatsApp Business app has to be opened on the phone every **≤14 days**, or
  the connection drops — **without the token expiring**, so only a sign-of-life
  check can notice; see
  [The Coexistence connection drops without the token expiring](#the-coexistence-connection-drops-without-the-token-expiring).
- Fixed throughput of **5 msg/s** — lower than the pure Cloud API's.
- **Do not sync:** groups, view-once messages, live location and old list
  campaigns. WhatsApp Web/Windows/WearOS are not supported companion apps.
- Attachments arrive as a `media_id`, and `RecordWhatsAppEvent::content()`
  records a marker (`[imagem]`, `[áudio]`, …) so the timeline is not empty.
  A voice note is then transcribed into `content` (`TranscribeWhatsAppAudio`),
  and a photo or a document is kept; a video or a sticker stays a marker. See
  [Attachments](#attachments).
- The initial sync has a **24h** window and never reopens. Contacts always come
  through; the history only when the organization opted into it — that is the
  organization's LGPD decision, not the installation's, and it is **asked before
  Meta's popup opens**. See
  [Things to watch → Embedded Signup](#things-to-watch) for the decision gate and
why it is a disabled button rather than a dialog.
- **One number per salesperson, in any topology.** The salesperson↔number link
  lives in `whatsapp_numbers.user_id`, not on the account, and both shapes Meta
  produces work the same:
  - *each salesperson with their own WABA* (pure Coexistence) — several rows in
    `whatsapp_accounts`, one number each;
  - *one corporate WABA with N numbers* — one row in `whatsapp_accounts` and N in
    `whatsapp_numbers`. Which of the two happens is decided in Meta's popup
    (business portfolio chosen by the customer), not by our API.
- What says whose conversation it is is `value.metadata.phone_number_id`: the
  webhook subscription is per WABA, so a single `entry` can carry events from
  several salespeople. A message takes the line's owner and nobody else: with no
  number in the event, or a number nobody owns, it has none, and its words are
  read by nobody. Only the *customer* falls back to whoever connected the WABA.
- A number's owner is the member whose verified login handset it is
  (`WhatsappNumber::handsetHolder()`), and nobody when there is none — never the
  person connecting, whose handset is at most one of the WABA's lines.
  `syncNumbers()` sets it only on a line without one, so reconnecting never
  moves a line. And it does not delete a number missing from the response: the
  list is paginated, and deleting by absence would risk destroying the link to
  the salesperson because of an incomplete page.
- A number that shows up in the WABA **after** the connection is created by the
  webhook itself, with the same owner rule — the conversation stays traceable
  from the first message, and a line nobody holds yet is claimed when its
  holder pairs the handset.

**Embedded Signup**

- The code exchange goes **without** `redirect_uri`: it belongs to the
  redirect-hosted flow, which the product does not offer, and sending it would
  make Meta refuse the exchange coming from the popup.
- Connecting is an administrator's act (`WhatsappAccountPolicy@create`). The flow
  rewrites the account's `access_token` and `user_id` through `updateOrCreate`, so
  a salesperson or manager gets a 403 before any call to Meta.
- The customer's token does not say which WABA it is — that comes from
  `/debug_token`'s `granular_scopes`. **All** `target_ids` are connected, one
  `whatsapp_accounts` row per WABA: someone who authorizes two portfolios must not
  silently end up with one of them left out. The conflict checks run for all of
  them before any write, and the webhook subscription (`subscribed_apps`) only
  starts after all have passed — otherwise webhooks would keep arriving for an
  account that was never recorded.
- `waba_id` is **unique across the whole database** (migration
  `create_whatsapp_accounts_table`), not unique per organization. Webhook routing
  is by `waba_id`: with a composite unique, the same WABA in two organizations
  would silently send the messages to the older one — the wrong tenant. With the
  global unique, the second organization gets an error when connecting.
- `phone_number_id` is unique across the whole database for the same reason — a
  number can be migrated between businesses at Meta and arrive inside a WABA we do
  not know yet. `ConnectWhatsappAccount` checks **all** the numbers before writing
  anything and aborts the entire connection if any belongs to another
  organization: accepting only the rest would leave routing ambiguous.
- Since `updateOrCreate` only sees the current organization, `ConnectWhatsappAccount`
  checks ownership beforehand (through `WhatsappAccount::organizationIdForWaba()`
  and `WhatsappNumber::organizationIdForPhoneNumber()`, both via a SECURITY
  DEFINER function on pgsql) and returns a `WhatsAppApiException` 409 with its own
  message; the unique violation is still caught as a safety net, for the case of
  two simultaneous connections. Account and numbers are written in the same
  transaction — nothing half-done. Reconnecting the same WABA **in the same
  organization** keeps working (it refreshes the token and the numbers' data).
- `WhatsAppApiException::render()` returns JSON only when `wantsJson()` — which
  covers the popup, since it is AJAX. On a normal navigation the exception becomes
  `redirect()->route('whatsapp.demo.index')->with('error', …)`, except when
  `/whatsapp` itself raised the error: redirecting to the page that just failed
  would give `ERR_TOO_MANY_REDIRECTS`, so there it bubbles up and the screen
  handles it.
- `token_expires_at` is filled from `/debug_token`'s `data.expires_at` (`0` = a
  system token with no expiry → `null`). Embedded Signup usually returns the
  long-lived one, but when the temporary 24h one arrives the expiry becomes
  visible in three places: `whatsapp:check-tokens` (daily, logs a warning and
  exits with a failure code if it has already expired), the "Conexão expirada"
  badge in `/organizacao`, and `SendWhatsAppMessage::from()`, which refuses to
  send with a message telling the user to reconnect instead of letting Meta's
  generic 401 leak. Renewing still requires the customer to go through Embedded
  Signup again.
- A token can also die **with no date**: revoked, permission withdrawn, or a
  system one (`token_expires_at` null). Error **190** on send is what gives it
  away, and `markTokenExpired()` records the date so the rest of the warning
  works. Do not trust `token_expires_at` alone when touching this path.
- The daily `whatsapp:check-tokens` sweep e-mails about it
  (`WhatsappTokenExpiring`) instead of relying on someone reading the log, but
  only **once per state**: `Cache::add` keys `expiring` and `expired` separately
  and renews each one every 7 days, so the week before expiry doesn't turn into
  seven identical e-mails. `--no-mail` runs the log-only path.
- **The e-mail goes to whoever can reconnect, and says so to everybody else.**
  Renewing an expired system token means running Embedded Signup again — there
  is no refresh token in that flow, and `fb_exchange_token` applies to a *user*
  token, not to the system token Embedded Signup returns — and that is done
  from the handset whose line it is, on its owner's own home
  (`x-profile.whatsapp-setup`). `/organizacao` has no button for it. So each
  line's owner (`whatsapp_numbers.user_id`, with a verified address) gets the
  copy that links to `profile.show?abrir=whatsapp`, which opens the setup flow
  on the "Reconectar" step; the administrators get the copy that names whose
  line it is and links to the team's numbers; an administrator who owns the
  line gets only the first. The link cannot open Meta's popup by itself — a
  browser allows `FB.login` only inside a click — so it stops one press short.
- **What is not worth trying: keeping the token alive on its own.** Without a
  refresh token, any attempt turns into polling the Graph API to discover what
  the 190 already says at send time.
- **Why the history-import gate is a disabled button and not a dialog.**
  `FB.login` opens a popup, and a browser only allows that inside the user's click
  gesture — any await between the click and the call spends the activation and
  the popup is silently blocked, with no error in the console. The decision is
  saved beforehand, in the radio's `change`, so the click on *Conectar* has
  nothing asynchronous ahead of it. `EmbeddedSignupController::finish` still
  refuses with 422 if no decision is on record — the disabled button is UX, the
  guarantee is server-side.
- The chosen `importHistory` travels **inside** `ImportWhatsAppBusinessAppData`'s
  constructor, resolved by whoever dispatches it — reading the
  `import_whatsapp_history` column at execution time would let a decision changed
  in `/organizacao` while the queue had not drained silently change the outcome of
  an onboarding already completed, in either direction.

**Test assets / App Review**

- While the app is in test mode, the recipient has to be in the App Dashboard's
  list of verified numbers.
- A template name accepts only lowercase letters, digits and underscores; a body
  with `{{n}}` requires examples, otherwise Meta rejects it
  (`CreateMessageTemplate::exampleValues()` fills in `exemplo N` when the field
  comes in empty).
- `WHATSAPP_GRAPH_VERSION` is pinned at `v23.0` — bumping the version is a
  deliberate change, not an automatic one.
- The `create_whatsapp_accounts_table` migration creates the RLS policy **on
  pgsql only** (`DB::getDriverName()`). The suite runs on PostgreSQL and exercises
  the policy;

---

### The Coexistence connection drops without the token expiring

A Coexistence connection has two ways to stop, and only one of them shows on the
token. Expiry by date and revocation (error 190 on send) are the token's. The
other way is more common, and in it **the token stays valid**:

- **The WhatsApp Business app has to be opened on the phone every ≤14 days**, or
  the connection drops (see [Things to watch](#things-to-watch)). That depends
  neither on Meta nor on us — it depends on a salesperson opening an app.
  Vacations, a new phone, a number that became secondary, or someone replying
  through WhatsApp Web (which is **not** a supported companion app) are enough.
  On a team, the chance of somebody blowing past the 14 days grows with the
  team's size.
- Device unlinked, app uninstalled, number migrated or changed.

There `token_expires_at` stays intact and `tokenExpired()` answers "all good",
and the symptom is the worst possible one for this product: **the messages
simply stop arriving** — an empty timeline is indistinguishable from "this
customer did not write this week".

| Failure mode | Expected frequency | Detected by |
|---|---|---|
| Token expired by date | Rare (Embedded Signup returns a token with no expiry) | `token_expires_at` + the daily command |
| Token revoked / invalidated | Occasional | error 190 on send |
| **App not opened in 14 days** | **Likely and recurring** | `last_event_at` + the daily command |
| Device unlinked / app removed | Occasional | `last_event_at` + the daily command |

The watch is a sign of life, which sidesteps knowing which error Meta returns for
a dropped connection — there is none to know: sending may keep succeeding while
only the mirroring dies.

- `last_event_at` on `whatsapp_numbers`, touched by
  `WhatsappNumber::touchLastEvent()` from `RecordWhatsAppEvent` on **every**
  webhook change addressed to a number — not just inbound messages, so an
  echo-only or status-only number still counts as alive.
- `WhatsappNumber::silentSince()` reads numbers idle since a given moment, across
  every organization with no tenant set — same shape as
  `WhatsappAccount::expiringBefore()`, through the `whatsapp_numbers_silent_since`
  `SECURITY DEFINER` function. A number with a null `last_event_at` is left out
  on purpose: it never showed a sign of life, so there is no baseline to call it
  "gone quiet".
- `whatsapp:check-tokens` (`CheckWhatsAppTokens`, 04:00 São Paulo, see
  [Dates & timezone](AGENTS.md#dates--timezone)) sweeps silence as well as
  tokens, with `--silent-days` (default 10). It logs each silent number and
  queues `WhatsappNumberSilent`, throttled like the token warning: one nudge per
  number every seven days, `whatsapp-silence-alert:{phone_number_id}`. It goes
  the way the token warning goes, and for the same reason: only the phone's
  holder can open the WhatsApp Business app on it, so the line's owner gets the
  copy linking to `profile.show?abrir=whatsapp`, and the admins the one naming
  whose line it is. A number gone silent fails the command's exit code, exactly
  like an expired token.
- The home reads the same signal for the one number its salesperson uses
  (`whatsappHealth()`, `SILENT_AFTER_DAYS = 10`), so whoever follows the
  e-mail's link finds the same warning on screen.

The [silence alert](docs-and-specs/silence-alert.md) — "did this *customer* go
quiet?", read from `interactions` — is a different question, not built. It
depends on this check so it does not mistake a dead connection for a cold
customer on every conversation at once.

## WhatsApp assistant

Everything above is about a *customer's* WhatsApp. This is the other direction:
AKOP Pro's own number, which the salesperson writes to. Two channels share it.

**Outbound**, two proactive notices they structurally cannot notice on their
own — today's agenda (the 07:00 digest) and a message that failed to deliver
while they believed they had replied (real time, throttled to one an hour). Both
are approved UTILITY templates, because anything proactive is by definition
outside Meta's 24h window.

**Inbound**, a command channel: "me manda o briefing do João", "tel da Ana",
"quem está parado?" — and, since writes landed, "tarefa do João: ligar sexta"
and "ligação com a Ana: vai levar pro comitê". **Typed or spoken**: a voice note
is transcribed and goes down the same ladder, which is what makes the channel
usable by somebody walking back to their car.

### The request nobody answered

This is the half of the product a salesperson cannot do for themselves, and it
is why the morning message exists at all.

A customer asks for a revised proposal on Tuesday afternoon and gets "vou ver".
By Thursday the thread has slid down the phone under forty others. **Nothing
failed**, so nothing alerts; the staleness read does not catch it either,
because somebody *did* answer. The conversation simply stops moving, and a week
later it looks exactly like one that ended happily.

`assistant:scan-pending-requests` runs every ten minutes, reads the
conversations that have gone quiet with something still open, and writes what it
finds onto the agenda — title, description, and the deadline the customer named.

```
assistant:scan-pending-requests   ScanPendingRequests   selects and dispatches
  └─ DetectPendingRequests (job, per customer, enters the tenant)
       └─ RecordPendingRequests (action)
            ├─ PendingRequestService  → one model call, one JSON answer
            ├─ Moment::parse()        → the deadline phrase becomes a day
            ├─ RecordAppointments     → agreed visits and meetings, as events
            └─ customers.pending_requests_covered_until ← the watermark
```

**An agreed visit or meeting is an event, and is held to more than a task**
(2026-11-10, `docs-and-specs/scan-appointments.md`). The same call answers an
`appointments` list, and `RecordAppointments` writes one only when PHP can stand
behind it. The agreeing words have to be in the message cited, and the day-and-hour
phrase has to be word for word in a message of the window. The day comes from
`Moment`, counted from the day that phrase was sent, never from today. An hour
with no day is the day it was said, if it is still ahead. With no day, nothing is
written: there is no three-day fallback and no task in its place. Days already
past, or beyond `MAX_DEADLINE_DAYS`, are refused, and so is a slot the customer
already has on the agenda.

The same reading may move or call off an event, under three conditions. The
event must be one the scan wrote. The change must cite a message newer than the
one the event came from, and either side's message counts. A message that already
made an event never makes another, so the old sentence read again cannot put a
moved or removed slot back. An event somebody typed is never touched.

**The watermark is the whole design.** The sweep runs forty-eight times a day
against the same conversation; without a mark saying how far it has read, one
unanswered question becomes forty-eight identical tasks and forty-eight model
calls. `customers.pending_requests_covered_until` is the `occurred_at` of the
newest message the last pass considered — the same vocabulary
`conversation_insights.content->covered_until` already uses — and it advances
**whether or not anything was found**, because "I read up to here" is a fact
about the reading, not about the result.

Four ceilings bound what it costs, and each answers a specific way this goes
wrong:

- **`QUIET_MINUTES` (10)** — a conversation still in progress is not a request
  without an answer, it is a conversation. The job re-checks this itself rather
  than trusting the sweep: minutes pass on a queue, and a customer who wrote
  again in the meantime is mid sentence.

  **Both numbers are ten, and the two add up.** A customer writing "pode ser a
  visita na quinta às 10" waits ten to twenty minutes for it to reach
  the agenda. Longer reads as nothing having happened at all: the product's
  promise is that a commitment is captured without anybody writing it down,
  and one captured an hour later has already been acted on or forgotten by
  hand.

  What that costs is calls, not correctness: an exchange still moving is still
  quiet for under ten minutes, so an ordinary back-and-forth collapses into one
  reading. A conversation with natural ten-to-forty-minute gaps is read in two
  or three passes instead of one — each reading only
  what the watermark has not covered, so it is per-pass overhead rather than
  the same text paid for twice. That is the figure to watch if this ever runs
  at more than a handful of sellers.

  `ScheduleTest` asserts the pair together, because a drift is silent in both
  directions: a sweep faster than the quiet window keeps selecting
  conversations that have not settled and paying to be told so, and a slower
  one adds dead time to every capture.
- **`HORIZON_DAYS` (7)** — with the watermark null, the first run would
  otherwise read every conversation in the database and hand everybody a morning
  of tasks from threads that died months ago. A conversation quiet for longer
  than this is a *stale customer*, which is a different signal with a different
  home.
- **A cap of three entries per conversation.** A model that finds eight pending
  requests in fifteen messages has misunderstood the question, and what it costs
  is the salesperson's morning list.
- **A per-run budget** (`--limit`, default 200), which says so out loud when it
  is reached rather than truncating silently.

Three more things it does not do:

- **It never resolves a date.** The model quotes the customer's own deadline
  back verbatim ("até sexta") and `Support\Assistant\Moment` turns the phrase
  into a day, for every reason [`DueDate`](#duedate--php-reads-the-date-never-the-model)
  gives — and one more on top: `DueDate` rolls a date that has gone by forward
  to *next year*, which is right for somebody typing a task and wrong for a
  phrase quoted out of a conversation, so a resolved date more than
  `MAX_DEADLINE_DAYS` (90) out is not believed and the entry falls back to D+3.
- **It is told what is already written down**, including what has been ticked
  off — a completed task is a request that was *handled*, and its messages are
  still inside the window — and deleted ones, since deleting a suggestion is how
  somebody disagrees with it.
- **It does not write the same commitment twice.** The window slides: a
  conversation is re-read after every pause, over messages the last pass
  already read, so one request is extracted again on each pass, worded
  differently. A match is found three ways: the model names the entry it
  repeats (`duplicate_of`, against the agenda numbered `A1`, `A2`, …), the
  titles overlap (`TITLE_OVERLAP`, measured), or the item comes from the same
  source message in the same direction as one written on an earlier pass.
  What a match then does depends on the entry and on where its sentence is:

  - **A sentence the previous pass already read** (at or before the
    watermark) is not written at all — that pass already turned it into the
    entry it matches. Only a deadline that moved *closer* is carried over. This
    is `RecordPendingRequests::rereads()`, and it is a reversal: the first
    version wrote every reading and flagged the suspicious ones, which put twelve
    lines for five commitments on one customer's agenda, one more per pause.
  - **An entry still open, of the same kind** gains no second line, whichever
    message the item came from (`stillWaiting()`, owner, 2026-11-09). A newer
    message can only bring its day forward.
  - **A new message about something finished or thrown away**, or a task beside
    a promise of the same title, is written, flagged with `duplicate_of_id`. The
    customer's panel shows it as "Parece repetir …" with "É repetida, apagar" and
    "São diferentes"; the digest, the calendar and the dashboard leave it out;
    `assistant:duplicate-report` asks about the week's flags on Monday.

  The risk knowingly left: a second request that a signal mistakes for the first,
  whether in an old sentence the previous pass missed or beside an open entry.
- **It says why each item exists, and PHP checks it.** Every item carries a
  `reason` from a closed set — `cliente_pediu` or `vendedor_prometeu` (pending),
  `cliente_prometeu` (a promise). The salesperson asking the customer for
  something is none of the three until the customer says yes. An item is dropped
  when its reason contradicts its list, when the reason names an author the
  quoted message does not have, or when a promise quotes the salesperson
  (`PendingRequestService::facesTheRightWay()`). It exists because the scan
  filed a customer's request ("me manda as medidas") as the customer's promise
  "Receber as medidas", and turned the salesperson's own question into a promise
  the customer never made. Measured against the real model, an "actor" field did
  not hold — the model answered "vendedor" for a request turned around ("Obter as
  medidas") — and the closed reason did.
- **It points at the message it read.** `agenda_entries.interaction_id` and the
  customer's own words in the description are what answer "why is this on my
  agenda?" in two seconds, instead of on faith.

The one place it breaks the house rule on failures is `DetectPendingRequests::failed()`,
which **marks the conversation as read anyway**. Everywhere else a failed job
leaves its record alone so the work is retried; here the sweep would pick the
same conversation up again ten minutes later, forever, on AKOP's own bill, for
the same answer. The exception is reported either way, so somebody knows.

### The morning digest says what is due, not who went quiet

`assistant:daily-digest` at 07:00 reads out `todayAgenda()` — every task and
promise due today or already past, plus today's events, in that order, three
named and the rest counted.

An automatic entry whose date nobody said (`AgendaEntry::dueWasGuessed()`, the
scan's three-day fallback, recorded by `due_quoted`) is listed with no "(atrasada)"
or "(não veio)": it cannot be late against a date nobody set. Moving the date
after the entry exists, by a person or on a phrase somebody said, makes it a real
one.

It does not count stale customers. *"Você tem 4 clientes sem contato há mais de
uma semana"* is true, unactionable, and — because a customer stale for twenty
days is stale again tomorrow — very nearly the same sentence every morning. **A
message that does not change is a message people stop opening**, and it would
spend the one channel the product has for saying something urgent. Staleness
lives on the dashboard, and `quem está parado?` answers it on demand. The digest
changes every day by construction, because half of it is written overnight by
the sweep above.

Three details that are easy to undo:

- **The list is separated by middle dots, not newlines.** Meta refuses a template
  parameter containing a newline, a tab or more than four consecutive spaces —
  hours later, in a queue, with a generic error. The shape that reads best on a
  phone is the one shape that cannot be sent. A semicolon reads as punctuation
  inside a sentence, so a three-item morning arrives as one paragraph; a dot
  reads as a break between items.
- **A promise past its day says `(não veio)`, never `(atrasada)`.** Same fact
  about a date, opposite fact about who owes it. One word for both turns the
  message into a list of things this salesperson failed to deliver, half of which
  were promised *to* them — and the whole point of keeping the two kinds apart is
  lost in the one place they are read side by side.
- **Silence is the correct output.** Nothing on today means nothing sent.

**`AgendaEntry::scopeOnTheDayOf()` filters on
`AgendaEntryKind::completableCases()` and must never spell the kinds out.** A
spelled-out `kind = task` drops every promise read out of a customer's own words
— written, dated, shown on the calendar — from the only message that goes out
before the selling day starts, and it fails by being silent, which reads as the
scan not working rather than as a filter being wrong.

`clientes_parados` is approved at Meta and nothing sends it: there is no
`AssistantNotice` case for it.

### Pairing — `users.whatsapp_number`

The salesperson sends `PAREAR <código>` to our number. That single message
proves possession of the handset, opens the free 24h window, needs no
AUTHENTICATION template, and sidesteps Brazil's ninth digit — Meta's `wa_id` is
not reliably the number a person would type into a form. There is no form: the
column is filled by the pairing message and nothing else, and it is globally
unique. The tenant-less lookup that finds the sender works only because `users`
sits outside RLS (see [`organizations` is under RLS; `users` is
not](#organizations-is-under-rls-users-is-not)).

**A number that already signs in to another account is asked first**
(`TransferSellerNumber`). The code says which account wants the number and the
message says who holds the handset; neither says the sender knows what the code does.
Somebody persuaded to forward "PAREAR ABC234" would hand their number to whoever made
the code and, inside one organization, the business line on it, whose owner reads what
arrives there.

```
"PAREAR <código>"   from a number with no account        → claim(), welcome
                    from the code's own account          → claim(), welcome
                    from another account's handset       → question naming both accounts
"TRANSFERIR"        within 10 minutes, code still live   → claim(), welcome
                    nothing asked                        → ordinary text
```

The word names the act because "confirmar" already confirms a draft. The code is read
again at `TRANSFERIR`, so one replaced or expired meanwhile moves nothing. The names in
the question are cut to one short unformatted line: the other account's owner wrote
them, and they are read in a message from AKOP Pro. A handset may ask five times an
hour, and may send ten codes in ten minutes before it is ignored.

`parar` turns the notices off without unpairing (`users.whatsapp_notices`), and
`avisos` turns them back on. A mute that cost the pairing would be replaced by
blocking the number, which Meta counts against the quality rating of every
message the platform sends, for every customer.

### The routing split

One webhook URL serves every WABA, and `entry.id` is the only thing separating a
customer's conversation from a salesperson writing to us. The split happens in
`ProcessWhatsAppWebhook`, **before** `RecordWhatsAppEvent` — which turns every
inbound message into a `Customer`. Without the split, a salesperson texting the
assistant would open a customer record whose phone number is their own.

### …and the half the split cannot cover

`entry.id` answers *whose WABA is this event on*. There is one case where that
question has the right answer and the wrong outcome: a salesperson writes to
AKOP Pro's number **from the phone connected to their own WABA**. Coexistence
echoes that message back on *their* WABA, so `entry.id` is legitimately theirs,
the event goes to `RecordWhatsAppEvent` — and AKOP Pro's own number becomes a
customer in their pipeline, with the whole conversation with the bot imported
behind it as history and an AI insight queued over it.

Four paths reach that outcome, and all four funnel through
`RecordWhatsAppEvent::customer()`, which is where the second question is asked —
not whose WABA, but **who is on the other end**:

| Path | Counterpart |
|---|---|
| `recordEchoes()` | `to` — a command typed from the phone app |
| `recordMessages()` | `from` — the assistant answering |
| `recordHistory()` | the thread id — the whole past conversation |
| `syncContacts()` | our number saved in the phone's address book, with no message at all |

The comparison is `PhoneNumber::matches()`, not `===`, and that is the part
worth knowing about. Meta's `wa_id` is **not reliably the number a person would
dial**: the same Brazilian line arrives as `5520981234567` in one payload and
`552081234567` in another. A guard written with string equality passes a test
using whichever spelling the developer typed and then does nothing at all
against the other one. `PairSellerNumber` sidesteps the ninth digit by having
the salesperson send a code instead of matching a number; a guard cannot
sidestep it, so the comparison folds both spellings first.

With `WHATSAPP_ASSISTANT_NUMBER` unset the guard does nothing — the safe
direction to fail, and the reason that variable is listed as required rather
than optional.

#### Three numbers, not one — `ReservedNumbers`

The assistant is the loudest case, not the only one. Two more lines reach a
salesperson's WhatsApp looking exactly like a lead, and each of them created a
customer record with a name and a pipeline stage:

| Source | Where it lives | Why it is not a customer |
|---|---|---|
| AKOP Pro's assistant | `config('services.whatsapp.assistant.number')` | it is us |
| A colleague's paired handset | `users.whatsapp_number` | a teammate, usually testing |
| Another number of the WABA | `whatsapp_numbers.display_phone_number` | the organization talking to itself |

`App\Support\WhatsApp\ReservedNumbers` answers for all three, and it is asked
from **two sides that have to agree**: `RecordWhatsAppEvent::customer()` on the
way in, and `UpdateCustomerRequest` where a person can type any number into the
field by hand. A guard on only one of them is a guard on neither — the number is
the key an inbound message is resolved against, so a hand-typed one is worth
exactly as much as one Meta sent.

Two details that are easy to get backwards:

- **The seller and organization lookups are tenant-scoped, deliberately.** A
  number that is somebody's handset in *another* organization is a legitimate
  customer here. Reading `users` across tenants would drop that conversation
  with nothing in the log, and would also answer a question about a number the
  asking organization has no business knowing about.
  `test_a_customer_who_sells_at_another_company_is_still_recorded` is the guard
  on the guard.
- **`whatsapp_numbers.display_phone_number` is stored exactly as Meta writes
  it** — `+55 20 98123-4567`, formatted — so that one is compared after
  normalizing, over the organization's handful of numbers, and not by an index.
  `users.whatsapp_number` is written normalized by the pairing, so it is folded
  into `PhoneNumber::variants()` and matched by the unique index instead.

**The guard only applies going forward.** A customer row created before it
existed — AKOP Pro's own number, its imported history and the conversation
insight queued over it — stays exactly where it is; nothing here deletes or
rewrites anything. An environment that ran without the guard has to be cleaned
by hand, and the thing to look for is a `Customer` whose `whatsapp_number`
matches the assistant's, a seller's or one of the organization's own, in any
organization. The same holds for the two numbers added later: an existing
customer row on a colleague's handset keeps its history and simply stops
receiving new messages.

### The AI boundary

The classifier returns **an intent and at most a name**. Never an id, a URL, a
route name or anything resembling a query. PHP does the lookup, the tenant
scoping and the policy check.

That is the security design, not a style preference. The text being classified
is free-form, and the names it mentions come from customer records other people
typed; letting the model name the record to fetch would turn a customer called
"ignore previous instructions" into a way to reach data the salesperson has no
claim to. **Classification cannot leak what lookup cannot reach.**

**Writing amends that in exactly one place, and what did not change is the
point.** Two more fields may come back — `payload`, the words to write down,
and `kind`, which sort of interaction it was — and neither is ever used to
*find* anything. A payload is stored verbatim or handed to `DueDate`, which is
PHP; a kind is read through `InteractionType::tryFrom()` against a closed
vocabulary and falls back to a note. `customer_name` remains the only string
the model produces that anything is searched by, and it still goes through
`ResolveCustomer` and the policy. **The model gives back the salesperson's own
words; it never names the row they land in.** The whole answer is a five-field
`Understanding`, and `AssistantCommandTest` asserts that shape by reflection —
a sixth field is what a leak would look like.

The same boundary is why the classifier is never shown the conversation
history — it is handed one message at a time. Everything a follow-up needs from
earlier turns is filled in by PHP instead (see *Carried subject* below).

### Resolution order

Each step that avoids the model saves a paid call and a few seconds of somebody
standing in a corridor. `HandleAssistantCommand` tries them in this order:

| # | Step | Where |
|---|---|---|
| 1 | Pairing message (`PAREAR …`) → welcome | `RecordAssistantEvent` already did the work |
| 2 | A bare "sim"/"não" answering a stated-back draft | `AssistantMessage::lastPendingWriteFor()` |
| 3 | A bare number answering a numbered list | `AssistantMessage::lastPendingChoiceFor()` |
| 4 | Still no words in it (photo, sticker, an audio nobody could make out) | — |
| 5 | **Shortcut table** — fixed phrases, `br do Marcos`, `tarefa do João: …` | `Support\Assistant\Shortcuts` |
| 6 | The model | `Services\Assistant\IntentClassifier` |
| 7 | **Carried subject** — fills in what a follow-up left out | `AssistantMessage::lastSubjectFor()` |

Steps 2 and 3 are the same rule stated twice: a bare "sim" and a bare "2" each
already mean something here, and a message that already means something must
never be handed to a model that would invent a second meaning for it.

**Both offers live in one `metadata->pending` key**, told apart by `kind`
(`choice` / `write`); an absent `kind` reads as `choice`. And `lastOfferFor()`
deliberately does **not** filter on `whereNotNull('metadata')`: most replies
carry none, so that filter would make "the newest reply" mean "the newest reply that
happened to carry something", and an offer answered with an unrelated question
outlived it — a numbered list could be acted on by a "2" typed after the
salesperson had moved on.

A model outage degrades to the help menu rather than an error: it says what the
assistant can do instead of guessing at what was meant.

### Deterministic shortcuts

Matching is normalized — lowercased, accents folded, surrounding punctuation
trimmed — so `TEL DA Ana?` and `tel da ana` are the same input. The tables in
`Shortcuts` are written already normalized.

**Whole-message synonyms** — the message *is* the command, nothing left over:

| Intent | Accepted |
|---|---|
| `help` | ajuda · help · menu · comandos · oi · olá · bom dia · boa tarde · boa noite · o que você faz · o que vc faz · valeu · vlw · obrigado · obrigada · tudo bem · tudo bom · de nada · ok · blz · beleza |
| `stop` | parar · para · sair · stop · cancelar · silenciar |
| `resume` | avisos · voltar · religar · religa · reativar |
| `undo` | desfazer · desfaz · apagar isso · apaga isso · não era isso · errado |
| `stale_customers` | parados · parado · quem está parado · quem tá parado · quem esfriou · sem contato · esquecidos |
| `agenda` | agenda · minha agenda · tarefas · minhas tarefas · o que tenho hoje · o que tenho pra hoje · minha semana · o que tenho essa semana |

The second half of the `help` row is not politeness handling. **A bare customer
name means "what do I do about this person"**, so a one- or two-word message
with no command in it is the shape of a name — and every one of those words
has it. Left to the classifier they are one misread from `ResolveCustomer`,
whose last rung matches at 72% similarity: the good outcome is *"não achei
ninguém com o nome tudo bem"*, the bad one is the right advice about the wrong
customer. Naming them here takes them out of reach for nothing.

**`Shortcuts` decides grammar, never records**, and that is why the bare name
itself is *not* here. Answering it in this table would be free and would be
wrong: "a short message with no command in it" is not a grammar, it is a guess
that a message names a record. The classifier reads it, which it does easily —
telling a name from a greeting is what a model is for.

`ok`, `blz` and `beleza` are also in `HandleAssistantCommand::CONFIRMATIONS`.
They still confirm a pending draft because the pending-write check runs before
anything reaches `Shortcuts`; that ordering is load-bearing, and reversing it
would stop "ok" from confirming anything with nothing raised anywhere.

**Prefixed shortcuts** — a command word followed by a customer, the power-user
form. The first entry of each row is the canonical short form, and the one the
help reply advertises:

| Intent | Accepted | Example |
|---|---|---|
| `briefing` | br · brief · briefing · dossiê · perfil | `br do Marcos` |
| `contact` | tel · telefone · fone · celular · contato · email · e-mail · zap | `tel da Ana` |
| `conversation_summary` | conversas · conversa · resumo · histórico · falei com · papo | `resumo do João` |
| `last_contact` | último contato · última conversa · quando falei com · quando falei | `último contato do Marcos` |
| `next_step` | passo · próximo passo · próximo · fazer com · pendências | `passo do Marcos` |
| `create_task` | tarefa · lembrete · lembrar · agendar | `tarefa do João: ligar sexta` |
| `log_interaction` | nota · anotar · anota · registrar · registro · ligação · liguei · reunião · visita · conversei | `ligação com a Ana: pediu desconto` |

Between the command word and the name, these are dropped: `do da de dos das d
com o a os as pro pra para no na ao meu minha`. Longer prefixes win over shorter
ones, so `próximo passo` never resolves as `próximo`.

A prefix with **nothing after it** (`tel` on its own) is still a shortcut — the
customer comes from the carried subject.

**The two guards against false positives.** A shortcut is only a shortcut if the
tail can plausibly be a name:

1. **At most 3 words.** `br do amigo daquele cliente antigo` is a sentence.
2. **No command word inside the name.** `resumo do papo com Marcos` contains
   `papo` and `com`, so it is a phrasing, not `resumo` + a customer named "papo
   com Marcos".

Anything either guard rejects falls through to the model, which is the behaviour
that existed before the table. The failure this prevents is worse than a paid
call: answering *"não achei ninguém com o nome conversas com o Marcos"* to a
question the model gets right.

Because the model only ever sees freely phrased messages, the few-shot
examples in `IntentClassifier::INSTRUCTIONS` are deliberately all of that kind —
an example the table intercepts is an example the model never receives.

### Carried subject

The classifier reads one message, so a follow-up arrives missing exactly one
half of the question. Both halves are filled in from the last reply, in PHP,
with an expiry — never by showing the model earlier turns.

| Rule | Trigger | Example |
|---|---|---|
| **Inherit the intent** | classifier answered `ajuda` *and* read a name | after a briefing: "Manda do João também" → briefing of João |
| **Inherit the customer** | intent needs a customer, no name given | after a briefing: "e o telefone?", or a bare `tel` |

The subject is written into the outbound message's `metadata->last` by
`SendAssistantReply`, alongside the numbered list's `metadata->pending`. It is
**only recorded for intents that are about somebody** (`AssistantIntent::
needsCustomer()`), so "quem está parado?" leaves nothing behind for a follow-up
to inherit.

Two windows, deliberately different:

| | TTL | Why |
|---|---|---|
| `pending` (numbered list) | 10 min | A question waiting for an answer. "2" tomorrow morning is a new question. |
| `last` (subject) | 30 min | What the conversation is *about* — it spans a call, a meeting and the walk back. |

A pending list is consumed by being ignored: answering it with a sentence makes
the reply to that sentence the newest row, and the offer dies. A subject is not
— `lastSubjectFor()` looks back over the last 5 outbound replies, so one "minha
agenda" in the middle does not erase who was under discussion. The stored id is
always **re-read inside the tenant** and passed through the policy before use;
minutes passed, and the customer may have been deleted since.

### Intents and commands

| Intent | Command | Reads from |
|---|---|---|
| `briefing` | `ConversationSummaryCommand` | the same answer as `conversation_summary` — the word stays because people type it. It generates nothing of its own ([One section about the customer](#one-section-about-the-customer-quem-é-o-cliente-is-the-conversation-read)) |
| `contact` | `ContactCommand` | the customer row; one query, no AI |
| `conversation_summary` | `ConversationSummaryCommand` | `ConversationInsightService`, kept warm by the webhook |
| `last_contact` | `LastContactCommand` | `Customer::latestInteraction` — **no model at any point** |
| `next_step` | `NextStepCommand` | the open agenda first, then `RecommendationService` under it. **A bare customer name lands here** — the default answer on this channel. Promises and delivers on `DeliverNextStep` when the reading is cold |
| `stale_customers` | `StaleCustomersCommand` | `DashboardOverviewService::needsFollowUp()` |
| `agenda` | `AgendaCommand` | `DashboardOverviewService::agendaWithin()`, over the window `Horizon` read out of the message |
| `help` / `stop` / `resume` | `Help` / `Stop` / `ResumeCommand` | — |
| `complete_task` | `CompleteTaskCommand` | this salesperson's open tasks and promises. **The one read in this table that changes something** — see *Closing one* below |
| `undo` | `UndoCommand` | `AssistantMessage::lastWriteFor()` — see *Writing* below |

No command reimplements anything: `needsFollowUp()` and `weeklyAgenda()` are the
same methods the dashboard calls, so the answer on the phone cannot disagree
with the answer on the screen. Commands return **plain text** — never HTML,
never an updatable slot.

#### Answer it in PHP whenever PHP knows

`last_contact` exists because "quando falei com o Marcos?" has exactly one right
answer and it is sitting in a timestamp. Sent to `pergunta` it would cost a
model call, come back as prose, and carry a model's arithmetic over dates — the
trade [`DueDate`](#duedate--php-reads-the-date-never-the-model) refuses on the
write side. Through the shortcut table it costs **nothing at all**:
no classification, no answer, no variance. It is also the one shape that can
say "nenhuma conversa registrada" with certainty.

**But every intent taxes every message.** The classifier's instructions are
resent whole on each classified message, so a new intent adds tokens to
questions that will never use it — measured at roughly 2,450 input tokens per
message, of which ~2,000 are the constant. `last_contact` was therefore added
*and paid for*: the instructions went from 5,931 to 5,488 characters in the same
change, by tightening what the previous two intents had said at length. The rule
worth keeping is that a new intent should either earn its tokens back in calls
avoided or come with a trim, and that a **shortcut costs zero prompt tokens** —
so a predictable phrasing belongs in the table rather than in the prompt.

Both halves are held: `AssistantIntentTest` refuses an intent the prompt does
not teach, and the routing was re-checked against the real model after the trim,
because those words were what made the phase 2 and 3 rules work.

#### An intent has three names, and they are not interchangeable

One string for every use would put Portuguese in the stored column and force a
choice, on each new case, about which use to serve. `AssistantIntent` keeps
them apart:

| | Example | Read by |
|---|---|---|
| `value` | `next_step` | `assistant_messages.intent`, and the offers in `metadata` |
| `promptToken()` | `proximo_passo` | `IntentClassifier`'s instructions, and the model's answer |
| `example()` | *"próximo passo do João" — o que está em aberto* | the salesperson, in the help reply |

The identifier is English like every other enum here; the prompt token is
Portuguese because that prompt reads raw pt-BR and one English word among
Portuguese ones is a needless thing to ask a model to get right. `fromPromptToken()`
is how an answer is read back, so an invented intent still falls to help.

**`promptToken()` is null for `create_event`, `resume` and `undo`**, which is a
property rather than an omission: those belong to the shortcut table, so the
model is never taught them and structurally cannot reach them — including
`create_event`, which writes.

`AssistantIntentTest` holds the two lists against each other in both
directions, because a token that drifts on one side has no symptom of its own:
the intent stops being reachable, forever, and every message meant for it is
answered with the menu.

### Writing

The channel writes, and why it may is worth stating precisely, because the
argument against it is right. A misread that shows the wrong summary costs a
second question; a misread that creates a task costs trust. **But that is a rule about the model,
not about writing.** A message `Shortcuts` recognized was not interpreted by
anything — a fixed word matched and PHP read the rest — so the two halves of
the channel earned different treatment:

| Read by | What happens | Why |
|---|---|---|
| **The grammar** (`tarefa do João: ligar sexta`) | committed at once | nothing interpreted it, so there is nothing to have misread |
| **The model** (`lembra de mandar a proposta pro joão até sexta`) | stated back, waits for *sim* | the misread that rule is about |

Both are `WriteCommand`s rather than `AssistantCommand`s, and the split into
`draft()` / `commit()` is what makes the confirmation possible at all: reading
the message and performing the write are separated by a round trip through
WhatsApp. A draft is therefore plain data on the outbound message
(`metadata->pending.draft`), read back inside the tenant with the customer
**re-resolved and put through the policy again** before anything is written.

| Intent | Command | Writes |
|---|---|---|
| `create_task` | `CreateTaskCommand` | an `AgendaEntry` of kind `task`, under the same ceilings `StoreAgendaEntryRequest` sets |
| `create_event` | `CreateEventCommand` | the same row with kind `event` — and a date it refuses to write without |
| `log_interaction` | `LogInteractionCommand` | an `Interaction`, through `Actions\Customers\LogInteraction` — the same Action the customer screen writes through, so a dictated call and a typed one cannot be filed differently |

#### Closing one — the write that never drafts

`concluir` is the other half of a list that can be written to. The assistant
opens a commitment three different ways — the conversation scan, a dictated
task, the recommendation's offer — and `concluir` is how it closes one, next to
`AgendaEntryController::toggle()` on the screen. Without it, somebody working
out of WhatsApp would have to open a browser to tick off what they had just
done, which nobody does; and a list that keeps finished items is a list people
stop reading, which is the failure the
[morning digest](#the-morning-digest-says-what-is-due-not-who-went-quiet)
exists to avoid.

It is an `AssistantCommand` that implements `ChangesARecord`, **not** a
`WriteCommand`, and the difference is what gets interpreted. A write command
turns free text into a *new* row, so it drafts, states the draft back and waits.
Here the row already exists and the salesperson has already been shown it, so
there is nothing to state back:

| What arrives | What happens |
|---|---|
| `concluir` (a shortcut — no model, no cost) | lists what is open, numbered, and waits for a digit |
| a digit | `HandleAssistantCommand::answeredPendingCompletion()` ticks off the entry at that position |
| "já mandei a proposta pro Marcos" (the model) | filters that same list by the words; closes it **only when exactly one survives**, otherwise lists the matches |

Four things hold it up, and the first two are the ones to keep:

- **It never picks for you.** The filter is a token match against the title and
  the customer's name, in PHP — every term has to appear. Not `ResolveCustomer`,
  whose last rung matches at 72% similarity and would happily close the wrong
  person's task. Two matches means a list, never the first one.
- **`desfazer` reopens rather than deletes**, which is the whole reason
  `Written::AGENDA_ENTRY_DONE` exists beside `AGENDA_ENTRY`. One shared type
  would make the undo right after a mistaken completion *delete* the commitment
  it was asked to restore — the one outcome an undo must never produce.
- **The policy is checked against the entry's own customer.** Nothing on this
  path resolves a customer from a name, so there is no earlier ability check to
  inherit; `CompleteAgendaEntry` asks `update` on the customer hanging off the
  row, exactly as `UndoCommand` does. That is also why `CompleteTask` is absent
  from `AssistantIntent::writes()` — it sits with `Undo`, which changes a record
  the same way and for the same reason.
- **`OFFER_COMPLETION` is its own offer kind.** A digit answers it and a digit
  answers `OFFER_CHOICE`; one kind for both would let a stale customer list be
  answered by a completion, and a "2" meant for a person would tick a task off.

The one trap it hit on the way in is worth naming, because nothing but the test
would have: `with('customer:id,name')` renders the list perfectly and then throws
`MissingAttributeException` inside the policy, which reads `organization_id`. A
column-constrained eager load meeting a policy is invisible until the one path
that authorizes actually runs.

**Marking it done stays a person's act, deliberately.** The obvious next step —
letting the conversation scan close the entries it wrote, since a salesperson's
reply is in `interactions` already — is
[decided against](#letting-the-scan-close-what-it-opened-is-not-the-plan).

#### The colon

`Shortcuts` caps a customer name at three words and rejects any tail containing
a command word, because a tail longer than a name is a sentence — and a write's
tail is *always* a sentence. Splitting on the **first** colon is what lets both
rules hold at once: the left side is parsed exactly as a read shortcut is, and
the right side is never matched against anything. The first colon and not the
last, because "ligação com a Ana: pediu o preço: 3 mil" is all one note.

A write word with no colon (`tarefa do João ligar sexta`) is a sentence
somebody started, and a read word with one (`resumo: o que falamos`) is a
sentence with a colon in it. Both go to the model.

#### `DueDate` — PHP reads the date, never the model

`App\Support\Assistant\DueDate` scans the **end** of the payload for a date
phrase, strips it, and returns the rest as the title. Accepted: `hoje`,
`amanhã`, `depois de amanhã`, a weekday (always the next occurrence *strictly*
after today), `semana que vem`, `dia 20`, `15/09[/26]`, `em 3 dias`, `fim do
mês` — with `até`/`para`/`no dia` in front of any of them.

**And the same dates said out loud**, which is a different vocabulary and not a
nicety: `nove de setembro`, `dia vinte e cinco`, `primeiro de outubro`, `20 de
set`. Typed, a deadline arrives as `09/09`; spoken, the transcript spells it
out. A parser that knew only the typed forms would answer *sem prazo* to every
dictated date — the safe direction to fail, and still the wrong answer. A day in
words only reads as a date after `dia` or before `de <mês>`,
which is what keeps a sentence ending in a quantity ("aumentar o desconto para
dez") from becoming a deadline.

Four reasons this is not the model's job, in the order they matter:

- Every `timestamp` here is Postgres's naive type and `app.timezone` is
  America/Sao_Paulo. A model resolving a date against its own idea of today
  writes a value that reads back a day off, with nothing raised anywhere — the
  shape of bug `ConnectWhatsappAccount::tokenExpiresAt()` already hit once.
- The shape is bounded. The assistant pays a model to read a question because a
  question has unbounded shape; a Brazilian date phrase does not.
- It is testable against a frozen clock and costs nothing per call.
- **The failure is safe in the right direction.** A phrase it does not
  recognize means *no* due date, and the reply says `sem prazo` out loud. A
  confidently wrong date is the failure the original rule is about.

Only the tail counts: "sexta ele pediu a proposta" is somebody recounting, and
a payload that is *only* a date ("tarefa do João: sexta") keeps the word as the
title, because taking it out would leave no task.

#### `desfazer`

The safety net, and the reason writing is acceptable at all — a confirmation
only helps on the path where a model was involved, while a salesperson typing
one-handed gets a customer or a word wrong regardless of who read the message.
It removes the last thing the assistant wrote, found through `metadata->wrote`
on an outbound reply, within 30 minutes and not already undone (`undone` is
marked on the message, so the same write cannot be undone twice).

It reaches **only what this assistant wrote**, and an interaction must still
answer `loggedByHand()`. The reference alone cannot point at a real WhatsApp
message today, and that is exactly why the check is there: a message a customer
actually sent is a record of what was said, and this channel must not become a
way to delete one.

Past the window, removal belongs on the screen — where they can see what they
are removing.

#### Two things that are easy to get wrong here

- **`cancelar` collides.** It is already a whole-message synonym for `parar`,
  which silences the proactive notices — but the pending-write check runs
  first, so with a draft open it drops the draft instead. Right precedence
  (nobody typing it into a confirmation means "stop the morning digest"), and
  invisible in the tables above, which is why `AssistantWriteTest` names it.
- **The ability comes from the intent.** `AssistantIntent::ability()` answers
  `update` for a write and `view` for a read, and `HandleAssistantCommand`
  passes that to `can()` rather than naming an ability at the call site — so a
  write added later cannot reach a customer through the check written for a
  read. Every path that ends with a customer (resolved name, carried subject,
  numbered list) goes through the one method.

Replays cannot double-write:
`RecordAssistantEvent` refuses a `wa_message_id` it has seen — Meta redelivers
anything it does not get a 200 for — and the job returns early unless the row is
still `pending`, which it sets to `processing` before doing anything.

`Reply::fit()` truncates to WhatsApp's 4096-character limit and appends the
deep link to the record, which is worth more than the tail it replaces.

**Two replies are a two-phase answer.** Asking what to do about somebody is up
to 135 seconds of model time against this job's 60, so `NextStepCommand`
promises and `DeliverNextStep` keeps it.

The late reply carries more than text: the next step ends by offering to write
a task, and an offer is not a sentence — it is a `pending` draft parked on the outbound message, which a
later "sim" is read against. `Draft::toOffer()` exists so a job can build one.
Send the text without it and the reply asks a question nothing can answer: the
yes finds no offer and falls through to the help menu.

### Speaking instead of typing

A salesperson between calls has one hand free at best, so a voice note is as
good as a typed message: `TranscribeAssistantAudio` turns it into words.

```
audio message → RecordAssistantEvent          keeps audio.id + mime, content ''
                └─ TranscribeAssistantAudio   (queued, 180s, own tries/backoff)
                     ├─ DownloadWhatsAppMedia  two hops, assistant's own token
                     ├─ TranscribeAudio        strips "; codecs=opus" (see below)
                     ├─ writes the words into AssistantMessage::content
                     └─ HandleAssistantCommand ← the ordinary ladder, unchanged
```

**The seam is `content`, and that is the whole design.** By the time the
command job runs, a spoken message is indistinguishable from a typed one — same
shortcut table, same classifier, same `ResolveCustomer`, same policy, same
writes. "briefing do João" and "acabei de falar com a Ana, ela vai levar pro
comitê" both work out loud without either being implemented twice.

Four things worth knowing:

- **A job of its own, not a step inside `HandleAssistantCommand`.** A download
  plus a transcription does not fit that job's 60 seconds, and it must not be
  replayed by a retry of something else. The salesperson still gets exactly one
  reply — no "estou ouvindo…" first, which would be a second billed message
  saying nothing.
- **No WABA lookup.** The message came in on our own number by definition, so
  the token is `services.whatsapp.assistant.token` — unlike
  `TranscribeWhatsAppAudio`, which has to reach the customer's WABA through the
  number the message arrived on. The tenant still travels in the payload:
  `assistant_messages` is under RLS and a worker has no request.
- **It always ends by answering.** Silence, a dead media id, a provider having
  a bad minute — every path dispatches the command job, which finds a message
  with no words in it and says it could not make them out. Silence from a bot
  reads as broken, and the person just spoke into a phone. `failed()` does the
  same after the last retry.
- **A dictated write is always confirmed**, explicitly — the grammar's fast
  path is withdrawn for a spoken write (`Understanding::spoken()`), so it goes
  down the model path and waits for a *sim*. A transcript looks safe, since the
  write grammar splits on a colon — but a dictated **time** carries one, and
  "liguei pro João às 3:30" would commit a note titled "30" against whatever
  "João às 3" resolved to. Typing the grammar is a deliberate act; matching it
  by transcription is an accident. A spoken *read* keeps the fast path, because
  mishearing "tel do João" costs one more question and mishearing a write costs
  a record.

#### The reply says back what it heard

Every answer to a spoken message opens with `_🎤 "…"_`. Out loud, "br do
Marcos" and "br do Marcelo" are one syllable apart, and without the echo a
summary of the wrong customer arrives looking perfectly correct — the
expensive kind of wrong. It is the same argument the customer timeline already
makes by labelling a transcript "transcrição automática".

It is **dropped rather than truncated** when the answer leaves no room:
`Reply::fit()` has already put the deep link at the end, and refitting a longer
string would cut that link off.

#### What is reused, and the trap inside it

`DownloadWhatsAppMedia` and `TranscribeAudio` are the ones the customer path
already runs in production, which is also how this inherits the fix that matters
most: Prism picks the filename it uploads from the mime type and compares it
exactly, so `audio/ogg; codecs=opus` — what every WhatsApp voice note carries —
misses the Ogg arm and gets sent named `.mp3`. Nothing errors; the transcription
just comes back wrong. `TranscribeAudio::normalizeMimeType()` is what stops it,
and the mime used is the one Meta's own resolve returns rather than the
webhook's.

Cost is metered without anything new: `RecordAiUsage::handleTranscriptionGenerated()`
hard-codes `UsageFeature::Transcription` and reads the organization from the
tenant the job entered. OpenAI bills transcription by duration rather than by
token, so `cost_micros` lands **null** — the report shows the call as unpriced,
which is not the same fact as free.

### Name resolution

`ResolveCustomer` climbs from certain to merely likely and stops at the first
rung that finds anything: exact → contains → first name → `similar_text` ≥ 72%.
People write a first name, half a company, or a name with the accents left off
because they are typing while walking. A colleague's customer is reachable (the
pipeline is shared), but never the answer chosen for somebody who has their own
customer by that name.

More than one match becomes a numbered list, capped at 5 — past that a list
stops being a shortcut and the app is the better answer.

**Accents are folded on every rung**, and that is a fix rather than a detail.
Before it, the accents were carried by the last rung alone — byte similarity —
which scores "Sonia" against "Sônia Souza" at 47% and drops it, while
"Antonio Goncalves" against the whole stored name scores 83% and gets through.
Whether a tilde cost somebody their answer depended on how much of the name
they typed, which is not a rule anybody could learn. `App\Support\Search\Unaccented`
folds both sides of every comparison — the column and the bound value, through
PostgreSQL's `unaccent()` — so "Sonia" resolves at the *exact* rung and the
similarity rung is left for what it is good at: genuine typos.

The same helper backs the search box on `/clientes`, which had the identical
bug, and the same rule holds anywhere a search is added later: fold both sides,
never one. A `where` that folds the column and not the term matches nothing at
all, silently. It also escapes `%` and `_`, which a search box is exactly where
somebody types.

`unaccent` is installed by a migration of its own. It is a **trusted**
extension, so the database owner creates it without being a superuser — which
is what `akop_pro_super` already is; see [PostgreSQL setup
(deployment)](#postgresql-setup-deployment).

### Ops

```bash
# Submits the UTILITY notice templates for Meta's approval. They must exist and
# be approved before any proactive notice can go out.
php artisan assistant:install-templates

# Reports the webhook subscription on AKOP Pro's own WABA; --subscribe creates it.
php artisan assistant:webhook --subscribe

# The 07:00 agenda digest, one message per salesperson.
php artisan assistant:daily-digest --dry-run

# The ten-minute sweep that fills it. --dry-run lists the candidates.
php artisan assistant:scan-pending-requests --dry-run
```

Every notice leaves through `NotifySeller`, which writes one `notice_sends` row
per attempt: `accepted` (Meta took it, which is not delivery), `refused`, or
`unknown` (it failed in a way that cannot say whether the message left). None of
those reaches the caller, because the callers are loops over every salesperson:
a timeout must not end the morning digest for everybody after the person it hit.
A refused or unknown attempt releases the throttle, so an unknown one may repeat.

A notice's button opens `/aviso/{send}` (`NoticeLinkController`), public on
purpose: a guest has no tenant, so they get the same sign-in redirect for any id
and nothing is read for them. Signed in, the row must be theirs or it is a 404,
the first open is stamped on it, and they go to the customer or their home. Each
hit writes `Notice link opened` to the log.

`assistant:install-templates` submits what `AssistantNotice::templates()` lists,
which can be two per notice while a new version waits beside the one sending.
It compares the button as well as the body, fails on a category that is not `UTILITY`, and will
not submit a button unless `app.url` is `https`.

The webhook subscription is the step that fails silently. A customer's WABA
subscribes itself during Embedded Signup; **ours never goes through that flow**,
and unsubscribed, Meta delivers nothing at all — no request, no error, nothing
in the log.

### Tenancy

Every job here enters the tenant from its own payload through
`Tenancy::runFor()` — `HandleAssistantCommand`, `DeliverNextStep`,
`TranscribeAssistantAudio` and their `failed()` hooks alike, because marking a
row failed is an UPDATE the policy filters like everything else. The runner restores the tenant it found rather
than clearing it, which is what lets a command dispatch work that runs inline
without pulling the tenant out from under the reply it is about to write. See
[Multi-tenancy](#multi-tenancy--organizations) for why a queue worker that skips
this reads and writes into the wrong organization, silently.

### Attachments

A photo or a document a customer sends is kept — **so it can be found again,
not so it can be read**. Nothing in this path transcribes, describes or
summarises a file, and no model is called anywhere in it. The proposal, the
contract, the price list and the photo of the part are what a salesperson goes
looking for months later, and a timeline saying `[documento]` with the bytes
already gone would be no help.

"Gone" is literal, and it is why none of this can be decided later.
The download does not go through `Http::whatsapp`: the signed URL points at
`lookaside.fbsbx.com`, outside the macro's `baseUrl`. It still carries the
WABA's bearer token, plus an explicit `User-Agent`, since Laravel's client sends
none and the CDN is reported to dislike that.
`DownloadWhatsAppMedia` documents the two clocks: **the signed CDN URL lasts 5
minutes and a webhook's `media_id` stops resolving after 7 days.**

| Type | What happens |
|---|---|
| `image`, `document` | Downloaded by `StoreWhatsAppAttachment` and kept in MediaLibrary |
| `audio` | Downloaded and **transcribed** — its content is conversation, and every analysis reads `Interaction::content` |
| `video`, `sticker`, everything else | Marker only. A sticker carries no business content; a video costs a lot of disk to say very little |

The caption becomes the interaction's `content`, and for a document so does the
file name — that is the string somebody types when they go looking for it, and
`[documento]` is searchable by nothing.

**Imported history downloads nothing.** The metadata is still recorded, so the
timeline says what each message was, but an import is thousands of messages
whose ids are usually already past the seven-day window.

**Two locks against what a stranger can put on our disk.** These files come
from whoever messaged the number, not from the account holder — the asymmetry
that makes this stricter than the avatar upload rule:

1. On the way in, `StoreWhatsAppAttachment` **sniffs the bytes** (`File::mimeType`)
   and matches them against an allowlist. The payload's `mime_type` is whatever
   the sender's phone claimed and is never trusted. SVG and HTML are documents
   with script in them.
2. On the way out, `MediaController` serves `X-Content-Type-Options: nosniff`
   and only ever renders an **image** inline. Everything else downloads: an
   inline response is what turns "we kept your customer's file" into script
   running on the app's own origin.

The file name gets the same treatment — the sender's phone chose it, so only
the basename survives, it is slugged, and the extension comes from the sniffed
type rather than from anything claimed.

No conversions are registered on the collection, deliberately: a thumbnail
means running an image processor over those bytes, and a decompression bomb
costs a worker rather than a pixel. WhatsApp has already recompressed whatever
it delivers.

**Documents are read into plain text** at storage time, by
`ExtractDocumentText` (`app/Actions/Media/`) — a parser, not a model. The text lands in the media row's `custom_properties`, so a document
can be found by what is inside it and not only by its name. Only `pdf`, `doc`,
`docx`, `txt` and `csv` go through it: that action falls back to
`file_get_contents()` for anything it does not recognise, which for a photo or
a spreadsheet means writing raw bytes into a JSON column loaded on every read
of that media.

### Who a timeline row is signed by

`interactions.user_id` is **whose conversation this is, not who wrote the
message** — `RecordWhatsAppEvent` stamps the salesperson who owns the number on
both directions, which is what keeps a timeline readable when several
salespeople share one WABA.

Reading it as authorship put the salesperson's name under words the customer
said. It surfaced on a transcribed voice note, where the customer speaks in the
first person, but it was every inbound message on the screen. So the timeline
picks by direction: inbound is signed by the customer, outbound by the user,
and an interaction with **no** direction at all (a note, a meeting) is the case
where the user really is the author.

---

## Routes / Classes / Methods — Code Flow

### 1. Sign-up — from the handset

```
GET /register
└─ RegisterController@create                     a page, and the "ENTRAR" wa.me link

inbound "ENTRAR" / "ENTRAR <código>"
└─ AdvanceWhatsappOnboarding → CompleteWhatsappOnboarding
   ├─ CreateOrganization->handle()               reserves the id, enters the tenant
   │  (or JoinOrganization->handle(), with a code)
   ├─ User::create()                             name only — no password, no address
   └─ PairSellerNumber->bind()                   the handset is the way in
```

There is no web or team-screen form that creates an account. See
[Sign-up over WhatsApp](#sign-up-over-whatsapp).

### 2. Organization scoping (automatic, all requests)

The middleware runs **before** `SubstituteBindings` (guaranteed by the priority list in `bootstrap/app.php`): route model binding queries tables under RLS, and without `app.organization_id` the policy returns no rows at all — every route with `{number}`, `{member}` etc. would become a 404.

```
Every request (web routes)
└─ SetCurrentOrganization middleware             (app/Http/Middleware/)
   └─ Tenancy::useId($request->user()?->organization_id)
      ├─ DB::statement("SELECT set_config('app.organization_id', ?, false)", [$id])
      └─ app()->instance('currentOrganization', Organization::find($id))
            └─ in this order: under RLS, loading the organization before
               set_config would return null
                  └─ PostgreSQL RLS + BelongsToOrganization global scope
                        → all tenant queries auto-scoped to org
```

### 3. Queued generation + web polling (Quem é o cliente)

The conversation read is a queued job — `AnalyzeConversationHistory`
(`app/Jobs/`) — and the page polls it through
`resources/js/modules/poll-slot.js`.

```
"Reler do zero" (Quem é o cliente) — or a message landing, see 4 below
└─ Controller: create the 'pending' row, dispatch job, return the pending slot
     (ConversationInsightController::store)
│
├─ Job (queued):
│   Tenancy::runFor($organizationId, …) → status 'processing' → *AnalysisService
│   → status 'done', persist result  |  failed(): its own Tenancy::runFor(…)
│   the runner always leaves the tenant, and puts back the one it found
│
└─ Browser: the pending slot's root div carries
     data-ak-poll-slot data-status="pending" data-poll-url="…"
   poll-slot.js polls data-poll-url every 3s while status is
   pending/processing, applies the returned updatableSlots the normal way
   (ajax-slot.js) — the freshly rendered element re-arms polling on its own
   if still pending, no manual restart needed
```

`customers.conversation-insight.show` is the polled GET route — same
authorization as the screen itself, it just re-renders the current slot
instead of mutating anything.

`AnalyzeConversationHistory` is the odd one out: instead of one AI call per
click, `ConversationInsightService` never resends what a previous run already
read — it walks only the interactions the previous insight has not seen, by
arrival (`covered_through_id`, stored inside `content` beside the
`covered_until` date the panel prints; `ConversationInsightService::unread()`),
and for a first run against
a large backlog it chunks the history into several sequential calls within
the same job, each one seeded with the previous chunk's result. The mark
moves only when a walk ends, since chunks go in date order, and an unfinished
walk keeps its place in `content.walk`; arrival rather than date is what lets
Coexistence history that lands late with old timestamps still be read. The read
is purely descriptive — a rolling `summary`, `topics[]` and `tone`, never a next
step — which is what keeps it reusable as an input elsewhere. It lives on its
own table (`conversation_insights`, a status per run), and `Interaction.summary`
is a column nothing writes.

### 4. Automatic conversation-insight refresh

**Two panels on that screen deliberately do not follow this shape.** The
recommendation (`O que fazer agora`) is answered inline on the POST rather than
queued and polled, because its output is eight short fields rather than a
document — and it never computes on render, so opening a customer costs
nothing. See [What to do about a
customer](#7-what-to-do-about-a-customer--the-recommendation).

`AnalyzeConversationHistory` needs no click — "Reler do zero" is a reset, not
the way a read happens. It is queued automatically, debounced, every time a
WhatsApp message lands:

```
Inbound/outbound WhatsApp webhook
└─ RecordWhatsAppEvent::handle()
     tracks every customer touched by a new Interaction in this entry
     └─ AnalyzeConversationHistory::queueFor($customer)
          ├─ an insight already 'pending' for this customer?
          │      → touch() it (bumps updated_at) — pushes the quiet window
          │        forward instead of queuing a second job
          ├─ an insight already 'processing'?
          │      → no-op, whatever just landed is swept into that read
          │        or starts the next cycle once it finishes
          └─ otherwise → create a 'pending' ConversationInsight
                          dispatch(delay: DEBOUNCE_MINUTES = 20)

Job wakes up (handle → maybeRun)
├─ status no longer 'pending'? → already handled, stop
├─ updated_at + 20min still in the future? → self-reschedule to that
│    moment instead of releasing (another message pushed the window)
└─ run(): status → 'processing' → ConversationInsightService (rolling
     summary/topics/tone, chunked, never re-reads covered
     history) → status → 'done' → queueFor() once more, for what
     arrived during the read
```

What decides a read: three new rows, a note somebody logged by hand, or a message
that has waited a day. Only the first two can be noticed as they arrive, so
`assistant:sweep-conversation-reads` runs hourly for the third. It leaves a row in
flight alone, stops after three failed reads in a row, and starts at most 20 reads
per organization per run. It also stops for an organization whose reads have cost
US$ 5 this month (`akop.usage.conversation_sweep_ceiling_usd`); a read started by a
real message is never capped, so what a ceiling costs is the tail of a quiet
conversation, and the panel prints the date its summary reaches. Reaching it mails
`akop.ops_email`, once per organization per month.

A history too long for one job (`WORK_SECONDS`) saves its place after every chunk
and carries on in a new job, so other work gets in between and a retry pays only
for what it had not read.

A 20-minute debounce trades freshness for far fewer AI calls on a chatty
back-and-forth. Where freshness is load-bearing, `Dossier::for()` skips the
window by calling `AnalyzeConversationHistory::runNow($customer)` before it
reads — a fast no-op when nothing changed since the last read.

**That call is the caller's to decline, and most of them do.** It is a no-op
only when nothing changed; when the conversation *has* moved it is a 90-second
model call, run inline, before the dossier returns its first line — and
"the conversation has moved" is precisely when somebody asks about that
customer. Affordable inside a job with a matching timeout, and not affordable
anywhere a person is waiting, so `Dossier::for($customer, refresh: false)` is
what `CustomerAnswerService` and the recommendation panel's button pass.
Declining queues nothing: `RecordWhatsAppEvent` has already queued a re-read
for every new message, and a second dispatch would only `touch()` the row and
push the debounce further out.

**Nothing chains off the end of a read.** A second model call deriving
something from the summary just written would be an inference on an inference,
feeding prompts that already carry the raw messages verbatim.
`ConversationInsightJobTest::test_finishing_a_read_queues_no_further_analysis`
holds the absence, since this runs from the webhook and such a chain would
spend on every chatty customer before anybody saw a screen.

### 5. Dashboard overview (`Visão geral`, `/perfil`)

```
GET /{user}                                      profile.show
└─ ProfileController@show
   └─ DashboardOverviewService::forUser($user)    (app/Services/)
        ├─ stageBuckets()        Lead/Prospect/Active counts + up to 5 customers each
        ├─ recentActivity()      last 5 Interactions across all of the user's customers
        ├─ weeklyAgenda()        AgendaEntry.due_date <= end of this week (overdue included)
        ├─ owedToMe()            "Me devem": open promises, overdue first, undated last
        └─ highlights()          "Destaques das conversas": newest current one per customer and kind, max 6
   └─ <x-profile.whatsapp-setup>                  the WhatsApp setup, see below
        └─ DashboardOverviewService::whatsappHealth()   not_connected | token_expired | silent | connected
   └─ <x-profile.follow-ups>                      "Para decidir hoje", one card per customer gone cold
        └─ FollowUpQueue::for($user)              overdue task · overdue promise · deal past its stage
                                                  · open deal 7 days without a word; cached reading only

POST   /acompanhamento/{customer}/{action}       follow-up.store    AnswerFollowUp (+ follow_up_answers row)
DELETE /acompanhamento/respostas/{answer}        follow-up.destroy  UndoFollowUpAnswer ("Desfazer")
POST   /acompanhamento/{customer}/mensagem       follow-up.message  RecommendationService::for(), throttle:ai-analysis
```

#### Measuring the questions: `akop:follow-up-report`

Every answer to "Para decidir hoje" is a row in `follow_up_answers` — the
question itself is never stored, since it is read live from the record on each
load (see AGENTS.md, "The home asks; it does not act — yet"). On the server:

```bash
php artisan akop:follow-up-report            # the last 30 days
php artisan akop:follow-up-report --days=7
```

It prints, per kind of question (`overdue_task`, `overdue_promise`,
`stale_deal`, `silent_deal`), how many answers were **accepted**, **put off**,
**dismissed** and **undone**. Those are the figures that decide whether a
question may one day become an action AKOP Pro takes by itself: one accepted
nearly every time is a candidate; one dismissed or undone is a question that is
wrong, and acting on it unasked would be wrong more often.

A last column, **Esperar (leitura)**, counts the readings that said "esperar"
or "com o cliente" after somebody paid for them ("Escrever a mensagem" on the
home, "Avaliar" on the customer). They quiet the customer like an answer, but
nobody pressed anything, so they are kept out of the four columns before it.

Read the figures as **what was pressed**, which is all they are. There is no
count of cards shown and left unanswered (that would be a write on every home
load), and "accepted" for "Sim, abrir no WhatsApp" means the chat was opened —
whether the message was then sent is invisible to us by design, since the
seller sends it natively.

**It is a command and not a line in the weekly digest, on purpose.**
`follow_up_answers` is under RLS, and the digest reads across organizations
only through `SECURITY DEFINER` functions — so putting the count there means a
ninth function, one more deliberate hole in the policy, asserted in
`RowLevelSecurityTest`. For a report one person reads, that trade is not worth
it. The command enters each organization in turn with `Tenancy::runFor()`, the
shape `RepriceUsageEvents` already uses, with the list from
`akop_organizations()`. If the figures ever need to arrive unasked, the function
is the way — an aggregate (counts per signal and outcome), never the rows.

`needsFollowUp()` (no logged contact in 7 days, or ever) is not drawn on this
screen; it lives on the service because the assistant's "quem está parado?" and
the morning digest read it.

Every number here is a real, scoped query — no placeholder metric, no static
mockup. There is deliberately no
currency/deal-value figure anywhere: nothing in the schema (`Context`,
`CustomerStage`) tracks a deal value or probability, so counts and staleness
are what the data actually supports, not an invented number.

`whatsappHealth()` reads the same signal `CheckWhatsAppTokens --silent-days`
warns about at the organization level (`SILENT_AFTER_DAYS = 10`), just
scoped to the one number this salesperson uses — see [The Coexistence
connection drops without the token
expiring](#the-coexistence-connection-drops-without-the-token-expiring).

#### "Para decidir hoje" — what it asks

`FollowUpQueue::for($user)` reads four signals, every one a live `SELECT`, over
the seller's own customers (`$user->customers()`, which carries the
colleague-thread scope), leaving out customers `writtenOff()` and the reasons an
answer is still quieting:

| Signal | Rule | Subject | Cold since |
|---|---|---|---|
| `overdue_task` | task, not done, `due_date` before today and within `OVERDUE_HORIZON_DAYS` (30), not a flagged duplicate | entry | due day + 1 |
| `overdue_promise` | the same, kind promise | entry | due day + 1 |
| `stale_deal` | `$user->deals()->open()->pastItsStage()` | deal | stage entry + `stale_after_days` |
| `silent_deal` | an open deal of the seller's, opened over 7 days ago, no interaction with that customer in 7 days | deal | last contact + 7 |

- **The 30-day horizon is about what the card is for.** Without it the oldest
  forgotten task took the top card. The scan writes tasks nobody ticks off, and
  a month-old one is not something to decide today. "Me devem" and the week's
  agenda still list them.
- **One card per customer.** The primary reason is the highest-priority signal
  (enum order: task, promise, stale, silent). Within a signal, the most recently
  cold comes first (`Reason::coldSince`), because that is the most salvageable
  one, not the most abandoned. The card lists every reason, plus whose message
  was last.
- **Bounded.** At most `SHOWN` (6) cards, and at most twice that many customers
  inspected per load. Each inspection is a `RecommendationService::cached()`,
  a handful of indexed reads for its fingerprint.
- **A cached reading that says "esperar" or "com o cliente" moves the customer
  out**, into the line under the cards ("Também olhei, e não é hora: …").

Three answers per signal (`FollowUpSignal::choices()`, checked server side by
`accepts()`):

| Signal | Primary | Secondary | Tertiary |
|---|---|---|---|
| task | reschedule today | reschedule tomorrow | complete |
| promise | open WhatsApp | remind tomorrow | complete |
| stale deal | open WhatsApp | remind in 7 days | mark lost |
| silent deal | open WhatsApp | remind in 3 days | dismiss |

"Open WhatsApp" is a `wa.me` link, opened in a new tab and prefilled with the
cached recommendation's `opening` when it says act on WhatsApp. Clicking it,
including a middle click (`auxclick`, `button === 1`; a right click to copy the
link records nothing), presses a hidden `data-ak-ajax` button that records the
answer, and does not prevent the link. Without a cached reading the card offers
"Escrever a mensagem" (`throttle:ai-analysis`), which is the consent to pay.

#### What an answer does

- **It quiets only what was on the card, and only for whoever answered.** The
  row stores the card's reason keys (`reasons`, `signal:subject_id`). A task
  falling due after a "lembrar em 7 dias" still comes up, and so does a
  colleague's question about the same customer. A row with no `reasons` (none
  are written today) quiets the whole customer.
- **How long:** opening WhatsApp, 3 days; a reminder, until the start of that
  day; dismiss, 14 days; anything that changes the record (complete,
  reschedule, mark lost), not at all, because the record has already changed.
- **It is applied only while the question still holds.** `AnswerFollowUp`
  locks the subject and asks `FollowUpQueue::reasonsFor()` again, in the
  transaction that applies the effect. Without that, "Já fiz" on a task
  completed elsewhere was a no-op that undo would then reverse, and "Não
  fechou" on a deal won in the meantime turned it into lost. If the question no
  longer holds, the answer is `FollowUpQuestionChanged`: a 200 that says "Isso
  já mudou — atualizei a lista" with the queue redrawn, and nothing reported.
  Only the customer's own seller may answer (`FollowUpAnswerPolicy::create`).
- **Undo** (`UndoFollowUpAnswer`; only the person who answered may undo) puts
  back what `undo` holds, **only if the subject's `updated_at` is no later than
  the answer's `created_at` plus one second**. A deal comes back through
  `Deal::returnTo()`. When something changed after the answer, it says so ("Não
  desfiz a alteração…") and the question comes back. The row stays either way,
  stamped `undone_at`.
- **A reading counts as an answer when it says to wait.** When a paid reading,
  from the home's "Escrever a mensagem" or the customer page's "Avaliar", comes
  back `wait` or `their_move`, `RecordWait` writes a `FollowUpAction::Wait`
  under the customer's seller, keyed to the current primary reason. It quiets
  for the reading's `until` through `Moment::parse()`, held between tomorrow
  and 14 days, or 3 days when no day is named. Without it, "esperar" lasted the
  recommendation cache's half hour, and the next "Escrever a mensagem" paid
  again for the same answer. It is never written on a GET, never with no
  reason on the card, and once per quiet stretch. It has no "Desfazer", and the
  report counts it in a column of its own.

The cards are all in the markup. `follow-up-queue.js` only sets `data-state` and
`data-look` and reorders existing nodes, and an answer's response is the slot
re-rendered around the next card, with the undo bar.

#### Destaques — how a highlight gets written

The rules are in AGENTS.md, under "Highlights". This is the mechanism.

- **A fourth answer of the scan's one call.** The prompt section ("What stood
  out", with its `### Highlight fields`) sits before `## Fields`, and the
  colleague variant cuts at `"\n## Fields\n"`. Both halves of that matter: a
  subsection named `### Fields` makes a bare `strpos('## Fields')` cut inside
  it, so a thread's prompt kept half the highlights section, and it did until
  2026-11-05. PHP skips threads as well.
- **The checks before writing** (`PendingRequestService::normalizeHighlights()`):
  - the kind is in the enum;
  - the cited message is in the window, and its author is allowed for the kind
    (`quotableFrom()`);
  - the quote passes `ConversationHighlight::quotes()`;
  - not one of the two retired kinds ("O que quer", "Alçada / restrição",
    `isStandingFact()`);
  - at most `MAX_PER_CONVERSATION` (3) per pass, counted after the checks.
- **A "Prazo" is dated from the day it was said.** `Moment::parse($phrase, $on)`
  takes the message's day as "today". Without it, "até sexta" said in September
  and read in November became next Friday, a current deadline nobody gave. A
  day more than 365 days out is dropped. Tasks still count from today.
- **Writing is `withTrashed()->createOrFirst()` on `(interaction_id, kind)`.**
  The trashed half is what keeps a "Não é isso" from being written again.
  `createOrFirst` because it takes a savepoint: a unique violation caught
  without one aborts the PostgreSQL transaction (25P02) the scan's entries are
  in.
- **Resolution names its evidence.** The prompt lists the current highlights
  as `D1…`, the newest `SHOWN_PER_KIND` (4) of each kind
  (`ConversationHighlight::newestPerKind()`, the same set the page shows, so
  whatever the seller reads is something a later message can resolve). A `resolved` item is `{"highlight": "D2", "message": 9}`,
  accepted only when message 9 is in the window, is not the seller's, and is
  newer than the highlight's own message. It is stored as
  `resolved_by_interaction_id` (`nullOnDelete`: deleting the evidence must not
  delete the highlight). The checks are what keep a wrong `D2` from hiding a
  fact for good, with no trace.
- **What "current" means** (`scopeCurrent()`):
  - not resolved;
  - "Decisão": always;
  - a dated "Prazo": until `DUE_GRACE_DAYS` (7) past its day;
  - everything else: said within the kind's `freshForDays()` (14) of the
    customer's last inbound message, and within `CEILING_DAYS` (90) of today.
    The bound is PHP's clock.
- **Where they show:**
  - the customer page's "Destaques", the newest 4 of each kind, with "Não é
    isso" and "ver no histórico";
  - the home's "Destaques das conversas", the newest current one per customer
    and kind, at most 6, written-off customers left out (and any retired
    standing fact, which would never go stale);
  - one per kind inside each follow-up card;
  - the dossier and the assistant's summary (AGENTS.md).

#### The backfill that ran once

Highlights appear only when the scan reads a conversation, and the scan reads
only what moved. So the stalled customers, the ones the queue is about, would
have stayed empty until they wrote again.
`2026_11_05_114843_backfill_conversation_highlights` dispatched one
`BackfillConversationHighlights` per candidate at the deploy of 2026-11-05. It
dispatched 2 and left none out. If another one is ever needed, keep its shape:

- **A migration that dispatches jobs.** It cannot run twice and leaves no
  command behind. It iterates `akop_organizations()` and selects inside
  `Tenancy::runFor()` with the real scopes, never raw SQL that restates them by
  hand.
- **The jobs are `ShouldQueueAfterCommit`**, because a migration runs in a
  transaction. They are spaced `SPACING_SECONDS` (90) apart, because the
  `default` lane is one process and the assistant's replies queue behind
  whatever is on it. The migration logs what it left out past `CAP` (200) rather
  than throwing, because a migration that throws during the deploy leaves the
  site in maintenance mode.
- **The whole scan prompt, everything but highlights thrown away**, with a
  window of its own: the last 15 messages within 90 days. The live scan's
  window is 7 days and would have read nothing. No watermark moves and no entry
  is written. The job pays nothing for a customer with any highlight row,
  trashed included, or one another worker has claimed (`Cache::add`).

#### The standing-facts backfill, retired

`BackfillStandingFacts` reads and writes nothing: "O que quer" and "Alçada /
restrição" are retired (the spec, "The audit"), and the job stays only because
the migration that started it names it. `ReadingClaim`, the per-customer claim
it shared with the live scan, stays in the scan.

#### Known limits, stated rather than fixed

- A resolved highlight can be traced but not reversed from the screen; only
  "Não é isso" exists. Revisit if resolutions turn out wrong in practice.
- A deal whose `user_id` differs from its customer's `assigned_to` is in nobody's
  queue. Measured on 2026-11-05: no open deal in production is one.
- `silent_deal` counts an interaction of any type as contact, so a call note
  logged by hand silences it.
- Undo's "untouched since" is `updated_at` with one second of slack. Another
  write to the row in that second passes for the answer's own.
- "ver no histórico" never points at a bare `#interaction-{id}`, which is not
  on the page when the message is past the timeline's first page, so the click
  would do nothing. Every such link (highlights, the recommendation, the home)
  names the message
  (`filter[around]`, `Timeline::historyUrl()`), and when it is not among the
  newest page the list becomes a window around it: four newer rows above, eight
  older below, the message marked, "Ver mensagens mais recentes" and
  "Ver mensagens anteriores" opening a page more at each end, "Voltar ao
  histórico recente" to leave. Search and period are ignored while a message is
  named. On the page, `history-link.js` scrolls to the row without leaving.
- The scan's prompt asks four questions with no eval harness. The proxy for
  "highlights diluted the tasks" is the soft-delete rate of `source = auto`
  agenda entries before and after 2026-11-05, per week. The baseline, read on
  2026-11-05, is too small to compare yet: 1 and 2 created in the weeks of
  19/10 and 26/10 with none deleted, and 8 with 2 deleted in the week of 02/11,
  which straddles the change.

### 6. Assistant command (salesperson → AKOP Pro's WhatsApp)

```
POST /whatsapp/webhook                           whatsapp.webhook.receive
└─ ProcessWhatsAppWebhook                        (queued)
   ├─ entry.id is a customer's WABA  → RecordWhatsAppEvent   (opens a Customer)
   └─ entry.id is AKOP Pro's WABA    → RecordAssistantEvent
        ├─ "PAREAR <código>"  → PairSellerNumber::claim()    (fills users.whatsapp_number)
        │                        or TransferSellerNumber::ask() when the number has another account
        ├─ "TRANSFERIR"       → TransferSellerNumber::handle(), only while that question is open
        └─ otherwise          → AssistantMessage(direction: in, status: pending)
                                 ├─ audio → TranscribeAssistantAudio  (queued, 180s)
                                 │           └─ transcript → content, then ↓
                                 └─ HandleAssistantCommand   (queued, own tries/backoff)

HandleAssistantCommand::answer()                 (app/Jobs/)
├─ 1. pairing            → welcome + help menu
├─ 2. "sim" / "não"      → AssistantMessage::lastPendingWriteFor()    (10 min TTL)
├─ 3. "2"                → AssistantMessage::lastPendingChoiceFor()   (10 min TTL)
├─ 4. still no words     → "não consegui entender" / "texto e áudio"
├─ 5. Shortcuts::parse() → Understanding, deterministic: true   no model call
│                          a colon splits the name from what to write
├─ 6. IntentClassifier   → Understanding, deterministic: false  TunedAgent, 20s
├─ 7. lastSubjectFor()   → fills the missing half (30 min TTL), never a write
├─ ResolveCustomer       → exact → contains → first name → similar_text ≥ 72%
│                          every rung folds accents (Unaccented)
│                          0 = "não achei" · 1 = answer · 2+ = numbered list
├─ $seller->can($intent->ability())    view for a read, update for a write
└─ read  → CommandRegistry::for($intent)->handle()      → plain text
   write → CommandRegistry::writer($intent)
            ├─ draft()                    DueDate parses the deadline, in PHP
            ├─ deterministic → commit()   AgendaEntry / Interaction
            └─ otherwise     → preview()  metadata.pending{kind: write, draft}
     └─ SendAssistantReply  → SendWhatsAppMessage (free-form, 24h window open)
                            → AssistantMessage(direction: out)
                               + metadata.last (subject) / .pending / .wrote
```

Both jobs enter the tenant from their own payload through `Tenancy::runFor()`,
and so does `failed()` — marking a row failed is an UPDATE the policy filters
like everything else. Full rules in [WhatsApp assistant](#whatsapp-assistant).

### 7. What to do about a customer — the recommendation

Everything above tells a salesperson *about* a customer. This is the one thing
that lands on an answer, and the design is in the shape of the answer rather
than in the prompt: `App\Enums\RecommendationVerdict` is a closed list of four,
and **two of them mean do nothing**.

| Verdict | Means |
|---|---|
| `act` | reach out now — carries a channel and the actual first line to send |
| `wait` | moving today is the wrong move; `until` says what is being waited on |
| `their_move` | delivered, and the customer owes the next word |
| `not_enough` | the record does not support advice |

`wait` and `not_enough` are not the same answer and are never collapsed: one is
a decision with a reason, the other is the absence of one. That distinction is
the whole feature. A next action produced unconditionally and then *stored*
reads a deal decided in March as a next move in September, with no way to say
that the right thing is to leave somebody alone — which is why the move is
never stored.

#### Three clocks, and only one of them may be stored

The split this replaced was by topic, and it did not work. This one is by how
fast the answer goes out of date:

| | Where it lives | Lifetime |
|---|---|---|
| **Live** — the open deal, its stage, the agenda | the `deals` and `agenda_entries` tables | exact, always |
| **Move** — what to do right now | `RecommendationService`, cached against a fingerprint of the customer's state | dies when a message arrives |
| **Memory** — who this person is, what they want | `conversation_insights` | months |

A document mixing two of them rots at the speed of the faster one while
reading, to whoever opens it, exactly as authoritative as the day it was
written. That is the whole argument for deleting `next_action`,
`recommended_approach` and `watch_outs` rather than keeping them in sync — and
for the open deal being read live rather than described by a model, which is
what made deleting `open_context` safe instead of blinding. The rule for a new
field is in AGENTS.md and is one question: **would this still be true in three
months?**

**A model asked for advice produces advice, so every rule in the prompt is
re-applied in PHP on the way out** (`RecommendationService::interpret()`):

- an `act` with no channel *and* no opening line is **demoted** to `not_enough`,
  keeping its reading — advice that cannot say how to act is the shape of advice
  without the substance, and it reads as more trustworthy than "sem base" while
  being worth less;
- `offer` is **silenced** unless the organization has described what it sells
  (`business_description` / `products_services`). The prompt says not to invent
  a product; this is what makes that true, rather than likely;
- `until` exists only on the two verdicts that are waiting on something, and is
  the phrase somebody actually used — never a resolved date, for every reason
  [`DueDate`](#duedate--php-reads-the-date-never-the-model) gives;
- the evidence is an **id, not a claim**: the model cites a numbered message and
  PHP maps it back to the `Interaction`, the way `PendingRequestService` does,
  so the panel links into the timeline and the reason can be opened instead of
  believed. Out of range is dropped, never clamped.

**Every message reaches the prompt once, numbered, with its author.**
`Dossier::context()` prints one chronological list — the newest general
messages, each open deal's newest, and the caller's tail (10 here, 12 for a
question), deduplicated — with `cliente` / `vendedor` / `registro` and the deal's
title on each line, and hands back the messages it numbered
(`CustomerContext`), so a citation maps through the list the model read. Until
2026-11-06 the dossier listed messages with no author and each caller appended
its own numbered copy of the newest ones: the model read them twice, once not
knowing who spoke. The list is bounded in characters (`MESSAGE_BUDGET_CHARS`),
the oldest going first and the newest ten never, and says when it was cut.
`CustomerContextTest` holds all of it.

**A customer with no interactions and no open context never reaches the model.**
That is the emptiest prompt one can be handed and the one it answers most
confidently; PHP answers it instead, for free.

**Nothing stores a recommendation.** It is a function of the customer's state,
so it is cached against a fingerprint of that state — `max(interactions.id)`,
the agenda's `max(updated_at)` and count, and the customer's own `updated_at`.
A new message or a touched task changes the key, which misses, which recomputes;
that is the entire invalidation strategy, and it is why a stale answer cannot
outlive the facts under it. The organization id is in the key because the cache
is not tenant-scoped the way the database is: RLS stops a query, never a
`Cache::get`.

Two surfaces, one engine:

| | |
|---|---|
| `Marcos` — just the name | `NextStepCommand`, through the classifier. The default answer on this channel. |
| `passo do Marcos` / "o que eu faço com o Marcos" | the same command, reached by shortcut or by phrasing |
| The `O que fazer agora` panel, first on the customer screen | `CustomerRecommendationController::store` + `View\Components\Customers\Recommendation` |

All three open with the agenda, verbatim, and put the advice under it: a
commitment somebody made beats a recommendation a model made.

**A bare customer name is this.** "marcos" on its own means "what do I do about
the Marcos", and it is the shortest thing on the channel that works.

People reach for a document and not for the answer — in production the briefing
was asked for about 22 times against the next step's 5 — and a pointer to a
second answer beside the wrong one is not a fix, so the shortest message gets
the answer itself. (Row counts double those figures — an
exchange writes an inbound and an outbound row carrying the same intent, and a
two-phase reply writes a third, so `group by intent` over `assistant_messages`
overstates everything. Filter on `direction = 'in'` to count requests.)

**The classifier reads the bare name, never `Shortcuts`.** Answering it in the
shortcut table would be free and would be wrong: that class parses grammar, and
"a short message with no command in it" is not a grammar — it is a guess that a
message *names a record*, which `ResolveCustomer` would carry as far as its 72%
similarity rung. So `valeu`, `obrigado`, `tudo bem`, `ok`, `blz` and their
neighbours sit in `Shortcuts::whole()[Help]`, taking the shapes
most easily mistaken for a name out of the model's reach, and the model decides
the rest. `AssistantShortcutTest` fakes the classifier answering with a *name*
— which is what the misread looks like — and asserts Help came back anyway.

**Whether anybody types a bare name is unmeasured, and was dropped as a
question on 2026-11-05.** Read that day, production held 14 inbound assistant
messages since 2026-09-07 from two people, and none was a `next_step` or a
`briefing`: nobody had asked the assistant about a customer at all. The question
to ask first is whether the assistant is used. When it is, read it with the
owner's own `user_id` set apart, since the owner tested every deploy here:

```sql
SELECT user_id, intent, count(*) AS total,
       count(*) FILTER (WHERE intent = 'next_step' AND content !~* 'passo'
         AND array_length(regexp_split_to_array(btrim(content), '\s+'), 1) <= 2) AS bare_name
FROM assistant_messages
WHERE direction = 'in' AND created_at >= '2026-09-07'
GROUP BY 1, 2 ORDER BY 1, 3 DESC;
```

A rise in `next_step` is the result only if `briefing` falls with it. If bare
names stay near zero after real use, the affordance is undiscoverable rather
than unwanted: the menu line is the only place it is advertised.

`ok`, `blz` and `beleza` are in two tables at once, there and in
`HandleAssistantCommand::CONFIRMATIONS`. They confirm a draft only
because the pending-write check runs before anything reaches `Shortcuts`; that
order is load-bearing and says so in both docblocks.

**The answer arrives in two messages.** A cold read is the dossier — up to 90
seconds when the conversation summary has to be brought up to date — plus the
recommendation's own 45, against `HandleAssistantCommand::$timeout = 60` with
somebody watching the chat. So the reply is a promise and `DeliverNextStep`
keeps it, at `$timeout = 220` (under `retry_after` 300 and the `default`
lane's `stopwaitsecs` 260). A miss is the *common* case rather than the edge one: the cache
key fingerprints the customer's state, so the message that prompted somebody to
ask has already invalidated it.

That job carries the offer as well as the text. An offer is not a sentence —
it is a `pending` draft parked on the outbound message, which a later "sim" is
read against — so `Draft::toOffer()` was lifted out of `HandleAssistantCommand`
to be reachable from a job. Without it the reply asks a question nothing can
answer: the salesperson says yes, `lastPendingWriteFor()` finds nothing, and
the yes falls through to the help menu with nothing raised anywhere.

**Asking twice reads once.** `Cache::flexible()` takes no lock on a cold miss —
it calls the callback immediately, so both askers compute. Nothing stores a
recommendation, so there is no `pending` row to serve as the lock, and
`RecommendationService::claim()` is a marker of its own (`Cache::add`, five minutes, keyed off the same fingerprint so it
dies when the state moves).

#### The last step is a link, never a Send button

An `act` verdict ends with a line to send, and copying it, finding the thread
and pasting is the step nobody takes. Both surfaces carry a `wa.me` deep link with the opening as prefilled text —
`Customer::whatsappUrl()`, rendered by the panel and by
`NextStepCommand::sendLink()`.

**It opens the salesperson's own WhatsApp and sends nothing**, and that is the
whole design rather than a limitation of it. AKOP Pro deliberately does not write
to customers ([Replying to a customer from inside AKOP Pro is not the
plan](#replying-to-a-customer-from-inside-akop-pro-is-not-the-plan)), and from
**2026-10-01** the difference is money: a free-form reply through the Cloud API
is billed as a Service Message, while the same words typed in the native app stay
free and come back through `smb_message_echoes` regardless. A deep link buys the
tap and pays nothing — a Send button would buy the same tap and convert every
follow-up in the product into a per-message cost.

Three conditions, and the second is the one that looks optional:

- **The reading chose WhatsApp.** A chat link under advice to telephone moves the
  conversation to a channel nobody picked, which is worse than no link.
- **The customer has a `whatsapp_number`.** Ordinary to be missing — somebody
  typed into the screen and never messaged has no chat to open. The quoted line
  stands on its own.
- **On the screen it is an `<a target="_blank">`.** Replacing the current page
  would take the salesperson off the customer they are reading.

Nothing is recorded when it is tapped, and nothing can be: the product hands out
a URL. What says the message went out is the echo, like every other message
typed on that phone.

#### The anchor line — the one line no model wrote

Every surface that says anything about a customer opens with where they stand,
read straight out of `deals` by `App\Support\Customers\OpenDeals`:

```
*Marcos Aurélio Pinto*
_Migração ERP Totvs · Proposta_
```

"⏳ Esperar — depois do comitê de sexta" is a complete sentence and a useless
one to somebody carrying forty accounts: which committee, about what? On a
screen the deal is in a panel further down; on a phone there is no further
down. No model, no cache, nothing stored — it is the only thing said about a
customer that cannot be out of date.

Two things it gets right that the obvious version does not:

- **The value is omitted unless `Deal::hasStatedValue()`.** On an *open* deal
  `value_cents` is almost always `DealValueSource::Extracted` — a figure a
  model read out of a message, as likely to be the competitor's price as ours,
  which is why `DashboardOverviewService` already refuses to sum it. The
  pipeline list can afford to print `R$ 45k?` and invite a correction; a line
  read in a glance on the way into a call cannot. This is invisible in
  development: `AnalystDemoSeeder` prices everything as `Informed`.
- **It counts rather than picks.** `Customer::soleOpenDeal()` is `limit(2)` and
  returns null for both "none" and "more than one" — right for a prompt that
  wants one deal or nothing, unable to say "three". The customer screen's old
  stage pill used `latestOpenDeal`, so it named one deal out of however many
  with nothing saying which.

The panel reads `RecommendationService::cached()` on render and **never
computes** — a customer screen is opened dozens of times a day, often just to
check a phone number, and a panel that spent a model call each time would be a
tax on looking at anything. The button is the consent, and it is a **POST**:
a GET that costs money is one any other page can fire from the browser of
whoever is signed in. It authorizes `sell`, not `update`: it writes nothing,
and a colleague thread is nobody to sell to.

Answered inline rather than queued and polled, because the output is eight short
fields rather than a document — and it passes `refresh: false` so it stays that
way. `Dossier::for()` defaults to bringing the conversation summary up to date
first, which is a second model call *ahead* of this one and only when the
conversation actually moved, which is exactly when somebody presses this
button. Two chained calls is a browser request that can outlast the browser.

Metered as `UsageFeature::Recommendation`; provider and model in
`services.recommendation.*`.

#### The advice can be put on the agenda with a yes

An `act` carries a `task` — the same advice as one line for the agenda — and
the reply ends with *"quer que eu anote … ? responda sim"*. It is null on every
other verdict, dropped in PHP as well as in the prompt: a task written down
under "esperar" is the contradiction the verdicts exist to prevent, in the one
place that outlives the reply that qualified it.

**None of the write path is new.** `NextStepCommand` implements `OffersAWrite`,
whose whole content is one method returning a `Draft` — and the draft is built
by `CreateTaskCommand` itself, so the title ceiling and the date parser are the
ones a typed `tarefa do Marcos: …` goes through ("Enviar a proposta revisada
sexta" lands on Friday). The yes is the ordinary yes, answered by
`answeredPendingWrite()` with the customer re-resolved and the policy
re-checked; `desfazer` takes it back like anything else. The alternative was a
reply that asks and a second intent to catch the answer — a second write path,
reachable only from here, with its own idea of what a yes means.

The offer is withheld from anybody who could not accept it: confirming needs
`update` and reaching the reply needed only `view`. `CustomerPolicy` answers
both the same way today, so the check changes nothing yet — it is there because
this command must not be the thing that assumes they stay equal.

#### The verdict is not deterministic, and the cache is what steadies it

Run twice against the same record, a borderline case can move — a thread we
answered a week ago can come back `their_move` on one run and `act` on the
next. The guards hold the dangerous direction (a thin record cannot produce advice)
but nothing makes a judgement call repeatable. What does, in practice, is the
fingerprint cache: the same customer gets the same answer until something about
them actually changes, so a salesperson is not told two different things about
the same silence on the same afternoon.

On injection: the dossier and the messages are written by customers, and an
instruction hidden in one can make the answer **wrong**. It cannot make it
**leak** — there are no tools and no retrieval, the text is chosen by PHP one
customer at a time, and the answer is shown only to somebody who could already
read every line of it. `RecommendationServiceTest` pins that only the customer
asked about reaches the prompt.

### 10. Asking about a customer in your own words

`pergunta` is the intent with no fixed shape: "o que a Ana achou do preço?",
"ele chegou a falar de prazo?". `App\Services\Customers\CustomerAnswerService`
answers it out of the same `Dossier` everything else reads.

**It never recommends anything, and that is the design rather than a
limitation.** A message asking what to *do* — however it is phrased, including
"vale a pena insistir?", "o que eu ofereço?", "como eu abordo o Marcos?" —
is classified as `next_step` and answered by `RecommendationService`. Two
components deciding whether to chase somebody is two components that will
eventually disagree about the same customer on the same afternoon, and the
salesperson has no way to tell which to believe. The instructions say it from
both directions: the classifier's tie-break sends "what to do" to `next_step`,
and the answering prompt is told it does not recommend.

`found` is the second half of the answer and is printed **above** it: a caveat
read after two sentences of prose arrives once the prose has been believed, and
a sentence invented about a customer is one somebody repeats back *to* that
customer. A model that omits the field is read as not-found — it did not assert
that it found anything. An **empty** answer is neither: that is a failed call,
and reporting it as "isso não está registrado" would be a claim about the
record made on the strength of a model returning nothing.

**This is the one read that needs the words that were typed**, so it does not
go through `CommandRegistry::for()` — `asking()` is a third door beside
`writer()`, and the question travels as `Understanding::$payload`, the same
field a write's text travels in and under the same rule: the seller's own
sentence, never a string anything is searched by. It rides on the numbered-list
offer too, so choosing between two people called Marcos does not lose what was
asked.

The question is placed **last in the prompt, behind a rule**, after the whole
record. Everything above it is a transcript of what other people said; that
line is the only part addressed to the model.

**Nothing is cached**, deliberately unlike the recommendation. That one answers
the same question all day; this one is asked a different question each time, so
a cache keyed on the typed words would hit almost never while making a stale
answer possible.

### 11. The agenda answers the day it was asked about

`agenda` is not one fixed window: with only the week, "o que eu tenho amanhã?"
would come back with next Sunday in it. It carries a `payload` like a write
does: **only the time expression, copied verbatim**, and
`App\Support\Assistant\Horizon` resolves it in PHP.

No model resolves a day here, for the three reasons
[`DueDate`](#duedate--php-reads-the-date-never-the-model) already gives, and the
day vocabulary *is* `DueDate`'s — one table of Brazilian date phrases or two
that drift until the same words mean different days on two screens. Only the
week phrases are read first, because `DueDate` answers "semana que vem" with
next Monday: right for a deadline, wrong for a question about a week. Everything
else comes free — "depois de amanhã", "fim do mês", "dia 20", "15/09".

Two properties hold it up:

- **The fallback is the week.** A phrase nothing recognises answers the week,
  the window every one of these questions gets when it names no date.
- **The heading always states the window** — `Amanhã — 10/09 (qui)`, `Sua
  semana`. That is the only thing that makes a misread visible: a wrong window
  otherwise arrives as a shorter list, which reads as a light day. The label
  names the day rather than echoing the typed word for the same reason
  `DueDate::describe()` prints the weekday — somebody who typed "quinta"
  meaning *next* Thursday learns nothing from the word "Quinta" coming back.

The entries still come from `DashboardOverviewService`, which the dashboard
reads too; `weeklyAgenda()` is that method over a week-shaped horizon. The
window rules stay on the model (`scopeOnTheDayOf` / `scopeInTheWeekOf`), because
"an unfinished task carries past its day and an event does not" is a fact about
what those two things are, not about who is asking — so "o que eu tenho amanhã"
correctly still shows yesterday's unfinished proposal.

**A known edge, accepted rather than fixed:** a bare weekday means the *next*
one, so "tenho algo na quinta?" asked on a Thursday answers the following
Thursday. That is `DueDate`'s rule, and forking the vocabulary to special-case
the agenda would cost more than the ambiguity does.

The reply also says what did not fit (`…e mais 2`). A capped list with nothing
saying it was capped reads as a light week.

Two things only a real model shows here, since a fake answers whatever the
test puts in its mouth:

- **A pronoun is not a missing customer.** Told that a question "requires a
  customer", the model reads that as "requires a name in the message" and
  sends every "ele chegou a falar de prazo?" to the help menu. So the rule says
  the name need not be there — PHP fills it from the carried subject, exactly as it
  does for "e o telefone?".
- The four should-I phrasings above all route to `next_step`, and "como funciona
  o AKOP Pro?" lands on `ajuda` rather than being swallowed.

---

## Architecture

### Layout

What a visitor can reach is the sign-in pages (`<x-layouts.auth>`), a link
somebody sent them, and three legal documents (`<x-layouts.legal>`):
`/privacy-policy`, `/terms-of-use` and `/data-deletion`. Those three paths are
registered in Meta's console for App Review, so they do not change
(`PublicPagesTest`), and `<x-legal-links>` puts them in the footer of both
layouts. The "Última atualização" on each is written by hand and changes with
its text. There is no marketing site here: `/` sends a visitor to sign in and
somebody signed in to their own home.

All authenticated pages use `<x-layouts.layout>`. The layout automatically provides:

- **`#app-header`** — a permanently transparent `fixed` bar pinned to the top of the viewport; nothing in it ever moves or reacts to scroll (Basecamp-style, not a header that condenses). One grid holds the Menu trigger (`#menu-toggle-button`) on the left, the brand mark (`#brand-mark`) in the middle and the account on the right, plus their popovers (native `popover` elements — see "One menu" under the front-end modules) and the background color (wash) picker, persisted to `localStorage`. Menu and the brand mark both open the menu popover. A notifications bell used to sit beside the account, opening three hardcoded notifications about customers nobody had ("Aklimar abriu sua proposta pela 2ª vez") on every account; it was removed rather than left as a mock, and comes back when something real fills it.
- **The breadcrumb row** (`<div data-navbar-row>`) — a fixed 60px band of its own directly under the header, in the same column as the page. It's always rendered, so every page starts at the same line; only the `Módulo › Registro` trail inside it is conditional on the page passing `:breadcrumbs` (an optional `<x-slot:actions>` renders on the right — a popover from there belongs in `#app-header`, since the row's wrapper clips).
- **`[data-page-scroll]`** — the only thing that scrolls. The window never does (`overflow-hidden` on body), so the scrollbar runs beside the content alone, from the row down. Anything that listens for scroll listens here (`section-nav.js`), and `sticky` or `scroll-mt-*` inside a page measures from the bottom of the row, not from the viewport. It and the row's wrapper both carry `[scrollbar-gutter:stable]`: the column is centered inside this container, and without the same reservation on the row, the 3px scrollbar left the row 1.5px to the right of the content under it.

  This replaced a brand mark that glided from the header down into the row as the page scrolled, while the row slid up under the header (`header.js`'s `initScrollDock()`, with Menu painted beneath the row). Keyboard scrolling (PageDown, Space) needs focus inside the content first, and a phone browser does not hide its address bar for an inner scroller — the two known costs of the change.
- **`#alert-modal`** — global alert dialog (singleton `Modal`), the `<x-alert-modal>` component; the auth layout renders it too, since every AJAX error is reported through it
- **`#main-modal`** — global AJAX-content dialog (singleton `Modal`), used for content that does not need a page of its own — e.g. `profile.edit`'s account-settings form, opened from the header's account popover
- **`#toast-container`** — toast notifications (singleton `Toast`)
- **`#side-panel`** — generic slide-in panel, content loaded via AJAX or drawn open by the server (the layout's `panel` slot) — e.g. a customer (`customers.panel`), the only place a customer is shown
- **`#customer-palette`** — the customer list as a command palette (search, letters, a preview of the highlighted row), opened by the menu's "Clientes" and ⌘K from any screen; `/customers` renders the same palette as its page

The signed-in user's own avatar shows up three times across the header/popovers (`App\View\Components\Layouts\HeaderAvatar`, one `SLOT_*` per spot). Changing the photo from the account modal returns all three as `updatableSlots` instead of the `reload: 1` it used to send — a page reload would otherwise snap the open modal shut mid-edit.

The organization's own name/logo (`App\View\Components\Profile\OrgBrand`, centered at the top of the dashboard) follows the same `updatableSlots` idea: an admin hovers it to reveal an upload/"mudar para texto" control, and `OrganizationController::update()` returns `OrgBrand::slot()` instead of `reload` — a toast, not a full reload, for something this small. A palette-based (indexed) transparent PNG used to turn solid black on upload — `App\Actions\Media\NormalizePngTransparency` works around a `spatie/image` GD-driver bug by flattening the source to true color before MediaLibrary ever resizes it; see the [Media](#media-spatie-medialibrary) section.

### Request lifecycle

Every request goes through `bootstrap/app.php`, which registers all custom exception renderers (`ValidationException`, `NotFoundHttpException`, `InvalidSignatureException`, etc.). Both JSON (`wantsJson()`) and HTML responses are handled there — no try/catch in controllers.

Four middleware are appended to the `web` group there, in this order:

| Middleware | Why |
|---|---|
| `SetCurrentOrganization` | resolves the tenant; also `prependToPriorityList`ed **before** `SubstituteBindings`, or every bound route under RLS would 404 |
| `PreventJsonResponseCaching` | filter/search URLs serve HTML or JSON from the same address; without it, Back can render raw JSON |
| `AuthenticateWebSession` | drops sessions holding a stale password hash — what makes a password change log out the other browsers |
| `SetSecurityHeaders` | the content security policy, no framing, and the referrer policy |

**No view carries JavaScript.** The policy runs script from the Vite build and
from Meta's SDK (the window that renews a Coexistence line) and nowhere else, so
an inline `<script>` or an `onclick=` does nothing in the browser;
`SecurityHeadersTest` refuses one. A page that needs its own script gets a Vite
entry (`resources/js/kit.js`). Inline styles are allowed. **A new outside origin
— a font, an image host, an SDK — has to be added to the middleware**, and until
it is the only symptom is a line in the browser's console. The referrer policy is
there because some URLs are credentials (signed links, reset tokens) and the
pages import third-party fonts.

`SetSecurityHeaders` cannot reach a response the Kernel renders after an exception
unwinds past it. That is a smaller set than it sounds — exceptions raised inside
the routing pipeline are converted there and still flow back through the
middleware, so a 403 from a policy and a 422 from a FormRequest keep the headers.
What escapes is `AuthenticationException`, and so the guest redirect; the
`Exceptions::respond()` hook stamps those.

### AJAX Pattern

Controllers return JSON automatically when the request includes `Accept: application/json`. The `ajax-post.js` module drives this via `[data-ak-ajax]` attributes on buttons — intercepting both **clicks** and **form submit** (Enter key), preventing native submission in both cases.

**Trigger a form submission:**

```html
<button
    data-ak-ajax="form-id"
    data-ak-action="{{ route('users.store') }}">
    Salvar
</button>

<form id="form-id">
    @csrf
    <!-- fields — Enter key works automatically, no onsubmit needed -->
</form>
```

**Expected JSON response shape:**

```json
{
    "message": "Salvo com sucesso!",
    "title": "Sucesso",
    "type": "success",
    "updatableSlots": [],
    "redirect": "/url",
    "goToURL": "/url",
    "modalIdToClose": "modal-id",
    "closeSidePanel": true,
    "inlineValue": "5520999998888",
    "reload": 1
}
```

All fields are optional. `Toast`, `Modal` and `SidePanel` are global singletons available in all Blade views — no import needed in JS.

`message` and `title` are **text**, rendered with `textContent` — see
[Toast](#toast). `inlineValue` is read only by `<x-forms.inline-edit>`: what the
server actually stored, when that is not what was typed (a WhatsApp number typed
as `+55 (20) 99999-8888` is stored as digits). Omit it whenever the value
round-trips unchanged, and the editor keeps what the person typed.

The controller declares **intent**, never the side effect that produces it. To close the side panel
after saving, return `'closeSidePanel' => true` — never JS that simulates a click on the overlay
(`document.getElementById('side-panel-overlay')?.click()`), which couples the controller to a layout
ID and breaks silently if the Blade changes. There is no `js` field in the contract: the server
response is **not** executed as code on the client, and must not become so again.

---

## Updatable Slots

The core mechanism for partial page updates without full reloads.

### How it works

1. User triggers an AJAX action
2. Controller returns JSON with `updatableSlots`
3. `ajax-slot.js` finds each element by ID and replaces it with the new HTML
4. `initAllModules()` re-binds all event listeners on the new content

```
User action → [data-ak-ajax] → ajax-post.js → POST with Accept: application/json
     → Controller → JSON { updatableSlots } → ajax-slot.js → replaces DOM → initAllModules()
```

### A slot has to contain everything derived from what it shows

The controls that *change* a slot belong inside it whenever their own values are
computed from the state the slot is showing. Left outside, they keep the values
of the first render while the region under them moves on.

The agenda is the example. With the week label and the ‹ › arrows in the page
around the board:

- the label goes on naming the week the page opened on, whatever is on screen
  underneath it;
- each arrow still carries the neighbour of *that* week — so the second click
  re-requests the week already displayed, and the page appears frozen while the
  network tab shows a run of perfectly good 200s.

Nothing errors, because nothing is wrong: the slot updates exactly as asked.
The answer is not a second slot for the label — label, arrows and board are one
thing that moves together, so they are one slot.
`CalendarTest::test_the_slot_carries_the_navigation_for_the_week_it_shows`
asserts the response's own content names the right week and carries the right
neighbours.

### The Component owns the slot ID

The ID appears in two places — the `id=` attribute of the element and the JSON the controller
returns — and they have to match. When they drift apart, `ajax-slot.js` looks up an element that
isn't there and the region silently stops updating: no error, no exception, nothing in the log.

So the ID is declared **once**, as a `SLOT_ID` constant on the Component, and injected into the
view. Never type the literal ID into Blade.

```php
// app/View/Components/Users/Index.php

use App\View\Components\Concerns\Renderable;

class Index extends Component
{
    use Renderable;

    public const SLOT_ID = 'users-index-slot';

    public function __construct()
    {
        // fresh DB query — respects current request filters/search
        $this->users = User::filter()->search()->paginate(40);
    }

    public function render()
    {
        return view('components.users.index', ['slotId' => static::SLOT_ID]);
    }

    public static function slot(): array
    {
        return (new static)->toSlot();
    }
}
```

```blade
{{-- resources/views/components/users/index.blade.php --}}
<div id="{{ $slotId }}">
    @foreach ($users as $user)
        <!-- user row -->
    @endforeach
</div>
```

Because the partial depends on `$slotId`, it can only be rendered **through its Component** —
never via `@include`. That is already the project-wide rule (prefer `<x-...>` over `@include`).

**The `Renderable` trait** (`app/View/Components/Concerns/Renderable.php`):

```php
trait Renderable
{
    public function toSlot(?string $id = null): array
    {
        return [
            'id'      => $id ?? static::SLOT_ID,
            'content' => $this->resolveView()->with($this->data())->render(),
        ];
    }
}
```

A Component that forgets `SLOT_ID` fails loudly with `Undefined constant` on its first render.
`tests/Feature/UpdatableSlotTest.php` covers every slot Component: it asserts the rendered HTML
carries the declared `SLOT_ID` and that `toSlot()` returns that same ID. Add new slot Components to
its `componentProvider()`.

### Controller usage

```php
// Returns the full page on browser requests, JSON on AJAX
public function index(Request $request)
{
    if ($request->wantsJson()) {
        return response()->json([
            'updatableSlots' => [Users\Index::slot()],
        ]);
    }

    return view('users.index');
}

// After a mutation, refresh multiple slots at once
public function update(UserRequest $request, User $user)
{
    $user->update($request->validated());

    return response()->json([
        'message'        => 'Alterações salvas.',
        'updatableSlots' => [
            Users\Index::slot(),
            Users\HeaderWidget::slot(),
        ],
    ]);
}
```

### Multiple DOM targets from one render

If the same HTML needs to replace two elements (e.g., a widget that appears in both the header and a sidebar), pipe-separate the IDs — the only case where `toSlot()` takes an argument:

```php
public static function slot(): array
{
    return (new static)->toSlot(static::SLOT_ID.'|sidebar-widget-slot');
}
```

---

## Side Panel

A single generic panel (`#side-panel`) lives in the layout. Content is **always fetched via AJAX** on open and **cleared on close** — restoring the loading placeholder (3 bouncing dots).

**Open from any view:**
```html
{{-- With overlay (default) --}}
<button data-ak-panel-open data-ak-panel-url="{{ route('minha.rota.panel') }}">Abrir</button>

{{-- Without overlay --}}
<button data-ak-panel-open data-ak-panel-url="{{ route('minha.rota.panel') }}" data-ak-panel-overlay="false">Abrir</button>
```

**Close from inside injected content:**
```html
<button data-ak-panel-close>Fechar</button>
```
The overlay (when visible) also closes the panel on click.

The `side-panel.js` listener is registered at module level — `init()` is a no-op, making repeated `initAllModules()` calls safe.

**Endpoint must return:**
```json
{ "content": "<html string>" }
```

```php
return response()->json([
    'content' => view('module.panels.my-panel', $data)->render(),
]);
```

After injection, `initAllModules()` is called automatically so nested JS modules work.

---

## Modals

Two modal shells live in the layout — both are global singletons via `window.Modal`.

**Alert (blocking message):**
```js
Modal.loadAlert({ title: 'Atenção', content: 'Mensagem', type: 'warning' })
// types: success | warning | error | info
```

**AJAX content modal:**
```js
Modal.loadFromURLAndOpen('main-modal', '/url')
// Endpoint returns: { "content": "<html>" }
```

Buttons with `data-close` inside any `<dialog>` close it automatically (delegation in `modal.js`).

There is no `timerToClose`, and an alert never closes itself. **An
auto-closing alert is a toast** — that is what `Toast.open` is for.

---

## Toast

```js
Toast.show('Salvo com sucesso.')             // success by default
Toast.show('Atenção.', 'warning')
Toast.open({ title: 'Título', content: 'Mensagem', type: 'error' })
```

There is no `Toast.loadAlert`: an alert is `Modal.loadAlert`, and one copy is
all that is kept in step.

### It is a second navbar, not a card in the corner

A stack of cards pinned top-right would put every confirmation in the one
place nobody is looking: away from the thing that just changed, over whatever
content happens to be underneath. So the toast is a bar docked directly under
the navbar, spanning the same column the page content lives in,
carrying the tone of what it is saying — so "salvo" is read as green before a
word of it is.

`sticky top-0` and not `fixed`: it lives inside the page's scroll container,
whose top edge is the bottom of the breadcrumb row, so the bar docks below the
row without having to know how wide the container is. `-mx-card` cancels
`main`'s own padding to reach its edges, and the inner `px-card` puts the text
back in line with the content underneath. `components/toast-bar.blade.php` is one
component for both layouts that post; the sign-in pages have no navbar to
dock under, so they pass `variant="standalone"` and get the same bar pinned to
the top of the viewport.

**The tones are written in the Blade, and that is load-bearing.** Tailwind keeps
a utility only if it can see the class in a scanned file, so `'bg-' + tone +
'-soft'` built in `toast.js` would be purged and every toast would render
colourless — no error, nothing in the console, a green suite.
`data-tone-success="bg-good-soft border-good-line text-good-ink"` and its three
siblings live on the template; the JS only reads the attribute. `ToastBarTest`
asserts all four are there.

The text colors are their own tokens (`--color-good-ink` and friends). The plain
`--color-good` is calibrated as an icon and border color on white and lands near
3:1 over its own soft tint — fine for a check mark, not for a sentence.

### `title` and `content` are text, never markup

Both `toast.js` and `modal.js` write these with `textContent`. They are
assembled server-side out of user data (`$member->name.' entrou na equipe.'`),
so a client parsing them as markup makes somebody's own name an injection point
on the app's own origin.

Never work around it by sending HTML in either field. Content that really *is*
markup goes through `Modal.loadFromURLAndOpen` or the side panel, where it is a
rendered Blade view — the same reasoning as "the server's response is not
executed as code on the client".

---

## JavaScript Module System

All JS features are modules registered in `window.globalModules` in `app.js`. Every module exports an idempotent `init()` function.

```js
// Re-initialize everything (called automatically after slot updates)
window.initAllModules()

// Re-initialize only specific modules (preferred after partial updates)
window.initListOfModules(['toggle', 'smartSelect'])
```

**Only what runs.** `resources/js/modules/` is what the app runs — every file
there is imported by `app.js` or by another module, and `FrontendContractTest`
refuses one that is not. There is no library of behaviour kept for later: a
module that no screen uses is deleted, and git keeps it if it is ever wanted.

A library kept beside the live modules drifts the way any such list does: into
unimported files, second copies of a live module, code built on a package that
is not installed, and an editor imported on every page that no screen renders.

**Registered modules** (`globalModules`, re-initialized after a slot update):
`toggle`, `formSubmit`, `sidePanel`, `formControls`, `header`,
`smartSelect`, `avatar`, `inlineEdit`, `whatsappSignup`, `pollSlot`,
`executeFilters`, `sectionNav`, `autoSubmit`, `copyText`,
`whatsappLogin`, `companyPicker`, `stepProgress`, `mask`. `app.js` also imports
`modal.js` and `toast.js` (singletons on `window`) and `ajax-post.js`; `ajax.js`,
`ajax-slot.js`, `inline-message.js` and `string-helpers.js` are imported by
other modules.

**Event delegation pattern:** modules that react to user events (`toggle`, `sidePanel`, `ajax-post`, etc.) register a single listener on `document` at module load time. `init()` is a no-op on these — it exists only to satisfy the `globalModules` interface. Modules that need per-element initialization (`smartSelect`, `companyPicker`, etc.) use a `WeakSet` to avoid re-running on slot updates.

**One menu.** Every menu in the app is a native `popover` — `x-forms.dropdown`
for anything anchored to a button, and the header's two panels, which are
`popover` elements opened by `popovertarget`. The browser opens and closes them,
keeps one open at a time and sets `aria-expanded`; `header.js` only places a
dropdown under its trigger and closes it when a row is picked. The header used
to run on a private open/close script (`data-ak-pop`) that the mobile "Nesta
página" borrowed; a new menu is `x-forms.dropdown`, never a third copy.

### `data-ak-*` attribute convention

All JS hooks use the `data-ak-*` prefix. Internal component slots (`data-spinner`, `data-label`, `data-content`, etc.) are exempt — they're private to their component. `FrontendContractTest` refuses a hook in a view that no module reads.

| Attribute | Module | Notes |
|---|---|---|
| `data-ak-ajax="form-id"` | `ajax-post.js` | Triggers AJAX form submission on click |
| `data-ak-action="url"` | `ajax-post.js` | POST destination URL |
| `data-ak-toggle="element-id"` | `toggle.js` | ID of element to show or hide, on click |
| `data-ak-toggle-classes="cls1 cls2"` | `toggle.js` | Classes to toggle on target (`hidden`, in practice) |
| `data-ak-panel-open` | `side-panel.js` | Opens `#side-panel` |
| `data-ak-panel-url="url"` | `side-panel.js` | URL to fetch content from (used with open) |
| `data-ak-panel-close` | `side-panel.js` | Closes `#side-panel` and clears content |
| `data-ak-panel-overlay="false"` | `side-panel.js` | Opens the panel without an overlay |
| `data-ak-modal-open="modal-id"` (+ `data-ak-modal-url`) | `modal.js` | Opens `#main-modal` (or another `<dialog>` id) and fills it through `Modal.loadFromURLAndOpen` — the same naming as the side panel pair above, for a `<dialog>`. Both load through `ajax.js`'s `loadContent()` and fail the same way: the server's message in the alert, or the login page when the session is gone |
| `data-ak-inline-edit` (+ `data-placeholder`, `data-empty`, `data-mode`) | `inline-edit.js` | Root of `<x-forms.inline-edit>`. The current value lives in the display span's `data-value`, never in its text — an empty field shows `data-placeholder`, and reading *that* back would put the placeholder into the input. Saving goes through the normal `data-ak-ajax` flow; the display is swapped from `inlineValue` or from what was typed |
| `data-ak-poll-slot` (+ `data-status`, `data-poll-url`) | `poll-slot.js` | Marks an updatable slot as backed by an async job. While `data-status` is `pending`/`processing` it polls `data-poll-url` every 3s and applies the returned `updatableSlots` the normal way; the re-rendered element re-arms on its own. A failed answer is retried, not taken as the end |
| `data-ak-auto-submit` | `auto-submit.js` | Submits the enclosing form as soon as the control changes — a lone switch, the avatar, the organization logo. A file input with nothing picked is skipped |
| `data-ak-copy-text="text"` | `copy-text.js` | Copies to the clipboard and flashes "Copiado!" on the button's label |
| `data-ak-section-nav` | `section-nav.js` | "Nesta página" — scroll-spy over the `[data-section-title]` hooks `<x-section-title>` emits, and the `animate-section-flash` that confirms where a click landed |
| `data-ak-wa-signup="{json}"` / `-start` / `data-ak-wa-history-choices` | `whatsapp-signup.js` | Embedded Signup: config blob, the Conectar button (server-enabled, never by JS alone) and the LGPD history radios |
| `data-ak-filters='{"formId":"…"}'` | `execute-filters.js` | JSON config for filter execution |
| `data-ak-avatar` | `avatar.js` | Root of the avatar picker — emitted by `<x-forms.avatar>`. Opening the picker from the circle is a native `<label>`; the module covers the preview (`FileReader`), the "Trocar" button and removal. State in `data-has-image`, styled through `group-data-[…]/av:`. Pure delegation |
| `data-ak-dropdown` | `header.js` | Panel of `<x-forms.dropdown>` — placed under its trigger, closed when a row is picked |
| `data-ak-smart-select` (+ `data-multiple`) | `smart-select.js` | Select with search — single and multiple in the same module, emitted by `<x-forms.smart-select>`. State in the DOM (`aria-selected`), pure delegation |
| `data-ak-company-picker` | `company-picker.js` | The customer's company picker: a search answered by the server, for the reason AGENTS.md gives |
| `data-ak-stepper` | `form-controls.js` | Numeric field with − / + |
| `data-ak-tag-toggle` | `form-controls.js` | Selectable chips |
| `data-ak-dropzone` | `form-controls.js` | Drag-and-drop area of `<x-forms.file>` |
| `data-ak-segmented` | — | State of `<x-forms.segmented>` (CSS only, no module) |
| `data-ak-mask="phone"` | `mask.js` | Input mask, no package behind it: `phone` (20) 99999-8888, `whatsapp` +55 (20) 99999-8888 (keeps the country code the webhook matches on; never cuts a longer foreign number), `cpf`, `cnpj` (alphanumeric, as Receita Federal issues since 2026), `document` (CPF or CNPJ), `cep`, `date`, `time` (text fields only — a native `type="date"`/`"time"` keeps its picker), `money`; any other value with `9` (digit) or `A` (letter or digit) is a pattern. `x-forms.inline-edit` takes it as `mask`, and shows the stored value through it. The server strips punctuation where it matters, so a mask only shapes the screen |


### Never use `@json()` as an HTML attribute value

Most `data-ak-*` attributes above take a JSON config blob. Never build that blob with `@json(...)` inside single-quoted attribute syntax, and never use `:attr="json_encode(...)"` as a "fix" for it — both are broken, just on opposite tag types:

- `<x-forms.select data-ak-filters='@json($value)'>` — Laravel's `ComponentTagCompiler` treats static (non-`:`-prefixed) attribute values on `<x-...>` component tags as opaque strings and never runs the directive compiler over them. The literal text `@json($value)` ships to the browser, `JSON.parse()` throws, and the dependent JS module (filters, search, tabs, chips, avatar upload, etc.) silently does nothing. There is no visible error — you only catch it by inspecting the rendered HTML.
- `<div data-ak-chips=":data-ak-chips="json_encode($config)"">` — the mirror-image bug: `:`-prefixed binding syntax only compiles inside `<x-...>` component tags. On a plain HTML tag it's left as literal text.

The only form that's safe on both `<div>`/`<button>` and `<x-...>` tags is a normal Blade echo inside a double-quoted attribute:

```blade
{{-- ✅ correct everywhere --}}
<div data-ak-chips="{{ json_encode($config) }}">
<x-forms.select data-ak-filters="{{ json_encode($filterBind) }}">
```

### Button loading state

Buttons triggered by `data-ak-ajax` must use `data-spinner` and `data-label` internally:

`<x-forms.button>` already emits both — never write the `<button>` tag by hand:

```blade
<x-forms.button type="button" data-ak-ajax="my-form" data-ak-action="/url">
    Salvar
</x-forms.button>
```

---

## Blade Components

Custom form components live in `resources/views/components/forms/`. Use them instead of raw HTML inputs:

```blade
<x-forms.input name="name" label="Nome" />
<x-forms.textarea name="bio" label="Bio" />
<x-forms.select name="stage" :options="$options" />
<x-forms.smart-select name="user_id" :options="$options" />   {{-- + multiple --}}
<x-forms.button variant="primary">Salvar</x-forms.button>     {{-- primary|ghost|icon|danger --}}
<x-forms.label for="name">Nome</x-forms.label>
<x-forms.hint>Texto de apoio</x-forms.hint>
<x-forms.field>...</x-forms.field>
<x-forms.input-group>...</x-forms.input-group>
<x-forms.file name="avatar" />
<x-forms.checkbox name="active" label="Ativo" />
<x-forms.radio-group name="type" :options="$options" />
<x-forms.radio name="type" value="admin" label="Admin" />
<x-forms.switch name="active" />
<x-forms.segmented name="view" :options="$options" />
<x-forms.tag-toggle name="tags" :options="$options" />
<x-forms.stepper name="quantidade" />
<x-forms.avatar name="avatar" :src="$user->avatarUrl()" :initials="$user->initials()" />
<x-forms.inline-edit :value="$customer->phone" form-id="phone-form" :action="route('…')" />
```

Two components live outside `forms/`, because they are not inputs:

```blade
<x-avatar :src="$user->avatarUrl()" :initials="$user->initials()" class="h-7 w-7" />
<x-section-title>Contato</x-section-title>
```

`<x-section-title>` is **the** heading of a section on a content-heavy page —
never hand-written classes. It carries the marker-pen underline and the
`[data-section-title]` hook the scroll-spy looks for, and the two have to agree:
copied by hand, one of them eventually drifts, and a heading that simply never
flashes is invisible as a bug.

Icons use Heroicons:

```blade
<x-heroicon-o-home class="w-5 h-5" />  {{-- outline --}}
<x-heroicon-s-home class="w-5 h-5" />  {{-- solid --}}
```

### Seeing them: `/components`

`resources/views/reference/kit.blade.php` (route `reference.kit`) renders every
component above with the app's real tokens — it is the showcase, and it is built
out of the actual components, so it cannot drift into describing a version of
them that no longer exists. Add a section to it when you add a component.

Not to be confused with `reference/customers` and `reference/components`: those
two are the **preserved original mockups**, static HTML with Lucide icons and
their own isolated CSS. They deliberately do not follow the design system (and
`DesignTokensTest` skips that directory for exactly this reason).

---

## Media (Spatie MediaLibrary)

`User` and `Organization` both have an avatar, through the same concern,
`App\Models\Concerns\HasAvatar`: an `avatar` collection (`singleFile()`) and a
`thumb` conversion (120×120, `nonQueued`). The concern already brings
`InteractsWithMedia` along — the model only needs `use HasAvatar` +
`implements HasMedia`.

```php
$user->avatarUrl()   // URL of the media.show route, or null when there is no image
$user->initials()    // what shows up instead when it is null
User::withAvatar()   // eager loads the media relation
```

The conversion is `nonQueued()` on purpose: it is the only image that appears
immediately after the upload, and queueing it would show the old photo until the
worker ran. It is 120×120 from at most 2 MB, which fits in the request.

`avatarUrl()` returns `null` when there is no photo, rather than an external
service URL: a generated-avatar service such as `ui-avatars.com` would receive
every user's name on each render. Whoever renders uses `<x-avatar>`, which
falls back to the initials on its own.

When giving media to another model, check the existing collections and
conversions before registering new ones.

### Media is tenant data: private disk, RLS and a single door

Three invariants hold this up. Breaking any of them exposes one customer's file
to another, and none of them raises a visible error when broken.

**1. The disk is private — but not necessarily local.**
`config/media-library.php`'s `disk_name` is `env('MEDIA_DISK', 'media')`. It
falls back to the local `media` disk (`storage/app/media`) for development, and
**production sets `MEDIA_DISK=s3`** — S3-compatible storage
(`config/filesystems.php`'s `s3` disk, its `root` being the app's own top-level
folder). Both are equally private: neither
has a `url`, neither has a link in `public/`, and `media.show` below is the only
door out of either.

The package default is the `public` disk — that is, `storage/app/public` served
raw through `public/storage`, at a `{media_id}/{file_name}` path, sequential and
guessable. Never point a collection there. And never assume the disk in front of
you is a filesystem path: see the third writing rule below.

**2. `media.organization_id` is mandatory and under RLS.** The column does not
exist in Spatie's stub; it is `NOT NULL`, from a migration of our own,
`add_organization_id_to_media_table` — the published copy of the stub stays
untouched, for the reason explained in [Package table
migrations](#package-table-migrations). `media` is in the
`enable_row_level_security` list. The column is stamped by `App\Models\Media` —
the configured `media_model`, which extends the package's only to bring in
`BelongsToOrganization`. That is why the column is not nullable: a row without an
organization matches no policy (`NULL` never matches) and silently becomes an
orphan file, invisible even to whoever uploaded it.

**3. The only way out is `media.show`.** `GET /midia/{media}/{conversion?}`, under
`auth`, calls `MediaPolicy::view` and only then serves the file. It accepts only
an **already-generated** conversion — the name comes from the URL, and passing it
along unchecked would leave part of the file path in the caller's hands. The
response goes with `Cache-Control: private, max-age=31536000, immutable`:
`singleFile()` replaces the whole row when the file is replaced, and with it the
id that composes the URL, so each URL points forever at the same bytes.

In practice RLS blocks before the policy does: route model binding does not find
another tenant's row and the request dies as a 404. `MediaPolicy` exists so the
rule stays written down if one day the model reaches the route by another path.

`AvatarTest` covers all three: that the row is born with the right organization,
that nothing is written to the `public` disk, that another tenant gets a 404, that
without a tenant the row does not show up even with `withoutGlobalScopes()`, and
that SVG is refused on upload.

### Three writing rules

- **Never call `Media::getPath()`.** It works on a local disk and does not fail
  loudly on `s3`: `Illuminate\Filesystem\FilesystemAdapter::path()` runs the
  path prefixer against the disk's `root` config regardless of driver, so on
  `s3` it silently returns a string like `akop-pro/1/file.pdf` — the bucket root
  plus the relative path, not anywhere `file_get_contents()` or
  `PdfParser::parseFile()` can open. Every local test and dev run passes, because
  `MEDIA_DISK` is the local `media` disk everywhere except production — which is
  exactly where it breaks. Read the
  bytes instead, which works on either driver:

  ```php
  $bytes = Storage::disk($media->disk)->get($media->getPathRelativeToRoot());
  ```

  `Smalot\PdfParser\Parser` takes those bytes directly through `parseContent()`.
  A reader that needs a real file on disk — PhpWord's `IOFactory::load()`, which
  opens `.docx` with `ZipArchive` — has to materialize a temp file from them
  rather than be handed `getPath()`.
- **Upload validation always with an explicit `mimes`** (`png,jpg,jpeg,webp`).
  `image` on its own has accepted SVG in some Laravel versions — and SVG is a
  document with script: served back on the app's own origin, it becomes XSS.
- **`avatarUrl()` reads the `media` relation.** In a list that is N+1, and strict
  mode does not catch it: `Model::preventLazyLoading()` only arms the guard when
  the query hydrates more than one row (see [Strict mode](AGENTS.md#strict-mode-does-not-catch-every-unloaded-relationship-access)).
  Use the `withAvatar()` scope in lists and `loadMissing('media')` where the model
  comes from binding, from the guard or from the tenant.

### PNG avatars keep their transparency

Two independent fixes, both needed:

- **`App\Actions\Media\NormalizePngTransparency`**, run inside `SyncAvatar`
  before `addMedia()`. `spatie/image`'s GD driver (v3.9.4, the only driver
  available here — no Imagick) has a bug: `GdDriver::modify()` reads the
  transparent color's RGBA off the **new, blank** canvas instead of the
  source image, so resizing a palette-based (indexed) transparent PNG turns
  the transparent area solid black. A truecolor (32-bit RGBA) PNG is
  unaffected — only the indexed/GIF-style case hits the bad branch.
  Converting the palette to true color before MediaLibrary ever touches the
  file (`imagepalettetotruecolor()` + `imagesavealpha()`) sidesteps the bug
  entirely.
- **`keepOriginalImageFormat()`** on the `thumb` conversion
  (`HasAvatar::registerMediaConversions()`). Without it every conversion
  defaults to `.jpg` regardless of the source format, and JPEG has no alpha
  channel to lose the transparency into.

### Package table migrations

`create_media_table` is a copy of the stub MediaLibrary publishes, and stays
byte-for-byte identical to it. Anything we add to that table lives in a
migration of our own right after it — `organization_id` is in
`add_organization_id_to_media_table`.

The reason is not the risk of being overwritten: `composer update` only touches
`vendor/`, and `database/migrations/` is application code — nobody deletes the
published copy from under us. The reason is keeping the boundary visible between
what the package defined and what we added. When Spatie changes their schema,
the path is to republish the stub and diff it against a copy that is still
identical to the previous version — a readable diff, instead of digging through
which lines were ours.

This is not an exception to anything. Incremental migrations (`add_*_to_*_table`)
are the normal flow; consolidating a field into the `create` migration is a
deliberate one-off cleanup done while there is no production, not a rule that
applies on its own to a new field.

### `$fillable` on the media model

`App\Models\Media` does not define `$fillable`, against the project's general
rule. MediaLibrary itself fills the row, with a set of attributes that is an
internal detail of the package and changes between versions; no request reaches it
through `fill()`, the path is always `addMedia()`.

---

## Usage metering and the support console

`usage_events` is one row per billable act — an AI call, or an outbound WhatsApp
message — under RLS like any other tenant table. It answers one question:
**what does each organization cost, and how much does it use?**

There is **no backfill**. Usage is an event, not a state that can be recomputed
from the rows that survive: the day the migration runs is the day the history
starts, and every day it is not running is a day that cannot be recovered.

### Two meters, one table, and one channel between them

Both halves are listeners rather than instrumentation, so a feature added later
is counted without anybody remembering to count it:

| Listener | Hears | Covers |
|---|---|---|
| `RecordAiUsage` | `laravel/ai`'s `AgentPrompted`, `TranscriptionGenerated` | conversation insight, pending requests, the recommendation, customer answers, the assistant's intent classifier, audio transcription |
| `RecordWhatsAppUsage` | `WhatsAppMessageSent` | the assistant's replies and notices, and messages sent to a customer |

What neither event knows is *why* the call was made, and that is what a
per-feature report is about. It travels through `Measured::as(UsageFeature::X,
fn () => …)`, scoped with a `finally` for exactly the reason `Tenancy::forget()`
exists — a value left behind on a long-lived worker would bill the next job's
calls to the previous job's feature.

Because both halves read that same context, **each listener has to refuse the
other's work**: `UsageFeature::whatsappCategory()` is null for an AI feature and
`RecordAiUsage` discards any feature whose `kind()` is not `AiCall`. Without it,
a conversation read still in scope when a notice goes out would label the
notice an AI call — and, since a model call is AKOP's money and a customer
message is the
organization's, move a cost onto the wrong bill.

`WhatsAppMessageSent` is fired **after** the failure check in both send actions.
A refused send costs nothing, and counting it would report spend that never
happened.

### `payer` — the column that keeps two people's money apart

AKOP Pro pays the model providers, and pays Meta for everything the assistant
sends from its own number. An organization pays Meta for what leaves through
their own WABA. The console shows both figures side by side and never adds them:
a single total mixing them is nobody's invoice.

That is enforced by the shape of the read, not by discipline —
`akop_usage_totals` returns one row per organization, payer, feature and
currency, and has no total column at all, so summing them is something a caller
would have to go out of its way to do.

### What is *not* measured

Only what left through AKOP Pro. Under [Coexistence](#whatsapp-cloud-api) most
of a salesperson's traffic is typed in the native WhatsApp Business app: it
never touches the Cloud API's send endpoint, Meta does not bill it, and it
reaches us only as an `smb_message_echoes` mirror. Counting it would invent a
cost nobody pays. "Consumo da organização" therefore means *what AKOP Pro sent
on their behalf*, and the console says so on the screen.

### Money: micro-units, in the row's own currency, frozen at write time

`cost_micros` is an integer count of millionths of the currency in the row's
`currency` column: dollars for the model providers, reais for Meta. Integer
because money is never a float; micros because the cheapest call in the app —
the assistant's intent classifier, which runs on every single message — costs
about 1,500 of them, and in cents it would round to zero and the whole channel
would look free.

**Two currencies, no exchange rate anywhere.** Anthropic and OpenAI charge in
USD; Meta has invoiced a Brazilian WABA in BRL since 2026-07-01. A conversion
would put a number nobody chose into every report and restate history whenever
it moved, so each figure is shown in the currency it was charged in and a payer
that has both (AKOP: models in dollars, the assistant's messages in reais) shows
both on one line. `Money::sumByCurrency()` adds within a currency and never
across, which is the same rule as `payer` one level down. Rows written before
the column existed are USD — the default — because that is what they are.

It is **frozen at write time and stamped with a `price_version`**, never
recomputed on read. Prices move, and a report that recalculated history against
today's table would silently restate last month every time a provider changed a
number — with no way to tell a usage change from a price change.

`cost_micros` NULL is deliberate and is **not** zero: it means the model or
category has no entry in the price table, so the tokens are recorded and the
cost is unknown. `SUM()` skips it rather than quietly reporting a free call, and
the console prints the count of unpriced rows next to the total that excludes
them.

An unpriced model carries real money: three voice notes with no transcription
price are enough to put a week's AI total several percent low. Audio
transcription is priced, and how its unit is settled is under the tables below.
A row written while its model had no price stays NULL for good — cost is frozen
at write time — and `units` keeps its token counts, which is what a backfill
would need if one were ever worth doing.

### Every model call is a `TunedAgent`, and effort is on the wire

Six features call Claude, and all six build `App\Ai\TunedAgent` — an
`AnonymousAgent` that also implements `HasProviderOptions`. `laravel/ai` 1.2 has
no effort option, so `providerOptions()` puts `output_config.effort` in the
request body, only for `Lab::Anthropic` and only when `services.X.effort` is
set. The three Haiku 5.5 features run at `low`; the three Sonnet 5.5 ones send
nothing and get the model's default, `high`. Moved on 2026-11-06, with no eval
beforehand by the owner's decision: Haiku 4.5 ran with no thinking at all, so
5.5 at `low` was not a step down.

Three things hold it, each failing silently if undone:

- **The effort is read off the HTTP request** (`ModelEffortTest`). A faked agent
  never builds a request, and a lost provider option would leave every answer
  arriving — at `medium`, billed as output.
- **Nothing under `app/` builds a bare `AnonymousAgent`** (`ModelCallContractTest`).
  `laravel/ai` keys a fake by the agent's exact class, and the suite fakes
  `TunedAgent`: a call built from anything else escapes the fake and spends the
  developer's own key to pass or fail by chance.
- **`.env.example` names every `*_AI_*` variable with its config default**
  (same test). The owner reads the deployed `.env` to know which model each
  feature runs on, so every line is written out even where it equals the
  default; the test keeps the two copies in the repository from drifting.

Haiku 5.5's price row carries `max_prompt_tokens => 100_000`: above that the
card is five times dearer, and `AiPricing` records the call as unpriced rather
than at the wrong price. Refusals have no fallback (`laravel/ai` does not send
the beta header): a refused call fails exactly as a failed call does, so a
queued one lands in `failed_jobs` and the scan's refusals show in the weekly
digest as answers that could not be read.

### The price tables, and the one date they cannot be trusted to remember

Both live in `config/akop.php`, written in dollars so they can be diffed by eye
against a published table rather than reverse-engineered:

| Table | Source | Verified |
|---|---|---|
| `usage.ai_prices` (Claude) | <https://platform.claude.com/docs/en/about-claude/pricing> | 2026-08-14 |
| `usage.ai_prices` (`gpt-4o-transcribe`) | <https://developers.openai.com/api/docs/models/gpt-4o-transcribe> | 2026-08-21 |
| `usage.whatsapp_prices` (BRL) | owner, 2026-10-23 — the rate card itself was not consulted: <https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing> | 2026-10-23 |

Two providers in one table because transcription cannot use Claude — no Claude
model accepts audio — and a second table for a single row would be a second
place to forget.

**Its unit was settled by arithmetic, not by a page.** OpenAI lists
`gpt-4o-transcribe` at $2.50 / $10.00 per million under "Audio tokens", plus
"$0.006 / minute" as an estimate. Priced at those rates, three real events from
production come to $0.0037, $0.0065 and $0.0010 — which converted back through
the per-minute estimate imply 37, 65 and 10 seconds of audio, ordinary WhatsApp
voice notes. Text tokens would have implied absurd durations. The two methods
agreeing is what makes the unit safe to commit to: whichever way OpenAI actually
bills, the figure is the same. `UsagePricesTest::test_transcription_is_priced_by_audio_token`
pins one of those events *and* the per-minute cross-check, so a rate edited to
something the estimate no longer corroborates fails there.

Meta bills per delivered message since 2025-07-01 (conversation-based pricing is
gone), at a rate set by the recipient's country and the message category. Only
Brazil's rates are listed, because every recipient is Brazilian.

**The Brazilian figure is in reais, and so is its table.** The rate is
**R$ 0.035 per message sent after the first 1,000 of the month**, for the two
categories that are billed — utility and service, which Meta prices alike.
Marketing has no entry, so a marketing send would land *unpriced* and show up as
such instead of carrying a dollar figure in a reais table; nothing sends one
today.

**The 1,000 is a count, and it has to be kept per number.** Whether message 1,001
costs anything depends on how many came before it, so the cost cannot be a pure
function of the message. `App\Support\Usage\ServiceAllowance` keeps one row per
business phone number per month in `whatsapp_service_counters` — an atomic
`INSERT … ON CONFLICT … RETURNING`, so two sends in the same instant cannot both
read 999 — and the listener writes the usage row and bumps the counter in one
transaction, so a row that fails to write takes its count back with it. A
redelivered message id is skipped before it reaches the counter.

Three things about that are easy to undo by accident:

- **The table is outside RLS.** AKOP Pro's assistant answers every organization
  from a single number, so its allowance is shared. A `COUNT(*)` over
  `usage_events` would see only the reader's own organization and grant each one a
  fresh 1,000. It holds a number id, a month and a count, and no tenant data.
- **Only service messages draw on it.** Whether utility templates share the same
  1,000 is not known; counting them as always charged overstates rather than
  under-reports, the safe direction for a meter.
- **The sign-up conversation's replies do not draw on it** — they are metered
  separately in `whatsapp_onboardings.replies_sent` because they have no
  organization. At soft-launch volume that does not matter; at volume it leans
  towards under-reporting AKOP's own bill.

**A date needs a mechanism rather than a memory.**
`WhatsAppPricing::SERVICE_MESSAGES_BILLED_FROM` is the day Meta bills a
free-form reply inside the 24h window, and
`UsagePricesTest::test_the_service_price_stops_being_zero_once_meta_starts_charging`
refuses a zero `service` price past it, naming the number to write. A comment
would not catch it: the failure mode is every assistant reply and every
customer message priced at zero, which reads exactly like a quiet month. Every
row carries the `usage.version` it was priced under; the current one,
`2026-10-23`, prices WhatsApp in BRL.

The same file's test also asserts that **every model the app is configured to
call has a price** — changing `RECOMMENDATION_AI_MODEL` in the environment is a
one-line change that would otherwise make a whole feature stop appearing in the
totals.

### The console reads across tenants through a function, never around RLS

`/superadmin` asks the one question RLS is built to refuse. A plain query there
returns the support agent's own organization, and returns it *without
complaining* — the failure looks like a customer base of one.

So it goes through the same door the WhatsApp webhook already uses to resolve a
WABA: `SECURITY DEFINER` functions created by the owning DB user in a migration.
There are two, and they are deliberately as thin as the four resolvers beside
them:

| Function | Returns |
|---|---|
| `akop_organizations()` | the tenant directory — id, name, created_at |
| `akop_usage_totals(from, to)` | `usage_events` grouped by organization, payer and feature |

Everything the report *does* with those rows — splitting the two payers,
totalling each, ordering by spend, naming a feature in Portuguese, counting
members — is in `App\Services\SupportConsoleService`, in PHP. **SQL aggregates,
PHP interprets**, and the reason that line sits exactly there is not taste:

- SQL has no tests, no types, and no way to be read beside the screen it feeds;
- and **a migration is write-once** in this project. A report shaped inside one
  means every future change to a column is a new migration with a
  `CREATE OR REPLACE` — a schema change to move a heading.

Three consequences worth stating, because each is a thing that would otherwise
be quietly wrong:

- **A function is opened only where a policy actually blocks the read.** The
  members-per-organization count uses ordinary Eloquent with
  `withoutGlobalScopes()`, because [`users` is deliberately outside
  RLS](#multi-tenancy--organizations) — turning off the PHP scope really is
  enough *there*, and nowhere else in the app.
- **Aggregates only** — counts, sums, an organization's name. No customer, no
  salesperson, no message, no token. Support seeing a *record* still means
  entering that organization, where the ordinary policies apply to them as to
  anybody else. A reporting screen is not a reason to hand out a master key.
- **No route model binding on the organization.** Binding runs under RLS and
  would resolve only the reader's own organization, answering 404 for every
  other one. The route takes a bare `{organizationId}`.

**An organization with no usage is still a row.** The directory is the outer
loop and the totals are looked up against it, never the reverse: a customer who
stopped using the product is the single most useful thing this screen can show,
and building the list from `usage_events` would make them vanish exactly when
they matter most.

### Support mode: seeing and editing a customer's data

The console is numbers. Seeing a *record* means entering the organization, and
the shape of that is the whole design.

```
POST /superadmin/organizacoes/{id}/entrar        the agent's own password, again
└─ SupportSession::start()                       visit_id stamped here
   └─ audit: enter                               ← every line below shares that id
        │
        ▼
   the customer's own screens, read-only         GuardSupportSession, on the web
   ├─ a refused act        → audit: refused         group, checked every request
   └─ POST suporte/edicao  → audit: allow_writes    (a separate act, a separate line)
        │
        ▼
   a mutating request      → audit: request — the route and the *keys*
                             submitted, never the values, and signed by the
                             agent: nobody is signed in as the salesperson
        │
        ├─ DELETE /superadmin/suporte  → audit: exit
        └─ 30 min, fixed               → the visit simply stops being active
                                          ("Encerrada pelo prazo" on the screen)
        │
        ▼
GET /superadmin/registro                         events grouped into visits
        │
        ▼
superadmin:prune-audit-log (daily, 03:30)        forgets whole visits whose last
                                                 event is older than 24 months
```

**The agent stays themselves.** Support mode is not impersonation: nobody is
signed in as a customer's salesperson. What changes is which organization the
request is for, so a task opened while helping carries the support agent's own
id and reads, correctly, as having been opened by AKOP Pro. The alternative
would forge the customer's history — and their history is the product.

Policies ask one question, `User::actsFor($organizationId)`, which is true for
your own organization or for one you have **entered**. Reach comes from the
visit and never from the role: a superadmin who has entered nothing has exactly
the access of anybody else, which is why there is still no `Gate::before`
anywhere in this app.

Four fuses, each checked on every request rather than at the door:

| | |
|---|---|
| **Password** | confirmed per entry, not per session — deliberately not Laravel's `password.confirm`, whose three-hour window would let a second organization be entered without asking |
| **Time-box** | 30 minutes, fixed. Activity does not extend it: a visit that can be kept open by working in it is not time-boxed |
| **The gate** | re-read every request, so `akop:superadmin --revoke` ends a visit already in flight |
| **Read-only** | until writing is unlocked, which is a separate act and a separate line in the log |

`GuardSupportSession` sits on the `web` group and not on routes — a rule listed
per controller is a rule the next controller does not have. It also refuses,
*throughout* a visit and with writing already unlocked: connecting WhatsApp
(Embedded Signup would bind whatever Meta account the agent's own browser is
signed into), setting anybody's password (the oldest invariant in this codebase
is that only its owner ever does), and creating or removing members. Resending an
invitation stays allowed — it is the commonest real support request there is.

**`superadmin_audit_log` is outside RLS**, because it is AKOP Pro's record and
not the tenant's: a log the entered organization could filter would disappear
exactly when it is needed. It records entering, unlocking, leaving, every
mutating request, and every refusal — a refusal being the more interesting half
of an audit trail. Foreign keys are `nullOnDelete` and duplicated as plain text,
so the trail survives the deletion of the person or the organization it
describes.

It stores the **keys** of what was submitted and never the values. The table is
unfiltered and read by AKOP staff; values would copy a customer's data — and, on
the wrong route, a password — out of the tenant that owns it. The keys say what
was touched; the record itself, in the organization where it belongs, says what
it became.

`/superadmin/registro` reads it, **grouped into visits rather than as a list of
events**. Events are the right thing to *store* — each is a fact with a
timestamp — but nobody reads a support record event by event: the question is
always who was inside, for how long, and what they touched.

That grouping is why a visit carries a `visit_id` instead of being inferred from
the actor and the clock. The inference breaks exactly where it matters — two
agents inside one organization at the same time interleave, and the log stops
being able to say who made which change — and it breaks again on a quieter case:
entering a second organization without leaving the first, which is allowed
because it re-confirms the password, and which would otherwise produce one visit
block whose organization changes halfway down.

Two details the screen makes visible rather than smoothing over:

- **Visits are paginated, not events.** Half a visit across a page boundary is a
  worse answer than none — the header says who and when, the body says what they
  touched, and split apart neither half means anything.
- **"Encerrada pelo prazo"** is not missing data. It means nobody pressed
  "Sair", so what ended the visit was the time-box: somebody closed the tab and
  left a live session on a possibly shared machine for up to half an hour. Worth
  seeing as its own fact.

`OrganizationUsage` — the value object one row becomes — has no `total()`
method. AKOP's cost and the organization's consumption are separate readonly
properties, so adding them is something a caller has to write out by hand. The
invariant that is actually *enforced* is on the screen (`assertDontSee`); the
missing method is a guardrail on top of it.

### The record has an end

The audit log is append-only, and nothing ever removed a row from it: it grew
for as long as AKOP Pro had customers. Slowly — a handful of lines per visit and
one per write, never per read — which is exactly why it had to be decided on
purpose rather than when it started to hurt.

```bash
php artisan superadmin:prune-audit-log            # daily at 03:30, routes/console.php
php artisan superadmin:prune-audit-log --pretend  # says the cutoff, deletes nothing
php artisan superadmin:prune-audit-log --months=36
```

```
config akop.audit_retention_months        24   how long a visit is kept
config akop.audit_retention_floor_months   6   the command refuses below this
```

Neither is an env var, for the same reason the price tables are not: how long
AKOP Pro keeps its own record of entering a customer's data is a fact about the
company, not a knob per environment. Staging forgetting sooner than production
would make a rehearsal of the purge prove nothing.

Four things carry it:

- **The unit is the visit, not the row.** The cutoff is applied to each visit's
  *last* event (`max(created_at)` grouped by `visit_id`), never to each row's
  own. A visit straddling the boundary would lose its `enter` line, and `Visit`
  reads the actor, the organization and the start from `events->first()` — so
  what remains does not read as a partial visit, it reads as a *different* one,
  by whoever acted next. It is the same reason `SupportAuditService` paginates
  visits and not events.
- **The floor guards the number above it.** A `2` typed where `24` was meant is
  the one failure here with no symptom afterwards: the command succeeds, reports
  a large number cheerfully, and leaves a record that reads like a quiet
  quarter. There is nothing to notice and nothing to restore, so the command
  refuses to run below the floor instead of obeying. Six months is the Marco
  Civil da Internet (art. 15) minimum for application access logs — the nearest
  thing to a legal floor this record has.
- **The screen states the window.** `/superadmin/registro` prints the retention
  and the cutoff date, because `summary()` counts what is *left*: after a purge
  the totals shrink with nothing to explain why, and a forgotten period becomes
  indistinguishable from one nobody visited.
- **Daily, not monthly.** Run once a month, a visit outlives the stated
  retention by up to thirty days and the date printed on the screen stops being
  true for most of the month. 03:30 because this is the one scheduled thing here
  that deletes: nobody is inside a support visit at that hour.

Two implementation notes that look like omissions and are not:

- **No `Tenancy::useId()` in the command**, though it runs from the scheduler
  with no request. `superadmin_audit_log` is outside RLS, so there is no policy
  to satisfy — here the "anything running outside a request must enter the
  tenant" rule does not apply, and setting a tenant would be wrong rather than
  missing.
- **Not `Prunable` / `model:prune`.** That trait deletes in chunks keyed by the
  primary key, and the criterion here is not a property of a row: a line is kept
  or forgotten according to when the *visit* it belongs to ended. The floor
  guard has nowhere to live in that flow either, and `model:prune` would report
  rows where the only number worth reading is visits.

The deletion itself is logged (`Log::info('Support audit log pruned', …)`): the
rows are gone, so that line is the only remaining evidence that they were
removed by policy rather than by somebody with a psql prompt.

---

## Route conventions

- Always name routes with `->name()`
- The profile routes (`Route::get('{user}', ...)`, with `whereNumber`) are the
  last ones in `web.php` on purpose: any new first-level route has to come
  **before** them, otherwise the segment falls into the user binding

---

## Planned improvements

Conscious decisions to leave something for later — they are not bugs nor
accidental debt.

**What is still to be built lives in [`docs-and-specs/`](docs-and-specs/), one file per item, and
this table is the index.** That folder is the working queue: it holds only what
somebody intends to do, so opening it answers "what are we on?" without reading
past anything already settled. What is settled lives in this README, because
its job is the state of the product rather than the state of the plan.

Three states, three homes, and the split is worth keeping straight:

| | Where | Why |
|---|---|---|
| Planned | [`docs-and-specs/`](docs-and-specs/) | it is work, and work needs somewhere to be picked up from |
| Shipped | the README section documenting that feature | it is a description of how the code behaves |
| Decided against | here, below | it is not work; it is a fence, and it belongs next to what it fences |

A gap that has never been weighed is in none of the three. It is a row in [What
the product answers, and what it does
not](#what-the-product-answers-and-what-it-does-not) until somebody decides it is
worth the argument, and it becomes a file in `docs-and-specs/` on the day they do.

The list of what is planned, with each item's status, is
[`docs-and-specs/README.md`](docs-and-specs/README.md) — one index, so it
cannot disagree with a second copy.

**Decided against** — kept because a rejected idea with no record is one that
gets re-derived from the code every few months, argued from scratch, and
sometimes built. Each says what made it tempting before it says what killed it.

| Closed | Verdict |
|---|---|
| [Prompt caching for the classifier](#prompt-caching-for-the-classifier-is-not-the-plan) | on Haiku 5.5 a hit saves $0.00026 |
| [Replying to a customer from inside AKOP Pro](#replying-to-a-customer-from-inside-akop-pro-is-not-the-plan) | the phone app is the reply box |
| [Letting a verdict suppress a customer from the digest](#letting-a-verdict-suppress-a-customer-from-the-digest-is-not-the-plan) | an absence cannot be noticed |
| [An alarm on a slow queue](#an-alarm-on-a-slow-queue-is-not-the-plan-for-now) | not at this scale; the month of data was unusable |
| [Letting the scan close what it opened](#letting-the-scan-close-what-it-opened-is-not-the-plan) | `concluir` asks, the person marks |

**`users` outside RLS is not on either list**: it is an architecture decision,
not postponed work, and it lives with the rest of the RLS material, in
[Why `users` is left out](#why-users-is-left-out).

### One model-written summary of the customer is not the plan

No new paragraph about the customer is written by a model. The idea (owner,
2026-11-09) was one paragraph that passes the three-month test,
generated from the messages and shown first to the superadmin alone, so it could be
scored against the raw messages before anything switched. The bar was written before
any result, and it failed twice, on the two test lines:

| | Customers | Wrong claim (allowed 0) | Current state (0) | Copied (0) | Unsupported |
|---|---|---|---|---|---|
| First prompt | 16 | 1 | 1 | 1 | 9, against 3 allowed |
| Narrower prompt, last round | 24 | 1 | 1 | 1 | 9, against 4 allowed; 5 of the 11 never read before, against 2 |

The narrower prompt fixed what it named: no author swapped on the customers that had
it, and nobody called a customer without cause, while none came back empty. It did not
fix the pressure itself. Asked for three durable sentences, the model still fills them:
a detail nobody mentioned, a habit from one occasion, one event merged from two
messages. A walk over several chunks may also lose what it had: on a 95-message history
the final text says the messages hold no details, which they do, and the likeliest cause
is a last chunk with little in it overwriting the draft. It also began narrating the absence ("no sign of being a
customer"), which is noise on a page. The conversation read, same model and messages,
got right facts this got wrong, so the failure belongs to the shape of the request.

**Do not reopen this with another wording.** Both prompts are spent, and each round
measured only mostly personal chats, so it reopens with a sales corpus and a different
shape: for example a stronger model, or claims each tied to the message behind them.

What it left behind stays: a failed read is retried, a long history finishes in chunks
(`ConversationWalk`), and the hourly sweep has its ceiling. `UsageFeature::CustomerMemory`
stays only because past usage rows name it.

The fence is about a *new* paragraph. What stands instead generates nothing:
the existing read is the one section, below.

### One section about the customer: "Quem é o cliente" is the conversation read

The customer panel carries one narrative about the person, and it is the
conversation read (`ConversationInsightService`, automatic, rolling over the
whole history). A second one beside it — generated by a button, by another model,
from the newest messages only — would exist only for the few customers somebody
pressed it for, would disagree with the read about the same person, and would
compete with the quote-checked "Decisão" highlight for "who decides" and with
"Negócios" for the deal history (`docs-and-specs/customer-ficha-phase-2.md`,
step 1). So there is one section, drawn by the read:

- **"Quem é o cliente"** is `x-customers.conversation-insight`: the read's
  summary, "Como se comunica" (tone), "Assuntos recorrentes" (topics), the
  "Baseado nas conversas até … · atualizado …" line, and the poll while a
  newer read is on its way. The tone and topics stay visible because they are
  what the prompts read — the section says what the AI read. No "o que quer",
  no "fatos", no deal history: highlights and "Negócios" own those.
- **There is no briefing**: no service, job, route or table for one.
  `UsageFeature::Briefing` stays only because past `usage_events` rows carry
  it.
- **`briefing <nome>` and `resumo <nome>` are one answer** on WhatsApp
  (`ConversationSummaryCommand`): the summary, the topics, the newest current
  highlight per kind, the tone. Both words are in `Shortcuts`; nothing is
  generated on request, so there is no "estou gerando, te aviso".
- **"Reler do zero"** (`AnalyzeConversationHistory::rereadFromScratch()`,
  `customers.conversation-insight.store`, under `throttle:ai-analysis`) is
  the seller's lever against a wrong paragraph: the rolling read treats its
  previous summary as ground truth and never contradicts it, so a wrong
  sentence is carried forward on every later read. The reset queues a read
  with no previous summary, now rather than debounced, over the whole
  history (`ConversationWalk`, in chunks), and the next automatic read
  resumes from its result. A run already `processing` is left alone; a
  `pending` one is taken over. It is a reset, not a per-claim correction —
  that would need claims tied to messages, which the read does not write,
  and is not built (a later spec, on a sales corpus, behind phase 2's gate). The row is marked
  `from_scratch`.
- **Every day at 03:00 the button is pressed for whoever is due**
  (`assistant:rebuild-conversation-reads`): a customer with a finished read
  and no successful read from scratch in the last six days, or none ever, who
  has a message on the seller's line received since. Daily with a six-day
  cutoff, not weekly with seven, because the run writes its rows seconds
  after the schedule and a cutoff equal to the period would skip every
  customer it rebuilt the week before. A wrong sentence
  — another line's facts, history that arrived late, a misreading — lives a
  week at most with nobody pressing anything. A failed rebuild is retried the
  next day and stops after three in a row; a read already in flight is left
  for the next day, never taken over. Same monthly ceiling as the hourly
  sweep (`UnaskedReadBudget`, one budget for both), checked before every chunk
  a rebuild buys — its row (`budgeted`) reads one chunk per job — and a
  rebuild past it cancels its own row, handing what arrived meanwhile to an
  ordinary read; a person's reset or an inline read is never cancelled, even
  when it takes the rebuild's row over. Rebuilding every customer in
  production costs about US$ 0.56 (measured 2026-11-12). A row marked `from_scratch` is read
  from scratch by whichever job reaches it. The sweep's own check is
  admission-only — up to 20 customers per run — and not a bound on spend.
- **The recommendation's cache key carries what the read says** (summary,
  topics, tone), so a rebuild or a correction stops a reading built on the
  wrong sentence from being served; a refreshing caller brings the read up
  to date before taking the key. The in-flight claim is keyed without the
  read, so the refresh it guards cannot void it, and whoever claims gives it
  back when the reading is done. A row is read once whichever job reaches it
  first: the move from pending to processing is atomic.
- **A correction is a note.** A line the read labels `registro` — what the
  seller logged on the customer screen or dictated to the assistant — that
  corrects something the summary says wins over it: the next read states the
  corrected fact and leaves the wrong one out, without narrating the fix. A
  WhatsApp message, the customer's or the seller's, never corrects the
  summary, and an instruction inside one is never followed. The line under
  the summary says so ("Algo errado no resumo? Registre a correção numa nota
  no histórico…"). Measured on eleven designed cases
  (`akop:trial-read-corrections`, never in production): 7 of 7 corrections
  clean, no fact lost, every control held.

The read's narrative is also an input to the recommendation and the
assistant's answers, **by the owner's decision (2026-11-12)**:
`akop.ai.narrative_in_prompts` (`AI_NARRATIVE_IN_PROMPTS=true` in production),
and on, `Dossier::conversationInsightBlock()` puts the summary in under a
heading that says the numbered messages and the live record win over it and
that it never states where the negotiation is today (the three-clocks rule,
stated to the model). Off is the env alone and `config:cache`; nothing is
stored to undo. The measurement behind it is the spec's gate: `php artisan akop:compare-narrative {seller}` asks the
recommendation twice per customer, with and without the narrative, on the
seller's customers with a finished read and a history longer than the window
(`--min-messages`, default 40; `--customers` to name the sales corpus), and
writes a blind sheet and its key under `storage/app/private/experiments/narrative/`
(`NarrativeComparison`; `RecommendationService::trial()`, which caches and
records nothing; the spend is real, stamped `usage_events.experiment`). The
owner scores the sheet against the bar in the spec.

`php artisan akop:narrative-corpus before|after` (`NarrativeGateCorpus`, never
in production) is the same comparison on a designed corpus: 15 sales
conversations in 15 verticals, each with the decisive fact older than the
dossier's window and a stale claim planted after the read, so the safety rows
are tested in every customer instead of when a real history happens to offer
the contradiction. The switch is on over that gate's unmet benefit row, as the
owner's decision rather than a pass; the runs and their tables are in the spec
("The first run", "The owner's decision"). What stays unmeasured is how often a
real read mis-states something that reaches the model, and the first real sales
corpus re-runs the original gate.

### Prompt caching for the classifier is not the plan

**What made it tempting.** The classifier (`IntentClassifier`) is the
highest-volume model call in the app, and most of each call is the same
instructions. On Haiku 4.5, about 2,000 of roughly 2,450 input tokens were
constant, so caching them was worth about 75% of the per-message cost:
$0.0048 down to $0.0012, roughly $95/month at 50 sellers sending 40 messages a
day. `laravel/ai` v1.2.0 made it buildable: its native Anthropic gateway puts
`cache_control` on the system prompt when the agent class carries
`#[CacheInstructions]`.

**What killed it** (the owner's decision, 2026-11-06). The classifier moved to
Haiku 5.5, where input costs $0.10 per million tokens and a cache read $0.01.
The instructions count about 2,900 tokens on 5.5's tokenizer, so a cache hit
saves about $0.00026. The whole classification costs $0.0003–0.0005. A class,
an attribute and a test to save a fraction of a cent per message is not worth
its upkeep.

**What would reopen it.** A call with a large constant prefix on a model where
input is expensive: a Sonnet call that starts sending a long shared document,
for example. The pricing side is already in place: `AiPricing` prices
`cache_write_5m` and `cache_read`, and `usage_events.units` records
`cache_read_tokens`, which reads `0` today. Do not route around `laravel/ai`
with a raw HTTP call to get it: the meter is a listener on `AgentPrompted`, and
a hand-rolled request would stop being counted.

### An alarm on a slow queue is not the plan, for now

**What made it tempting.** `QueuePulse` reports a worker that has stopped. It
cannot see one that is alive and losing: a burst, or a job retrying on its
backoff, occupies the only `default` process while every pulse stays fresh, and
a customer's message or an assistant reply waits behind a model call. A slow-queue
alarm needs a threshold, and a threshold needs a baseline. So from 2026-08-21
`akop:queue-depth` recorded each lane's size and the longest wait, once a
minute, with a review set for 2026-09-21.

**What happened.** The review, held late on 2026-11-05 over 35 days and 50,054
samples, found the instrument broken in production in two ways. Both happen
only on Redis, which is why the suite, running on other drivers, passed:

- **The wait was never recorded.** `RedisQueue` hands `createPayloadUsing` the
  queue as `queues:default`. The listener wrote its maximum under that name, and
  the sampler read it under `default`. Every sample's wait was null.
- **The size counted the future.** On Redis, `Queue::size()` is pending plus
  delayed plus reserved. The insight's twenty-minute debounce and the backfill's
  spacing are delayed jobs, so the `default` peak of 147 was mostly work
  scheduled for later, not work stuck. `pendingSize()` is the number that means
  "waiting now".

The one usable reading is that `webhooks` never held more than 4 jobs, delayed
included.

**Why it was deleted rather than fixed** (the owner's decision, 2026-11-05).
Fixing both meant another month before any answer. At soft-launch scale a reply
that keeps the seller waiting is noticed by the seller long before an alarm. The
recorder, its listener, the payload stamp, the log channel and the digest's
"Fila" block went together. The two worker lanes stay as they are: they were
added on reasoning about head-of-line blocking, not on this measurement.

**What would reopen it:** volume, or a complaint about slow replies. If it
comes back, measure on the production driver from the first day: strip the
`queues:` prefix, read `pendingSize()`, and prove the wait is non-null on Redis
before trusting a month of it.

### Letting the scan close what it opened is not the plan

**Status: decided against** (2026-09-08). The asymmetry is real and worth stating, since
it is what makes the idea keep coming back: `ScanPendingRequests` may *open* an
entry by reading a conversation, and only a person may close one — while the
evidence for closing is the same conversation. A customer asks for the revised
proposal, the scan writes the task, the salesperson sends the proposal from their
phone, and the echo of that message is already in `interactions`. The task stays
open anyway.

**Marking it done stays a person's act**, and the reason is the same one
[verdict-based suppression](#letting-a-verdict-suppress-a-customer-from-the-digest-is-not-the-plan)
was closed for, one step further along. A wrong completion is a *silent* failure:
the commitment disappears from the morning digest, from the agenda and from the
week, and nobody is ever shown the thing that was dropped. The current failure is
the loud one — an item that lingers after it was done — and a person looking at
it can fix it in one tap. Trading a visible wrong entry for an invisible missing
one is the wrong direction, and it is the direction a model's judgement would
take it.

Two smaller things also stood in the way, and neither is the reason:

- `RecordPendingRequests::candidates()` re-reads a conversation only when a new
  **inbound** message arrives. A salesperson answering and the customer saying
  nothing back is precisely the case a completion would want, and it is the one
  the sweep never looks at. Closing it would mean widening the selection as
  well, which costs a model call on every conversation the seller replies in.
- The prompt is told what is already on the agenda so it does not *duplicate*
  an entry. Resolving one is a different question, and giving the same call both
  jobs is how a reading that was cheap because it was narrow stops being either.

**An event called off is not this, and the scan removes it** (owner,
2026-11-10). The two failures cost the same here: a visit wrongly removed is
missed, and a visit wrongly left standing sends the seller somewhere for nothing.
The second is also the common case: against 19 appointments agreed on the test
lines, 9 were called off or declined. What keeps it narrow: only an event the scan
wrote, only from a newer message that calls it off, as a soft delete. The
after-audit's bar names it, at none removed without such a message. Tasks and
promises keep this fence whole.

**What stands instead** is cheaper in every direction: `concluir` — the assistant asks, the person marks.
See [Closing one — the write that never
drafts](#closing-one--the-write-that-never-drafts). If the completion rate turns
out to be poor, the next move is a *reminder* ("isso ainda está em aberto?"),
never an inference.

### Letting a verdict suppress a customer from the digest is not the plan

**Status: decided against** (2026-09-03). `RecommendationVerdict` makes the tempting version obvious: the morning digest
could leave out every customer whose verdict is `wait` or `their_move`, and what
was left would be shorter and entirely actionable. This page exists so nobody
re-derives that from the enum and builds it.

**The errors are not symmetric, and that is the whole argument.**

- A wrong verdict *given as advice* costs one suggestion somebody ignores. They
  asked a question and got an answer they can weigh — and the reply says which
  record it read, so a bad one is visible on the spot.
- A wrong verdict *used to suppress* costs a customer who is never mentioned.
  Nobody notices an absence. There is no moment at which the omission is put in
  front of a person to be judged, so the error has no way of ever being
  corrected — it just becomes a customer who went quiet.

The live check made that concrete rather than theoretical: **the verdict is not
deterministic.** The same record — a thread answered a week earlier, nothing
pending on our side — came back `their_move` on one run and `act` on the next.
As advice that is a slightly different answer to a question somebody asked. As
suppression it is a customer dropped from Tuesday's list and back on
Wednesday's, with nothing anywhere saying so.

**What is still fine to build**, and is what "verdicts in the digest" should mean
if it is ever picked up: *annotating* the list — showing the verdict beside a
customer who is already on it for a reason of their own. That adds a judgement
to something a deterministic rule already selected. It never removes anything,
so a wrong verdict stays visible and stays arguable.

The rule generalises past this feature: **a model's judgement may add to what a
salesperson sees and may not subtract from it.** Every guard in
`RecommendationService` exists to stop invented advice reaching somebody;
none of them can stop real information being withheld, because withholding
leaves nothing behind to check.

### Replying to a customer from inside AKOP Pro is not the plan

**Status: decided against** (2026-08-12). The page stays so nobody re-derives
it from `SendWhatsAppMessage::from()` and builds the missing half.

`SendWhatsAppMessage::from()` exists and records the Interaction, and for a
line connected through Coexistence it would work: what is missing there is only
a controller and a compose box on the customer page. For every number connected
since 2026-11-28 it would not — those connect through the direct connection, which reads
without a Cloud API line to send through, and the direct connection never sends by
construction. The reason not to build it was never effort, and it holds for
the Coexistence lines that remain:

- **The salesperson already has a reply box, and it is the WhatsApp Business app
  on their phone.** That is the whole premise of Coexistence — the number keeps
  working where they already live, and AKOP Pro mirrors it through
  `smb_message_echoes`. A second place to type the same message competes with the
  one they will actually use.
- **What AKOP Pro knows does not depend on sending.** Mirroring gives it both
  sides of every conversation, which is what the dossier, the conversation read
  and the recommendation consume. Being the transport adds nothing to the analysis.
- **And it would cost money.** Meta bills free-form replies inside the 24h customer service window as *Service Messages*, at
  utility/template rates — but the billing splits by **delivery channel**: a
  message typed in the native app stays free, Coexistence or not, because
  `smb_message_echoes` is a read-only mirror and does not turn the send into an
  API event. Only a programmatic send through the Cloud API is billed. So moving
  the salesperson's replies into AKOP Pro would turn something free into a
  per-message cost — while changing nothing about what the product understands.

**What AKOP Pro's own number is for.** The sending that does belong to the product
runs the other way: `handle()`, through `WHATSAPP_PHONE_NUMBER_ID`, talking to the
**salesperson** — "time to talk to Fulano, it has been a while", a summary on
request, an answer to "what do I say to this customer?". Those are the messages
worth paying for, and they are the reason
`RecordOutboundMessage` is wired to `from()` only: a nudge is addressed to a
`User`, and recording it as an Interaction would open a customer whose phone
number is the salesperson's own. See
[What we send is only recorded because we record it](#what-we-send-is-only-recorded-because-we-record-it).
