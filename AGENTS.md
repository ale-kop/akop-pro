# akop-pro — Agent Guidelines

## No personal data in this repository

**The repository is public, and so is its history.** Nothing about a real person
goes into it: code, comments, tests, fixtures, seeders, specs, this file, the
README, branch names, commit messages, PRs or issues (owner, 2026-12-07). A later
commit that removes it does not undo it; the old one is still there to read.

- **What counts:** names, phone numbers, e-mails, documents, addresses, companies
  that are customers, anything said in a real conversation, and anything about
  health, family or money. The owner's and the team's own data too. The one
  exception is the project's published contact addresses.
- **Invent the example; do not adapt a real one.** A bug found on a real customer
  is described by its shape ("a name asked with a question mark"), never by that
  customer's name, id or words. Measurements from production go in as counts.
- **Invented data cannot reach anybody.** A new Brazilian phone uses area code
  20, which does not exist (`5520988880001`), and an e-mail or a site uses
  `.example`.
- **Server paths, hosts, ports and incident details stay out as well.** Notes
  that need any of this belong in the owner's private repository.
- **Read the whole diff for it before every commit.** gitleaks finds secrets, not
  people. If something did get pushed, stop and tell the owner at once: it takes
  rewriting the history, which is their decision.

## Language

**Code and documentation are written in English.** Comments, docblocks,
identifiers, commit messages, PR descriptions, this file and the README.

**Everything the end user reads stays in pt-BR**, because the product is
Brazilian: Blade UI strings, form labels and hints, validation messages, toast
and modal copy, e-mails.

Controller response messages are the boundary case, and they split by purpose:
`'message' => 'Alterações salvas.'` becomes a toast on the user's screen, so it
is pt-BR — while the docblock explaining *why* that endpoint exists is English.

```php
/**
 * Records the organization's LGPD decision about importing phone history.
 */
public function updateHistoryImport(...)
{
    // The window is 24h and never reopens, so the choice precedes onboarding.
    return response()->json(['message' => 'Alterações salvas.']);
}
```

This file and the README are entirely in English. Some code comments are still
in Portuguese: write anything new in English, and translate the passage you are
editing — mixed language inside a touched file is the accepted transition
state.

### The strings nobody wrote are the ones that come out in English

Two places carry user-facing text the app never authored, and both look
translated from the screen while being English somewhere else:

- **A framework notification.** `lang/pt_BR` carries `auth.php`,
  `passwords.php` and `validation.php` — *status* strings — so
  `passwords.sent` announces the recovery mail in Portuguese while
  `Illuminate\Auth\Notifications\ResetPassword` would deliver it in English
  ("Hello! / You are receiving this email because…"). The screen reads
  correctly and the inbox does not.

  Recovery is `App\Mail\PasswordResetLink`, sent from an overridden
  `User::sendPasswordResetNotification()`, not a `lang/pt_BR.json`. Translating
  the framework's strings would fix the words and leave recovery looking unlike
  every other mail we send — which, on the one screen where somebody is
  already unsure about their account, reads as phishing. **Any other framework
  notification put into service needs the same treatment**; email verification
  (`MustVerifyEmail`) is commented out on `User` and is the next one to arrive
  in English if it is ever switched on.

- **The JSON half of an exception renderer.** `bootstrap/app.php` answers each
  error twice — a page for normal navigation, a `message` for an AJAX caller —
  and the `message` is a toast, so it is pt-BR under the same rule as a
  controller's, for every status (`Resource not found`, `Forbidden`,
  `Too Many Requests` are the framework's defaults it replaces).

  `ajax-post.js` keeps its *own* pt-BR fallback table, but
  `errorBody.message ?? messages[status]` means anything the server sends wins:
  an English string from the server hides the translated fallback behind it,
  and the table looks like coverage.

  The framework also answers `CSRF token mismatch.` for a page left open past
  its session (419), and `Server Error` — or, with debug on, the exception's
  own message — for anything no callback names. The last callback in
  `bootstrap/app.php` is a catch-all for that, and it steps aside for the
  exceptions the framework still has an answer for (`HttpResponseException`,
  `AuthenticationException`, `ValidationException`), which would otherwise
  become 500s.

`ErrorPageTest` and `PasswordResetTest` pin all of it. The mail test asserts the
absence of the framework's English as well as the presence of ours, because
falling back to the notification is what puts those exact strings in the inbox.


## Commands

### Completing a branch

The owner authorizes this delivery workflow without further confirmation
(2026-11-04):

1. Create a branch and proceed to delivery only when the entire test suite is
   green: PHPUnit, frontend Vitest, and direct-connection Vitest. Run the build and
   code-style checks too. **A branch that changes only `.md` files skips this
   step** (owner's decision, 2026-11-06): no test, build or style check reads
   Markdown, so the run could not change its own result. The rest of the
   workflow still applies, CI watch included.
2. Run `git fetch origin` and check whether `origin/main` has advanced beyond
   the branch's base. If it has, integrate those changes into the branch and
   run the entire suite again. Never treat a failed fetch as an up-to-date check.
3. Merge locally with `git merge --no-ff`, keeping one merge commit per stage
   so it can be reverted with `git revert -m 1`. Do not open a PR unless the
   owner asks to review the stage before merging.
4. Run `git push origin main`, without force. After a successful push, remove
   the merged local and remote feature branches, safely removing their clean
   worktrees first if needed. Report the merge hash and a summary.
5. Follow CI on `main` with `gh run watch` for the pushed commit. Fix failures
   forward and follow the new run until green. Push-triggered CI runs only on
   `main` (and CI also runs on PRs), so a branch's first automatic CI run is
   after merge. A local pass is not confirmation that CI passed.
6. Deployment belongs exclusively to the project owner, via `envoy run deploy`.
   The agent never deploys, even after CI is green. Envoy's `pull` task runs
   `git reset --hard origin/main` on the server, so only pushed changes can be
   deployed. The agent's workflow ends at green CI, with a notice that the
   changes are ready for the owner to deploy.

**On the server, root stays out of the app's folder**, because the app's user can
write all of it: root runs nothing from there (git included), installs nothing
from there and writes no log there. A task in `Envoy.blade.php` that enters the
folder runs each command through `$asApp` or `$artisan`; one that installs
something as root takes it from `$checkout`. `DeployScriptTest` holds it, and the
README has the reasons, under "Root stays out of the app's folder".

```bash
composer dev          # serve + queue + pail + vite in parallel
composer test         # phpunit (via php artisan test)
npm test              # vitest — the JS modules, in jsdom
./vendor/bin/pint     # code style
npm run build && php artisan optimize

php artisan akop:setup                  # rebuild the database end to end
php artisan akop:setup --account-only    # just add a support login to the one you have

# Every migration runs as the owner — never bare `php artisan migrate`
php artisan migrate --database=pgsql_migrations
```

### `migrate` needs the owner connection too, not just `migrate:fresh`

The default connection is the **application** user, which owns nothing on
purpose (that is what makes the RLS policies apply to it as in production), so
it cannot issue DDL. Bare `php artisan migrate` therefore fails on the first
statement that touches an existing object, with an error that names the object
and not the cause:

```
SQLSTATE[42501]: Insufficient privilege: 7 ERROR:  must be owner of function akop_usage_by_feature
SQLSTATE[42501]: Insufficient privilege: 7 ERROR:  must be owner of table customers
```

`--database=pgsql_migrations` is the fix, and the connection name is **plural** —
`pgsql_migration` answers with `Database connection [pgsql_migration] not
configured`, which at least says what is wrong. `TenantDatabase::OWNER_CONNECTION`
is the same string for code that needs it.

The `akop:setup` section below states the same rule for `migrate:fresh`, and it
holds for every migration command — the connection is a property of who may
change the schema, not of which command is asking.

### `akop:setup` and why `migrate:fresh` alone does not work here

Rebuilding this database is three steps in one order, and two of the three fail
in ways that do not name their own cause. `akop:setup` is that order, written
down once:

1. **`migrate:fresh` runs on `pgsql_migrations`, the owner connection.** The
   default `pgsql` connection is the *application* user, which deliberately owns
   nothing — that is what makes the RLS policies apply to it exactly as in
   production. Migrating as it dies at the first statement with `must be owner
   of table`.
2. **The GRANTs are reissued.** A privilege in PostgreSQL is per object, not per
   name, so dropping the tables drops them: without this the application user
   gets `permission denied` before any policy is consulted, which reads exactly
   like an RLS bug.
3. **Seeding runs on the application connection**, never the owner's. The owner
   bypasses every policy, so a seeder run as owner inserts rows that RLS then
   hides — right in psql, invisible in the app.

Steps 1 and 2 are shared with the test harness through
`App\Support\TenantDatabase`, because a drifted copy of them would be debugged
as a policy problem.

The command also creates the support account, which nothing else could:
`akop:superadmin` grants the role to an account that already exists and has
never been able to make one. The role itself still comes from that command —
`$this->call('akop:superadmin')`, never a `forceFill` here — so
`users.is_superadmin` keeps exactly one writer and the domain check applies
without being restated. The password is **asked for interactively and is not an
option**, so it never reaches the shell history or a CI log.

## Conventions

- Thin controllers: broader logic in Services, Actions for single-purpose
  operations (constructor DI)
- Complex queries in Scopes or Query Builders
- Routes always with `->name()`
- Mobile-first with Tailwind
- Laravel helpers over facades where shorter: `auth()`, `request()`, `now()`, `rescue()`
- Avoid raw queries, heavy logic in Blade, and raw `<button>` tags — always
  `<x-forms.button>`
- `env()` only inside `config/*.php` files — never call it directly in application code
- Never `type="button"` on a button with `data-ak-ajax` — the click still works
  but Enter dies silently (see `.agents/rules/frontend.md`)
- Sensitive env values must use Laravel's encrypted environment variables

## There is one customer screen, and it is the real one

The customer screen is the side panel (`x-customers.profile`), opened by
`x-customers.link` from anywhere; `/customers/{id}` is the list with that panel
already open, not a page of its own. The rules are in `.agents/rules/frontend.md`,
"A customer is the side panel" — including that a test reads a customer through
`->customerPanel()`, never against the whole page.

**There are no mock screens.** A session-held mock of a screen that exists (no
database, no RLS) is a second answer to every question about that screen, and
it drifts into the product: a navigation link pointed at the mock reads exactly
like a link to the real thing. Prototyping happens on a branch, where it cannot
be reached at all by somebody who is not looking for it.

`/empresas` creates and edits companies, and the customer screen attaches them.
The shape of that split is the part to keep:

- **Creating and attaching are separate screens, on purpose.** `/empresas`
  creates and edits; *attaching* a customer happens on the customer, in the
  fact line, through a picker in `#main-modal`
  (`App\Http\Controllers\CustomerCompanyController`). Requiring a visit to the
  company screen first is the friction that leaves `customers.company_id`
  empty.
- **The picker types to search and creates on purpose, never by accident.** The
  typing feels like a plain text field — the name somebody says out loud on the
  call, resolved to a row. A field that created whatever it was given would
  fail with no symptom: a slip of the finger makes a company, silently, and
  that customer sits alone at a spelling of a name that already exists. So
  what is typed is a *search*, the answer is rows that exist, and
  creating is a separate row at the bottom of the list with its own verb, its
  own route and its own sentence back (`Empresa "X" criada e vinculada.`).
  There is exactly one endpoint on that screen that may create one.
- **The searching is server-side, and that is not a performance decision.**
  `CompanyOptions` filters with `Unaccented` — the same comparison
  `AttachCustomerToCompany::byName()` resolves with, and the same one that
  decides whether the create row is offered at all. A client-side filter over a
  preloaded list would answer that question in a second, slightly different
  dialect, and would also be a lie past the cap: it can only narrow what was
  already sent, so a company past `SHOWN` does not exist as far as the person
  typing its name is concerned.
- **A typed name has one way to go wrong, and it is invisible**: a second row
  for a company already present, after which its customers are split between
  two pages that each read correctly. So `byName()` folds both sides and
  attaches to what it finds — the picker only *offers* to create a name nothing
  matched, and that offer is a snapshot: a colleague, another tab or the
  assistant can take the name between the list being drawn and the row being
  clicked, and the write is the only moment that can settle it. The message
  then says `Cliente vinculado a X.` rather than claiming a creation that did
  not happen.
  `/empresas`, where creating is the whole act, refuses the duplicate instead.
  Never resolve a company with a bare `where('name', …)`.
- **`company` is not on `Customer::$fillable`, and `customers.update` does not
  take it either.** The writable column is `company_id`; a mass-assignable name
  would be a second way to set it that skips the picker and the resolution
  alike. `CompanyCrudTest` asserts both absences — the field on the customer
  endpoint is the one a typo would create a company through.
- Deleting a company is a **soft delete that leaves `customers.company_id`
  standing**: the SoftDeletes scope is what makes `$customer->company` read as
  null, so the screens are right with no second write and restoring the row
  restores the attachments.

A filter, a count or a chart earns its place only over a column something
actually writes — on a seeded database every column looks filled.

`/components` is the one reference that stays, and it is not a mock: it renders
the **real** `x-forms.*` components, so it cannot describe a version of them
that no longer exists (`ComponentKitTest` holds both halves of that). It is a
development tool rather than a screen of the product, and it sits behind
`EnsureSuperadmin` — 404 to everybody else, guest included, for the reason that
middleware's own docblock gives.

`/whatsapp`, the App Review evidence screen, sits behind the same middleware and
its navigation item behind the same gate: it sends and creates templates with
AKOP Pro's own credentials, so an organization's administrator reaching it was
spending the platform's number. Each person connects their own number from the
setup card on the home (`x-profile.whatsapp-setup`).

### Two rules for anything that writes an `Interaction`

Application code has four writers — the webhook (`RecordWhatsAppEvent`), our own
sender (`RecordOutboundMessage`), the direct connection's linked-device channel
(`App\Actions\LinkedDevice\RecordLinkedDeviceMessages`, approved as the third
writer of WhatsApp rows on 2026-10-29), and `App\Actions\Customers\LogInteraction`,
which is what *both* the customer screen and the assistant's `registro` command
write through; the demo seeders write rows too, which is why a gap here stays
invisible on a seeded database. A fifth writer has to keep both of these,
because each is silent when broken:

- **`InteractionType::WhatsApp` belongs to the first three and nothing else.** A
  row of that type is a real WhatsApp message — received by the webhook or by
  the direct connection, or sent by us: the timeline draws a delivery
  receipt on it when there is one, the conversation analyses read it, the silence
  alert reads it as traffic. Written by hand it is a message that looks delivered
  and never left. `InteractionType::loggable()` is the list a person may choose
  from. the direct connection's rows carry `metadata.source = linked_device`, because they did
  not go through Meta: `MessageLog`, the screen that proves the Cloud API
  works, leaves them out, and `loggedByHand()` leaves them alone. All three
  WhatsApp writers resolve the counterpart through one `ResolveWhatsAppCustomer`,
  never a copy — a copy drifts, and the first things it drops are the reserved
  number check and the `assigned_to`.
- **A row a person wrote carries `metadata->source`** (`Interaction::SOURCE_MANUAL`
  or `SOURCE_ASSISTANT`), carries **no `direction`**, and is filed under the
  customer's open context when there is exactly one it could be. The source is what
  `loggedByHand()` reads to decide whether it may be deleted — nothing else may
  be, since a message a customer actually sent is a record of what was said. The
  missing direction is what makes `ConversationInsightService` label the line
  `registro` instead of `cliente`, which keeps a seller's own account of a call
  from being read as how the customer writes. All three decisions
  live in the Action for the reason its docblock gives: as two copies they
  drift, and the same phone call is filed under the deal when it is dictated
  and under "contato geral" when it is typed.

### A WhatsApp message's words are its line owner's

A WhatsApp row's text is shown only to the person in its `user_id` — not the
administrator, not the customer's assignee, not a support visit with writes
unlocked (decided by the owner on 2026-11-03; the README has the whole account,
under "A message's words are its line owner's"). That turns `user_id` into a
credential, and both halves fail silently:

- **A WhatsApp writer stamps the line's owner, or nobody.** Never the signed-in
  sender, never the WABA's connector, never a plausible fallback: whoever lands
  in `user_id` reads the conversation, and null — read by nobody — is the safe
  answer. Nothing rewrites an existing row's `user_id`. Where a line's owner comes from is in "The business line is the
  login handset", below.
- **Anything that shows `content` to a person asks
  `Interaction::textVisibleTo($viewer)` first** — a screen, a slot, an assistant
  reply quoting it verbatim, a mail. Four do today: the timeline, the customer
  list row, `LastContactCommand` and `MessageLog`. An attachment follows the
  words: the timeline leaves it out and `MediaPolicy` refuses the file. Never
  blank `content` on the model. The customer's words the scan quotes into a
  task or an event follow them too: show a description through
  `AgendaEntry::descriptionFor($viewer)`, never `->description`, and save one
  through `keepingTheQuoteFrom()` (owner, 2026-11-10).
- **The timeline lists only the rows the viewer may read**
  (`Interaction::scopeWhereTextVisibleTo()`, the SQL twin of `textVisibleTo()`,
  kept beside it): a message on another person's line is not shown as a row
  with its words withheld, it is not shown (owner, 2026-11-10). Its search and
  the "ver no histórico" window go through the same scope.
- **Everything derived about a customer reads its own seller's line, and
  nothing else** (`Interaction::scopeOnTheSellersLine()`, owner's decision of
  2026-11-10). One number is one customer and can write to several sellers'
  lines; read whole, another seller's conversation comes back as this
  customer's summary, tasks and events. Every model input reads through it — the dossier
  (recommendation, the assistant's answers), the scan (tasks,
  promises, events, highlights, the deal), the conversation summary, and what
  decides whether each is worth reading. So do the "when did we last talk"
  signals: `Customer::latestInteraction()` is the latest on the seller's line,
  which is what the list's "Aguardando você", "Para decidir hoje", the stale
  strip and the assistant's last contact read. Records a person logged are read
  whoever logged them. A new reader of a customer's messages for a model uses
  the scope, or `onItsSellersLine()` where there is no customer in hand.
  `SellersLineTest` holds each reader.
- **`ConversationSharing` is the one exception, and there is no second door.**
  A link holds ids and hashes, never text; its GET shows no words; its POST
  carries the token in the body (a support visit records request paths) and
  writes nothing to the session. `ConversationShareTest` holds each of these.

### A `customers` row is not always a customer

A conversation between two colleagues is a **colleague thread**: a `customers`
row with `kind = colleague`, owned (`assigned_to`) by the person whose channel
heard it, seen by that person and nobody else — not the administrator, not a
support visit (README, "Colleague conversations"). It hangs off the
same timeline, agenda and jobs a customer does, and only tasks come out of it.

The isolation is application-level, since RLS stops at the organization, and it
has a fixed shape — keep to it:

- **One global scope, `Customer::THREADS_SCOPE`, on `Customer` only.** Every
  read of "customers" excludes threads without an edit. `AgendaEntry` and
  `Interaction` carry **no** scope, on purpose: one there hid the thread's own
  timeline from its owner, starved the task reading and let Meta's
  redeliveries past the webhook's guard.
- **Their `customer()` relations drop the scope**, so whoever reached an entry
  or a message names its customer. A reader that *lists* entries or messages
  for a person constrains the customer to that person — `assigned_to`, or
  `Customer::visibleTo($user)`, the one definition of who may see a thread.
- **`CustomerPolicy::sell`** guards every route that treats the record as
  somebody being sold to (recommendation, conversation read, highlights,
  negócios, follow-ups, registration, company, the panel). A thread takes only
  its page, its agenda and its log.
- `ColleagueThreadContractTest` lists every file that queries entries or
  messages and every way past the customer scope, each with a reason. A new one
  fails until somebody says why it is safe.

## Controller Response Pattern

Controllers serve both HTML (normal GET) and JSON (AJAX) from the same action using `$request->wantsJson()`. Never create separate actions for AJAX variants:

```php
public function index(Request $request)
{
    if ($request->wantsJson()) {
        return response()->json([
            'updatableSlots' => [Users\Index::slot()],
        ]);
    }

    return view('users.index');
}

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

## Architecture — Actions

Actions are single-purpose classes. Use constructor dependency injection:

```php
class AnalyzeProposal
{
    public function __construct(
        private readonly RagService $rag,
        private readonly ClaudeClient $claude,
    ) {}

    public function handle(Proposal $proposal): AnalysisResult
    {
        // single responsibility
    }
}
```

### When a mutation deserves an Action

Not every controller mutation needs one — an Action wrapping a bare `$model->delete()` or
`$model->update($data)` with no further logic is overhead, not single-responsibility. Create one
only when **at least one** applies:

- multiple steps or side effects (touches more than one write, clears a cache, fires an event,
  sends a notification)
- orchestrates something beyond Eloquent — an external API call, a queued job, a multi-model
  operation
- business logic substantial enough to deserve its own unit of testing, independent of the HTTP
  layer (`AnalyzeProposal`, `ChangePassword`)
- reused from more than one entry point in code — more than one controller, command, or job
  actually calling it. Two screens posting to the same single route/controller action is one
  entry point, not two: the UI surface does not count, only distinct PHP call sites do

Otherwise, the call stays inline in the controller action:

```php
public function destroy(Customer $customer, AgendaEntry $agendaEntry)
{
    $this->authorize('update', $customer);

    $agendaEntry->delete();

    return response()->json([
        'updatableSlots' => [Agenda::slot($customer)],
        'message' => 'Tarefa apagada',
    ]);
}
```

## Eloquent

- Always define return types on relationships:

```php
public function proposals(): HasMany
{
    return $this->hasMany(Proposal::class);
}
```

- Use local scopes for reusable query constraints:

```php
public function scopeActive(Builder $query): void
{
    $query->where('status', 'active');
}
```

- Avoid N+1: always eager load with `with()`, constrain to needed columns only:

```php
Proposal::with(['user:id,name', 'analysis:id,proposal_id,score'])->get();
```

- Use subquery selects and dynamic relationships for advanced queries instead of loading extra models
- Prefer `cursor()` for memory-efficient iteration over large datasets; use `lazyById()` for chunked processing; `lazy()` only for non-keyed sets

### Strict mode does not catch every unloaded relationship access

`Model::preventLazyLoading()` (enabled outside production) relies on `Builder::hydrate()` arming `$model->preventsLazyLoading` — but that only happens when hydrating **more than one row** (`count($items) > 1`). A single-row fetch — `find()`, `first()`, `firstOrFail()`, `firstWhere()` — produces a model with the guard left `false`, so lazy-loading an unloaded relation on it silently succeeds instead of throwing. Local/test envs will not surface this, and neither will a test built against a single fetched model.

Do not rely on strict mode or tests to catch missing eager loads on single-model code paths. In jobs, services, and anywhere a model is fetched one at a time, eager-load explicitly:

```php
$user = User::with('subscription')->findOrFail($id);
```

## Migrations

- Always generate via `php artisan make:migration` — never create files manually
- Use `$table->foreignId('user_id')->constrained()` — never raw integer + separate index
- **`nullOnDelete()` requires `nullable()`** — the two are one decision, not two.
  A NOT NULL column told to become NULL aborts the parent DELETE with a 23502
  instead of releasing the row, and it stays invisible for as long as nothing is
  ever hard-deleted (`User` uses SoftDeletes, so the clause exists precisely for
  the force delete that would break it)
- Never modify a migration that has already been deployed/run in production
- One migration = one concern
- **Do not write `down()`.** The project does not use rollback: validate a migration with `migrate:fresh`, never with `migrate:rollback`
- Incremental migrations are normal — `add_*_to_*_table` to add a field to a table that already exists. Consolidating a field into the `create` migration is a deliberate one-off by the project owner, done while there is no production; it is not the default flow and does not apply on its own to a new field
- **The set was consolidated once, on 2026-10-22,** alongside a production reboot: one `create` migration per table in its final shape, each carrying its own RLS policy, and the `SECURITY DEFINER` resolvers in migrations of their own right after the table they read. Renames, backfills, purges and dropped columns went with it. The proof it changed nothing was a `pg_dump --schema-only` of the old and new sets compared item by item — do the same if it is ever done again
- The one exception to `foreignId()->constrained()` is a pair of tables that point at each other (`deals.value_interaction_id` ↔ `interactions.deal_id`, and `organizations.import_whatsapp_history_decided_by` → `users`): the column is declared plain in the first table and its foreign key added in the second table's migration, which is where the comment says so

### Tables whose schema belongs to a package

A migration published by a package (today `create_media_table`, from Spatie MediaLibrary) is a **copy of the vendor stub and stays untouched**. Whatever the app adds to that table goes in a migration of our own, incremental, right after it.

The reason is not the risk of being overwritten: `composer update` only replaces `vendor/`, and `database/migrations/` is application code. The reason is keeping the boundary between the package's schema and ours visible, so that republishing the stub in a future version becomes a readable diff instead of a manual reconciliation.

```
2026_03_25_022643_create_media_table.php                  ← identical to the stub, do not edit
2026_03_25_022644_add_organization_id_to_media_table.php  ← what is ours
```

## Dates & timezone

`config('app.timezone')` is `America/Sao_Paulo` (env `APP_TIMEZONE`), not UTC — the
product is Brazil-only and every `timestamp` column in this app's migrations is
Postgres's `timestamp without time zone` (naive: whatever clock value gets
written is exactly what comes back on read, with no instant-based conversion at
the DB layer). That combination is what makes every `->format()`/
`diffForHumans()` across the whole app show the right wall-clock time with zero
per-view conversion — the alternative (UTC storage + converting at every
display site) would mean touching every Blade file that renders a date. Brazil
has had no DST since 2019, so this is a fixed UTC-3 offset year-round, not a
moving target.

**The trap: any Carbon constructor that defaults to UTC regardless of app
config.** `Carbon::createFromTimestamp($unixTime)` is UTC unless told otherwise
— unlike `now()`, which already follows `config('app.timezone')`. Building a
Carbon this way and saving it into a naive column writes a UTC clock value, but
reading it back reinterprets that same string using `config('app.timezone')`
(America/Sao_Paulo) — a silent ~3h mismatch between what was meant and what
comes back. `App\Actions\WhatsApp\ConnectWhatsappAccount::tokenExpiresAt()` is
the place this applies today, and it passes the timezone explicitly:

```php
// ❌ silently off by the UTC/Brasília offset once read back
return Carbon::createFromTimestamp($expiresAt);

// ✅ matches how the naive column is written and read everywhere else
return Carbon::createFromTimestamp($expiresAt, config('app.timezone'));
```

**The same trap exists in SQL: never compare against the database's clock.**
`now()`, `CURRENT_TIMESTAMP` and their siblings inside a raw query read
PostgreSQL's clock, which is neither the wall clock the naive column was written
in (it follows the session's `TimeZone`, not `app.timezone`) nor, under
`travelTo()`, the same moment as the PHP that wrote the fixture. Bind PHP's
instead:

```php
// ❌ the database's clock
->whereRaw("deals.stage_entered_at < now() - (deal_stages.stale_after_days || ' days')::interval")

// ✅ the clock that wrote the column
->whereRaw(
    "deals.stage_entered_at < ?::timestamp - (deal_stages.stale_after_days || ' days')::interval",
    [now()->toDateTimeString()],
)
```

Under a frozen test clock the first form is a time bomb rather than a failure:
a test like `DealClosingTest` passes while real time is within the fixture's
window of the frozen date, then fails every day after, on a date nobody chose. `SqlClockContractTest` refuses a database clock in any string
under `app/`. Migrations are outside it on purpose: a `DEFAULT now()` or a
one-shot backfill runs on the server's clock by design.

**Every scheduled entry is written in bare local time, and none carries a
`->timezone()` call.** `Schedule::` interprets `dailyAt()` in
`config('app.timezone')`, which is already America/Sao_Paulo, so `dailyAt('08:00')`
is eight in the morning in São Paulo — where the salespeople are. Do not add a
pin to a new entry; the file is uniform and the uniformity is the point. A
pinned entry also reads differently across versions — `schedule:list` renders
`dailyAt('07:00')->timezone('UTC')` as 07:00 on older Laravel and 04:00 on
newer, which looks like something that moved.

The consequence to know: because the times are local, **changing
`config('app.timezone')` moves every scheduled command at once**. That is what
`ScheduleTest` guards — it asserts each entry's firing *instant* in UTC rather
than the expression in the file, so a rewrite that means the same moment stays
green and a change of three hours does not.

## Routing

- Implicit route model binding always preferred over manual `findOrFail()`
- Use scoped bindings for nested resources:

```php
Route::get('/proposals/{proposal}/analyses/{analysis}', ...)
    ->scopeBindings();
```

- Catch-all `Route::get('{post:slug}', ...)` must remain the **last** route in `web.php`

## Multi-tenancy — the global scope is not RLS

Isolation per organization has two independent layers, and they are easy to
mistake for one:

- `BelongsToOrganization` — a **global Eloquent scope**, in PHP. It adds
  `where organization_id = …` and stamps the column on create.
- The `tenant_isolation` **RLS policies**, in PostgreSQL. They read
  `current_setting('app.organization_id')`, which `Tenancy` sets with
  `set_config`, and they apply to reads, INSERT, UPDATE and DELETE alike.

`withoutGlobalScopes()` turns off the *first* one only. It has no effect
whatsoever on the policy — the database still filters, and the tables under RLS
are listed in `RowLevelSecurityTest::test_the_policies_exist_on_every_tenant_table`.
`users` is the deliberate exception; the full study is in the README, under
"Why `users` is left out".

### A `SECURITY DEFINER` function is a hole in the policy — keep it the size of the fact

Some reads genuinely cannot happen under RLS: the webhook has no organization
yet, and the support console has to see across all of them. The sanctioned
answer is a `SECURITY DEFINER` function created by the owning DB user in a
migration (`SET search_path = public, pg_temp`, always). There are eight today —
`whatsapp_account_organization_id`, `whatsapp_number_organization_id`,
`whatsapp_numbers_silent_since`, `whatsapp_accounts_expiring_before`,
`akop_organizations`, `akop_usage_totals`,
`akop_organization_invite_organization_id`,
`akop_conversation_share_organization_id` — and three rules keep them from
becoming a second, unpoliced data access layer:

- **Open one only where a policy actually blocks the read.** Not "it is
  convenient in SQL". The support console counts members per organization in
  plain Eloquent, because `users` is outside RLS and needs no door.
- **Return the narrowest fact that unblocks the caller.** An id, a list of ids,
  or an aggregate — never a row a policy would have withheld. Support seeing a
  *record* means entering that organization, where the ordinary policies apply
  to them as to anybody else.
- **SQL aggregates, PHP interprets.** Grouping millions of rows into dozens is
  what SQL is for; pivoting, labelling, ordering and totalling are not. Two
  reasons, and the second decides it: SQL has no tests and no types — and
  **a migration is write-once**, so a report shaped inside one means every
  future edit to a heading is a new migration with a `CREATE OR REPLACE`.
  `SupportConsoleService` is the reference for the split.

**The list is asserted, because nothing else notices a new one.**
`RowLevelSecurityTest::test_the_security_definer_functions_are_the_ones_meant_to_be`
compares the database against the eight above, and a sibling test checks that
each pins its `search_path` and is owned by the migrator rather than the
application user — a function owned by the application user runs *as* the
application user, so the policies apply to it and it returns the caller's own
rows, which reads as an empty database instead of a broken door.

**And the trap that made those tests necessary: `migrate:fresh` does not drop
functions.** `db:wipe` drops tables, views and types; routines survive. A
function removed from a migration therefore lingers in every database that ever
ran the old version, and rebuilding from scratch does not reveal it — the
opposite of every other schema object here: a `SECURITY DEFINER` hole, owned
by the role that bypasses RLS, that no migration creates and no code calls.
Removing one means writing the `DROP FUNCTION` migration; deleting the `CREATE`
is not enough.

The same survival bites the other way when a function *changes shape*: its old
version outlives `migrate:fresh`, and the earlier migration's `CREATE OR REPLACE`
then fails with "cannot change return type of existing function". So `akop:setup` and
the test harness run `TenantDatabase::dropRoutines()` before `migrate:fresh`.
That makes a local rebuild honest and **leaves production exactly as it was**:
nothing there runs a fresh migration, so the `DROP FUNCTION` rule above still
stands, and a function whose shape changes is dropped and created in the
migration that changes it.

### Anything running outside a request must enter the tenant itself

`SetCurrentOrganization` resolves the organization from `$request->user()`. A
queue worker, a scheduled command and a webhook handler have no request, so
`app.organization_id` is empty there — and an empty variable matches no policy.
The failure is **silent in the worst possible way**: a `find()` returns `null`
(reads as "the row was deleted") and an `update()` matches zero rows (reads as
"saved"). No exception, nothing in the log.

So a job carries the `organization_id` in its payload and enters the tenant —
never resolves it by loading a model first, which is the read the policy is
already blocking:

```php
public function __construct(
    public readonly int $organizationId,
    public readonly int $insightId,
) {}

public function handle(ConversationInsightService $service): void
{
    Tenancy::runFor($this->organizationId, fn () => $this->maybeRun($service));
}
```

**`Tenancy::runFor()` is the only sanctioned way in.** It is `Measured::as()` for
the tenant, and `TenancyContractTest` refuses a bare `useId()`/`forget()` pair
anywhere under `App\Jobs`. Two properties, and the second is the one a
hand-written `try/finally` gets wrong:

- **It always leaves.** `set_config` is session-scoped and does not roll back, so
  a tenant left standing is inherited by whatever the worker picks up next,
  which then reads and writes into the wrong organization.
- **It restores what it found, rather than clearing.** Entering a tenant nests in
  practice: a job may run inline (`sync`, or a chained command), and a `forget()`
  on the way out clears the tenant its *caller* is still standing in — every
  write after that point refused by the policy, silently, after the salesperson
  has already been told the work is on its way. The restore is what lets a
  caller like `HandleAssistantCommand::run()` trust its tenant after an inline
  job, with no re-assert of its own.

**`failed()` needs the same treatment, and no framework mechanism will do it for
you.** Marking a record as failed is an UPDATE, filtered exactly like everything
else. Job middleware is the obvious way to remove the repetition and **cannot**
reach here: `CallQueuedHandler::failed()` calls `$command->failed($e)` directly,
outside `dispatchThroughMiddleware()`. A middleware-based tenant would work in
`handle()`, do nothing in `failed()`, and leave the record on `processing` with
nothing raised anywhere.

A method that genuinely runs with no organization carries
`#[WithoutTenant('why')]`, and the set of them is asserted in full — an absence
is not reviewable, a list with reasons is. There are six today, across
`ProcessWhatsAppWebhook`, `SendOnboardingReply`,
`ImportWhatsAppBusinessAppData::failed()` and the retired
`BackfillStandingFacts::handle()`, which does nothing.

Three things back that up, and none of them replaces getting it right:

- **Forgetting is never silent.** `Tenancy::onMissingTenant()` in
  `AppServiceProvider` decides how loud, from
  `MissingTenantAction::forProcess()`: `Throw` outside production, so the
  `organization` global scope raises `MissingTenantException` instead of
  filtering nothing — and `Report` in production, where the exception goes to
  the log and the query is left to run. The split is by **audience**, not by
  environment, so `artisan tinker` raises in production too: a person is at the
  prompt, an empty collection is a wrong answer they will act on, and the
  concession `Report` makes — not turning a quiet bug into a 500 — has no
  customer there to spend it on. The scheduler and the worker keep `Report`,
  which is why it checks `runningConsoleCommand('tinker')` rather than
  `runningInConsole()`. That split is deliberate and is **not**
  the `Model::shouldBeStrict()` bargain. The value of the guard is the alert;
  raising is only how development delivers it. In production the query was
  already coming back empty before the guard existed, so raising there converts
  a quiet bug into a 500 for the customer — worse than the silence it replaces
  — while reporting changes nothing anybody sees and still tells us. Under
  `Report` a table is reported once per process: the scope runs on every query,
  and a loop over a thousand rows would otherwise make the alert the outage.
- **The escape hatch is the one already in use**: a read that is global on
  purpose drops the scope by name (`withoutGlobalScope('organization')`) and
  never reaches the guard. There is deliberately no second way out — two of them
  and the next author picks the one that means "silence this" over the one that
  means "this read is global".
- **The worker clears a leaked tenant between jobs**, on `Queue::looping`. Not
  `after`/`failing`/`exceptionOccurred`: those fire around *a job*, and under
  `sync` a job runs nested inside its caller's tenant — clearing there would
  reintroduce the exact bug the restore fixes. The check is a container lookup
  and only writes when something actually leaked, because `Looping` also fires on
  the passes where the queue is empty.

`AnalyzeConversationHistory`, `DeliverNextStep`, `ImportWhatsAppBusinessAppData`
and `SendAssistantDigest` all follow this shape — copy the nearest one rather than
inventing a variation. Two files legitimately do not: `RecordWhatsAppEvent` and
`RecordAssistantEvent` switch tenants per webhook entry inside a loop and clear
once at the end, which is the webhook's own shape; `CheckWhatsAppTokens` enters
each tenant through `Tenancy::runFor()` to name it and to find whom to warn. The webhook
is also the one case that cannot know its organization up front: it resolves the
WABA through a SECURITY DEFINER function, which is the only sanctioned way past a
policy.

Tests must reproduce this. `QUEUE_CONNECTION=sync` runs the job inside the
request that dispatched it, where a tenant is already set — a job tested that
way passes while being broken in production (`redis`). Call `Tenancy::forget()`
before invoking `handle()`, the way `SyncSmbAppDataTest` and
`AnalyzeConversationHistoryTest` do.

### A one-shot that has to touch every tenant is a migration, not a command

An `artisan` command runs with no request and therefore no tenant, so a plain
`UPDATE` over a table under RLS matches nothing. The failure is the worst
shape there is: outside production the guard raises, but in production
`MissingTenantAction::forProcess()` is `Report` — the query runs, matches zero
rows, and the command **exits 0 announcing a number**. It reads as "there was
nothing to do" against a database full of things to do.
There are two correct shapes, and the second is the default:

- **A command that must stay** iterates the organizations and enters each one:
  `foreach (DB::select('SELECT id FROM akop_organizations()') …)` wrapped in
  `Tenancy::runFor()`. Copy `RepriceUsageEvents::handle()`.
- **A genuine one-shot is a migration.** Migrations run on
  `pgsql_migrations`, the owner connection, which bypasses every policy —
  so the tenant question does not arise. It also deletes itself from the
  problem: there is no command left behind for somebody to run a second time,
  and no follow-up PR to remember.

Prefer a **positive** criterion for a backfill or a purge — "does this row
have the new shape" has one answer, while "does it carry any of these old
keys" has as many answers as the list has omissions.

## Three clocks — what may be stored, and what may not

Everything the app knows about a customer runs on one of three clocks, and the
bug this rule exists to prevent is mixing two of them into one artifact. The
mixed artifact then rots at the speed of its *fastest* field while looking, to
whoever reads it, exactly as authoritative as the day it was written.

- **Live.** What the database knows exactly — the open deal, its stage, what is
  on the agenda. Never generated, never cached, never a token. Read it.
- **Move.** What to do right now. A function of the customer's current state, so
  it is **never stored**: {@see App\Services\Customers\RecommendationService}
  caches it against a fingerprint of that state, and a new message changes the
  fingerprint, which misses, which recomputes.
- **Memory.** Who this person is and what they want. Slow enough to store, and
  the only one of the three that may be.

The test that assigns a field, applied only to what a *model* writes:
**"would this still be true in three months?"** If not, it is not memory.
Anything the database already knows exactly is Live and belongs to neither
generated artifact — that is what makes it safe to delete a generated field
rather than merely stop rendering it.

The failure it prevents: a stored document carrying a summary (memory) beside
a next action (a move) reads a deal decided in March as a next move in
September — produced unconditionally, with no way to say the right answer is to
leave the customer alone. That is why "Quem é o cliente" is the conversation
read (memory) and the move is the recommendation (never stored), with nothing
generated holding both.

**A generated artifact never states current state.** If a model is describing
something a `SELECT` could answer, the wrong component is answering.

## The home asks; it does not act — yet

"Para decidir hoje" (`App\Services\FollowUpQueue`, drawn by
`x-profile.follow-ups`) asks the salesperson one question per customer that went
cold: a task or a promise past its day, a deal past its stage's
`stale_after_days`, a negotiation a week without a word. Four rules hold it up:

- **The question is Live, the answer is stored.** Every signal is a `SELECT`
  read on each load; nothing about it is generated or kept. What is kept is that
  somebody was asked and what they pressed — `follow_up_answers`, one row per
  answer, under RLS. That row is also what quiets the question
  (`FollowUpAction::quietUntil()`), for whoever gave it and only for the reasons
  that were on the card (`reasons`, `signal:subject_id`): without it, an answer
  that changed nothing on record would bring the same question straight back.
- **There is one definition of "this question still holds"**,
  `FollowUpQueue::reasonsFor()`. An answer is applied only when its reason is
  still in it (`AnswerFollowUp`, with the subject locked), and only by the
  customer's own seller; otherwise "Isso já mudou". A second, looser copy of
  the rules is how "Não fechou" turns a won deal into a lost one.
- **The home never spends a model call by being opened.** The message on a card
  is the recommendation's, read from its cache. Without one the card offers
  "Escrever a mensagem", which is the consent, under the same `ai-analysis`
  allowance as the customer screen's "Avaliar". A reading that says "esperar"
  or "com o cliente", bought by either button, is recorded as an answer
  (`RecordWait`, `FollowUpAction::Wait`) for the customer's seller, so it
  outlasts the half-hour cache; it is never written on a page load.
- **"Sim, abrir no WhatsApp" opens the seller's own app with the text in it.**
  The seller sends it, natively and for free. AKOP Pro sending on their behalf
  would be a billed Cloud API message, and it is a product decision that has not
  been taken.
- **Every answer can be taken back**, which is why none of them asks for
  confirmation. `undo` holds what the answer replaced, `UndoFollowUpAnswer` puts
  back only what still reads the way the answer left it, and the row stays with
  `undone_at`: a misclick is information about the buttons.

`Deal::scopePastItsStage()` is the one definition of a stale deal, shared with
the morning "fechou?" (`AskDealClosing`). `php artisan akop:follow-up-report`
counts the answers per kind of question — accepted, put off, dismissed, undone,
and the readings' "esperar" in a column of its own, since nobody pressed it —
which is the evidence for letting any of these questions become an action AKOP
Pro takes by itself.

## Highlights — what stood out, checked against what was said

"Destaques" ("Atenção", "Decisão", "A favor", "Prazo") are a fourth answer
of the conversation scan (`PendingRequestService`), in the same model call as
tasks, promises and the deal — no call of their own. `conversation_highlights`
stores them, one row per message and kind, and the rules:

- **The list is closed** (`HighlightKind`). The model picks the kind; the label,
  the colour and how long it stays current (`freshForDays()`) are PHP's.
- **Nothing is written that PHP cannot stand behind.** The quote must be in the
  message it cites, word for word, at least three words or a whole clause, and
  with no "não" against it (`ConversationHighlight::quotes()`) — a substring is
  not a quote: "achei caro" is inside "Não achei caro". The message must be the
  customer's — or, for "Decisão" only, the salesperson's own call note
  (`quotableFrom()`, the owner's decision of 2026-11-05). Never the
  salesperson's WhatsApp message. A "Prazo" gets its day
  from `Moment`, never from the model, counted from the day the message was
  sent.
- **Stored, because it is dated.** "On this day the customer said this" is
  still true in three months; its relevance is decided on read
  (`scopeCurrent()`) — counted back from the customer's **last** message, so
  what they said before going quiet stays in view through the silence, under a
  ceiling from today. A later reading can mark one `resolved_at`, and only by
  naming a newer message of the customer's (`resolved_by_interaction_id`). "Não é
  isso" soft-deletes, and the row it leaves is what stops the next pass writing
  the same thing again.
- **The line is the model's; the words are the message's.** `text` shows
  wherever the customer does, as a task's description does. `quote` shows only
  through `quoteVisibleTo()`: to whoever may read the message, and only while
  the message still says it.
- **They are the only answer to "what did they push back on", for the prompts
  as much as the screens.** `Dossier` carries the current ones (the newest
  four per kind, with the quote — a prompt is a model input) and the
  assistant's conversation summary lists them (one per kind, the line and the
  day, never the quote).
- **"O que quer" and "Alçada / restrição" are retired, and come back only
  after a precision audit on real conversations.** An audit of them found 4 of
  40 right (docs-and-specs/customer-ficha.md, "The audit"). The enum keeps the
  cases for refused rows; the scan refuses
  both and the prompts and the home leave out any that remain. A synthetic eval
  passed 39/39 against that 10%, so it does not count as the audit, and neither
  does widening a prompt after one missed example.
  The rolling read (`ConversationInsightService`) keeps no `objections` list of
  its own: one would be unchecked, undated and carried forward forever, and
  with the prompts reading it while the screens read highlights, a "Não é isso"
  would leave every prompt still saying it.
- **"Não é isso" moves the recommendation's cache key**
  (`onlyTrashed()->max('deleted_at')`), and nothing else about highlights
  does: the scan writes them after the message the reading already saw, and a
  key moving then would drop a paid reading from the home's card.

Whatever shows or prompts the summary reads `latestReadConversationInsight`,
never `latestConversationInsight`: the second is the newest row whatever its
state, and for twenty minutes after each message worth reading that is an
empty `pending` one; a failed read is one with null content. Read as the
summary, it makes the assistant answer "falta de histórico", the customer page
spin on "Lendo o histórico…" over a summary on record, and a failure read as
"Ainda não há histórico suficiente". The newest row is only the panel's
*status* — what it polls on and the one-line "Atualizando…" / "falhou" above
the summary it keeps showing.

## Usage metering — what each organization costs

`usage_events` is one row per billable act — an AI call or an outbound WhatsApp
message — under RLS like any tenant table.

- **The meter is a listener, not instrumentation.** `App\Listeners\RecordAiUsage`
  hears `laravel/ai`'s `AgentPrompted` / `TranscriptionGenerated`, which carry
  the provider's real token counts — cost is *measured*, never estimated from
  character counts. `App\Listeners\RecordWhatsAppUsage` hears
  `WhatsAppMessageSent`, fired at the bottom of `SendWhatsAppMessage::handle()`
  and `SendWhatsAppTemplate::handle()` — the two points a request actually
  leaves for Meta, and **after** the failure check, because a refused send is
  not billed and counting it would report spend that never happened. A seventh
  feature or a new send path is covered without anybody remembering to add it.
- **Wrap every model call and every send in `Measured::as(UsageFeature::X,
  fn () => …)`.** The event knows the model, the tokens and the message id but
  not *why* the call was made, and that is what a per-feature report is about.
  It is scoped with a `finally` for the same reason `Tenancy::forget()` exists:
  a leaked value on a long-lived worker would bill the next job's calls to the
  previous job's feature.
- **…and pass `owner:`, whose work it is.** `usage_events.user_id` is whoever
  asked, and otherwise the owner: the customer's seller for a reading of that
  customer, the seller a notice goes to, the line's owner for a message on it.
  Whoever asked comes from a signed-in request, carried into every job it
  dispatches (`Measured::carryIntoJobs()`), or from `Measured::by()` where a
  job knows it, as the assistant does for the seller who wrote. A call with no
  owner, run by a worker, writes a row with no user, and that history cannot be
  backfilled. `UsageOwnerContractTest` refuses one unless its file says why.
- **Both halves share that one channel, so each listener refuses the other's
  work.** `UsageFeature::whatsappCategory()` returns null for an AI feature and
  `RecordAiUsage` drops any feature whose `kind()` is not `AiCall`. Without
  that, a conversation read still in scope when a message goes out labels the
  message an AI call — and moves a cost off the organization that incurred it.
- **The meter must never break the call it measures.** A listener that throws
  propagates into the middle of `$agent->prompt(...)`, or of a send. Everything
  inside runs in `rescue()` — a failed write costs a row, never the reading and
  never the notice.
- **Cost is frozen at write time, in integer micro-units of the row's
  `currency`, with a `price_version`.** Prices move; a report that recalculated history against
  today's table would silently restate last month, and nobody could tell a usage
  change from a price change. Micros because the cheapest call (the assistant's
  classifier) costs ~1,500 of them — in cents it rounds to zero. `cost_micros`
  NULL means *unpriced* (model absent from the table), which is not the same
  fact as free, and `SUM()` skips it rather than under-reporting.
- **Two currencies, never converted.** AI is billed in USD; Meta invoices a
  Brazilian WABA in BRL, so WhatsApp rows are `BRL` and say so. There is no
  exchange rate anywhere, on purpose — it would be a number nobody chose in every
  report. `Money::sumByCurrency()` adds within a currency and never across.
- **`payer` keeps two different people's money apart.** AKOP pays the model
  provider and whatever the assistant sends from its own number; an organization
  pays Meta for traffic through its own WABA. The console shows both and never
  adds them — a single total mixing them is nobody's invoice.
- Prices live in `config/akop.php` (`usage.ai_prices` in dollars,
  `usage.whatsapp_prices` in reais), written in the currency they are charged in
  so they diff by eye against the published tables.
  **Verify against the source before changing a number** —
  <https://platform.claude.com/docs/en/about-claude/pricing> for the models, and
  Meta's rate card for WhatsApp. A bundled or remembered price table goes stale.
- **A price that is zero because something is free for a while needs a test
  dated to when it stops.** `WhatsAppPricing::SERVICE_MESSAGES_BILLED_FROM`
  marks the day Meta bills a free-form reply inside the 24h window, and
  `UsagePricesTest::test_the_service_price_stops_being_zero_once_meta_starts_charging`
  refuses a zero `service` price past it. A comment would not catch it — the
  failure looks like a quiet month.
- **The first 1,000 service messages a number sends in a month are free, and
  the count lives outside RLS.** `ServiceAllowance` keeps it in
  `whatsapp_service_counters`, one row per phone number per month, because
  AKOP's assistant answers every organization from one number and a count under
  `tenant_isolation` would hand each organization a fresh allowance. It is bumped
  in the same transaction as the usage row. Utility templates never draw on it.
- **What is metered is what left through AKOP Pro, not an organization's
  WhatsApp bill.** Under Coexistence most of a salesperson's traffic is typed
  in the native app: it never touches the Cloud API's send endpoint, Meta does
  not bill it, and it reaches us only as `smb_message_echoes`. Counting those
  would invent a cost nobody pays.

`AiUsageMeterTest` dispatches the events directly rather than driving a faked
agent: `laravel/ai`'s fake gateway returns an empty `Usage`, so a test written
against it would assert everything is free and stay green whatever the
arithmetic did. The fake proves the wiring instead — a job driven against a
faked agent, asserting that a `usage_events` row carrying the feature exists.
`WhatsAppUsageMeterTest` makes the opposite choice and drives the real send
actions, because there the wiring *is* the risk: which of the three send paths
a message took is what decides the payer.

### The support console reads across tenants through a function, never around RLS

`/superadmin` answers "what did every organization cost this month", which is
exactly the question RLS refuses — a plain query returns the support agent's own
organization and returns it without complaining. The database's whole part is
two thin `SECURITY DEFINER` functions (`akop_organizations`,
`akop_usage_totals`) built to the rules above; everything the report *does* with
those rows lives in `App\Services\SupportConsoleService`. Two more things hold
it up:

- **`OrganizationUsage` has no `total()`.** AKOP's cost and the organization's
  own consumption are separate readonly properties, so adding them is something
  a caller writes out by hand, in full view — not what a `SUM(cost_micros)`
  hands it by default. (The enforced invariant is on the screen, asserted with
  `assertDontSee`; the missing method is a guardrail, not a guarantee.)
- **No route model binding on the organization.** Binding runs under RLS and
  would resolve only the reader's own organization, 404ing on every other one —
  the route takes a bare `{organizationId}`.

## Superadmin — AKOP Pro's own support role

`users.is_superadmin` plus an e-mail on `config('akop.superadmin_domains')`,
**both**, checked in `User::isSuperadmin()` and reachable as the `superadmin`
gate. It has nothing to do with `UserRole`, which describes a position inside a
customer's organization.

The order is the whole design, and reversing it is the bug it exists to prevent:

- **The flag is the identity**, written only by `php artisan akop:superadmin`
  and deliberately absent from `User::$fillable`, so no `update()` anywhere can
  reach it. A support role that can be granted through the app is a support role
  that can be granted by whoever gets into the app.
- **The domain is a second condition, never the first.** An e-mail here is
  self-editable and unverified (`ProfileUpdateRequest`; `MustVerifyEmail` is
  commented out on the model), so a role derived from `@akop.pro` would be
  granted by renaming yourself. What the domain buys is that a flag left on
  somebody who has left stops working when the address does.

### Support mode — the agent stays themselves

Entering a customer's organization (`SupportSession`) changes **which
organization the request is for**, and nothing else. Nobody is signed in as a
customer's salesperson, so everything written during a visit carries the support
agent's own `user_id`. Impersonation would forge the customer's record — a task
opened while helping would appear in their history as their own salesperson's.

Policies ask `User::actsFor($organizationId)`, one method rather than a
condition repeated in seven files: a policy that forgot the support half would
refuse support silently, and one that reversed it would grant every organization
at once. **Reach comes from the visit, never from the role** — a superadmin who
has entered nothing has no more access than anybody else.

Four fuses, and every one is checked on **each request**, never only at the
door:

- **The agent's own password**, confirmed per entry (`EnterOrganizationRequest`)
  — not Laravel's `password.confirm`, whose three-hour window would let a second
  organization be entered without asking.
- **A fixed time-box** that activity does not extend. A visit that can be kept
  open by working in it is not time-boxed.
- **The gate, re-read every request.** `akop:superadmin --revoke` ends a visit
  already in flight, with nobody hunting for the session.
- **Read-only until writing is unlocked**, as a separate, separately-logged act.

`GuardSupportSession` sits on the `web` group rather than on routes — a rule
listed per controller is a rule the next controller does not have. It also holds
the list of things refused *throughout* a visit, writes enabled or not:
connecting WhatsApp, setting anybody's password, creating or removing members.

`superadmin_audit_log` is **outside RLS** — it is AKOP Pro's record, not the
tenant's, and one the entered organization could filter would vanish exactly
when it matters. It stores the **keys** of what was submitted and never the
values: the table is unfiltered and read by staff, so values would copy customer
data out of the tenant that owns it. `/superadmin/registro` reads it grouped by
`visit_id` — an identity stamped at entry rather than inferred from the actor
and the clock, because that inference breaks precisely when two agents are
inside one organization at once.

It is append-only but not endless: `superadmin:prune-audit-log` runs daily and
forgets what `akop.audit_retention_months` (24) has passed. Three things about
that are load-bearing:

- **The unit is the visit, not the row.** The cutoff is on each visit's *last*
  event (`max(created_at)` grouped by `visit_id`), never on each row's own. A
  visit straddling the boundary would lose its `enter` line, and `Visit` reads
  the actor, the organization and the start from `events->first()` — so the
  remainder does not read as a partial visit, it reads as a *different* one, by
  whoever acted next. Same reason `SupportAuditService` paginates visits.
- **`audit_retention_floor_months` guards the number above it.** A 2 typed where
  24 was meant is the one failure here with no symptom: the command succeeds,
  reports a large number, and leaves a record that reads like a quiet quarter.
  It refuses below the floor instead of obeying.
- **The screen states the window.** `summary()` counts what is left, so after a
  purge the totals shrink with nothing to explain why and a forgotten period
  becomes indistinguishable from one nobody visited. `/superadmin/registro`
  prints the retention and the cutoff date.

No `Tenancy::useId()` in the command, though it runs from the scheduler with no
request — the table is outside RLS, so there is no policy to satisfy. Setting one
here would be wrong rather than missing.

Two things not to undo:

- **`/superadmin` carries `EnsureSuperadmin` *instead of* `auth`, not on top of
  it.** `auth` redirects a guest to the login page, and a redirect is an answer:
  it says something exists there. The middleware requires a user *and* the gate,
  and answers **404** — not 403, which also confirms the area exists. Listing
  `auth` first does not help: `Authenticate` is in the framework's priority list
  and is sorted ahead of ours regardless.
- **No `Gate::before` returning true for superadmins.** That grants every
  ability in the app, including the policies keeping one organization out of
  another's records. Support acts by *entering* an organization — never by
  outranking the policies.

`SuperadminAccessTest` holds all of it, including the two halves separately: a
check reading only the flag passes every test written against the domain, and
the reverse.

## Passwords — only their owner ever sets one

Nobody but the account holder chooses their password, and a password is
optional: every account is created from a handset and signs in from it. There
are exactly three ways one gets set, and an administrator appears in none of
them:

| Flow | Route | Proves what |
|---|---|---|
| Invitation / setup link | `invitation.store` (signed) | they hold the inbox the link went to |
| Reset | `password.update` (token) | same |
| Change | `profile.password.update` | they know the current password |

The signed link reaches a person one way: the *Receber link para criar senha*
an account without a password asks for from its own profile
(`SendPasswordSetupLink`, to a verified address). Nobody is added to a team by
e-mail, so no invitation carries it.

**Every account is created with no password at all.** `users.password` is
nullable. Two things follow from that and should not be reimplemented:

- the signed link is **single-use** for free: accepting fills the password, and
  a filled password (`hasAcceptedInvitation()`) is what a second visit runs into;
- an account with no password cannot sign in with one, which is framework
  behaviour rather than a check of ours — `EloquentUserProvider::validateCredentials()`
  refuses a null stored hash.

### Mail to a person goes to `mailableAddress()`, never to `$user`

`users.email` is optional, and an address counts only once it is verified: with
the handset as identity it is something anybody holding the phone can type, and
a recovery link — or any credential — mailed to one nobody proved hands the
account to whoever typed it. So a send to a user is
`Mail::to($user->mailableAddress())`, skipped when that is null — never
`Mail::to($user)` or `$user->email`, which go out regardless and stay green in a
suite whose factory verifies every address.

`MailRecipientContractTest` refuses the second form under `app/` unless the send
is on its excused list with a reason (the verification code, the change notice,
staff alerts). The
address itself changes only through `VerifyEmailAddress`, whose code is answered
from inside the account and nowhere else — see the README, "The e-mail is
optional, and counts only once verified".

### An address is stored lowercase and submitted however it was typed

`User`'s e-mail mutator normalizes what is assigned to a *model*; it cannot
touch what goes into a *query's bindings*. So every lookup by address —
`Auth::validate()`, the password broker, the join and invitation lookups — compares the raw
submission against a lowercase column with a `where` that knows nothing about
case, and `NormalizesEmail` on the form request is the one place that closes it.

The trait covers both sides. The **write** side is where a `unique` rule
compares the submitted value against the column. The **read** side is the half
with no symptom: recovery answers `passwords.sent` whether or not an account
matched, on purpose, so without the trait `Recuperar senha` typed with one
capital letter reports success and sends nothing — and a test submitting
`$user->email`, already lowercase, is the one casing that can never see it.

`EmailNormalizationContractTest` refuses a request carrying an `email` rule
that neither uses the trait nor is named in its excused list with a reason. The
two excused today are a *customer's* e-mail, which is contact data shown back as
typed and is not the key anything is found by.

Changing a password must also close what the old one opened, and so must a reset,
a change of handset, unpairing and *Sair dos outros dispositivos*. All of them
pull one lever, `App\Actions\Auth\RevokeSessions`, and none of them may use
`Auth::logoutOtherDevices()` instead: it needs a password to rewrite, so it does
nothing for an account without one, and it leaves the other browsers' "lembrar de
mim" cookies alone.

`RevokeSessions` writes two things, one per way back in: `sessions_revoked_at`
(the sessions) and a rotated `remember_token` (the cookies, which would otherwise
sign a dropped browser straight back in under a fresh stamp).
`App\Http\Middleware\EndRevokedSessions` drops any session
signed in before that column; `App\Listeners\StampSessionSignIn` writes the
sign-in time on `Login`, which is the one event every sign-in fires, the
remember-me cookie included. Three things that are easy to undo by accident:

- **A session with no stamp counts as old once the column is set.** Every session
  from before the lever existed has none, and letting those through would keep
  exactly the sessions nobody accounted for. `actingAs()` fires no `Login`, so a
  test that revokes and then expects a session to survive must sign it in
  through `exceptThisBrowser()` or the guard's `login()`.
- **The column keeps microseconds**, through `User::sessionsRevokedAt()` rather
  than a `datetime` cast, whose `Y-m-d H:i:s` would let a session signed in a
  fraction of a second before the revocation compare equal and survive.
- **`exceptThisBrowser()` keeps the browser by signing it in again**, which is
  what writes a later stamp and re-issues its cookie under the rotated token. It
  belongs only on a web request.

`App\Http\Middleware\AuthenticateWebSession` still drops a session whose password
hash went stale, for a password written by a path that does not revoke; it
subclasses Laravel's `AuthenticateSession` only to skip itself when the default
guard is not `web`, since the parent's `viaRemember()` has no meaning off the
session guard. `EndRevokedSessions` skips itself the same way.

### Every way in starts at a handset, and none sets a password

| Entry point | What it proves | Where a password could come from |
|---|---|---|
| `ENTRAR` on WhatsApp (`AdvanceWhatsappOnboarding`) | possession of a handset | nowhere at sign-up — the profile's setup link, if ever |
| `ENTRAR <código>` — what `/entrar/{code}` sends | the same, plus a live team link | the same |

The welcome that ends the WhatsApp sign-up and the reply to a `LOGIN` code
carry a one-time sign-in link (`MagicLoginLink`): fifteen minutes, single use,
the GET only shows a button and the POST redeems, refused for an unpaired
handset, the hardened mode, or a token issued before `ENCERRAR`, and announced
with `ENCERRAR`. It is a bearer credential in a forwardable thread —
each of those limits is what keeps it acceptable, and `MagicLoginLinkTest` holds
every one. Do not lengthen it, let the GET sign in, or mint it from a third
message. The reply to `LOGIN` exists so a person whose tab is in a browser they
cannot get back to is not stuck in WhatsApp; it is sent once, off the
`Cache::add` that records the answer, never for the hardened mode, and the tab
completing announces nothing because the reply already did.

No route creates an account from an e-mail address — no web sign-up, no join
form, no "add member" on the team screen
(`AuthenticationTest::test_no_route_creates_an_account_from_an_address`).
`/entrar/{code}` is a page whose only action is the WhatsApp link: it creates
nothing and signs nobody in, so the code alone never yields a session.

Three more things hold the join link specifically, and all three are about what
a bearer credential is *unable* to do rather than about it going stale:

- **It cannot confer authority.** `JoinOrganization` hard-codes
  `UserRole::Salesperson`; there is deliberately no `role` column on
  `organization_invites`, because a stored role makes "whoever holds the URL
  becomes an administrator" one bad afternoon away.
- **It rotates rather than expires.** `IssueJoinLink` revokes as it issues, in
  one transaction, so there is never a moment with two live codes — two would
  make revoking the first feel like it did nothing.
- **It resolves through a `SECURITY DEFINER` function**, because the visitor has
  no tenant and `organization_invites` is under RLS. The function returns an
  organization id and nothing else; the state (live/revoked) is read back
  *inside* the tenant, which is what lets the page say "this link was replaced"
  instead of "invalid".

### A change of organization joins first and removes second

`ENTRAR <código>` from a number that already has an account is a request to move
(`RequestOrganizationMove`); `TROCAR` carries it out (`MoveToOrganization`). Three
things hold it, and each fails quietly if undone:

- **The order.** The new account is created and the handset bound to it before the
  old row is retired, so a failure leaves two accounts, never zero. A link never
  moves anybody by itself — `JoinOrganization` still refuses an address that has
  an account; the move happens only through the confirmed `TROCAR`.
- **`RemoveMember::retireLastMember()` is the only way to empty an organization**,
  and only the move calls it. The team screen's last-administrator guard stays
  exactly as it was.
- **A `TROCAR` is recorded under the account the handset belongs to afterwards.**
  The redelivery guard reads `assistant_messages` under RLS, the unique index on
  `wa_message_id` does not; recorded under the old account, a redelivery would
  miss the guard and break on the index — and inside a test's transaction that
  waits forever instead of failing.

### Sign-up over WhatsApp bends the silence rule, narrowly

`RecordAssistantEvent` answers an unrecognized number with nothing, because an
auto-responder is a spam amplifier carrying our name and our quality rating.
Sign-up cannot be silent, so the opening is narrowed rather than removed:
**`ENTRAR` is the second thing an unrecognized number may send**, next to
`PAREAR`. It arrives prefilled from a `wa.me?text=` link, so the person taps and
sends and never types a keyword — what it buys is that learning the number is
not enough to make AKOP Pro emit anything.

Everything else still gets silence, bar one hint per handset per day, under a
global daily cap, switchable off from the environment
(`akop.onboarding.cold_reply`). Three further ceilings bound a conversation that
*has* started: three unusable answers and it stops, six hours and it goes stale,
and a redelivered `wa_message_id` short-circuits before anything runs twice.

The script is **deterministic — no classifier anywhere on this path**. The
assistant pays a model to read free text because a salesperson's question has
unbounded shape; "what is your name" does not, and a model here would be a paid
call per step between a stranger and an account.

`whatsapp_onboardings` is **outside RLS**, and it is the strongest case in the
application for it: for most of its life the row predates the organization it
will create, so `organization_id` is not merely unset — a nullable column under
`tenant_isolation` would be invisible to the very process writing it, and the
sign-up would fail by reading its own state back as absent.

Its `replies_sent` column is a cost meter that exists because the ordinary one
cannot reach here: `usage_events` needs an organization and there is none yet.
Every reply is billed at the service rate, and this column is the only place
that cost can be counted before an organization exists.

### Meta's Embedded Signup renews; it connects nothing new

A new number connects through the direct connection, a WhatsApp Business app and a personal
WhatsApp the same way (owner, 2026-11-28): Meta's popup asked for a Facebook
login, and that is where sellers gave up. What is left of Embedded Signup is
renewing a line already connected through Coexistence, and three things hold
that — keep them:

- **The server refuses a new number**, not just the screens:
  `ConnectWhatsappAccount::guardOnlyRenewals()` runs beside the handset guard,
  before anything is kept. A renewal is a WABA on record or the handset being a
  line the organization already reads. The superadmin is the one exception, for
  the App Review evidence screen on AKOP Pro's own organization.
- **Renewing needs a session** (`WhatsappAccountPolicy::renew`: an administrator,
  or the line's own holder). There is no signed, loginless door: every account
  signs in from its handset, so nobody renewing is without one.
- **A stop of the direct connection is a screen.** With it the only way in, the setup flow
  reads `FleetState` and says the connection is paused rather than falling back
  to Meta.

### The business line is the login handset — refused, never bound

A Coexistence connection must be the connecting person's own login handset.
`ConnectWhatsappAccount::guardTheLineIsTheLoginHandset()` checks it between the
reads from Meta and the first write, so a refusal keeps nothing and spends no
import window. Two things not to undo:

- **Never bind the login number from a connection.** Binding there assumes the
  line and the handset are the same phone, and the day they are not it rewrites
  the person's login in silence. The equality is enforced, so binding again can
  only repeat what is true — or, through a bug, undo it.
- **Do not gate the check on `isCoexistence()`.** That flag is read from a payload
  the browser sends, and every connection this product makes is a Coexistence one
  (`featureType: whatsapp_business_app_onboarding`); a request leaving the session
  out would otherwise skip the rule.

The other direction is the one that gives a line its owner, and it has one
answer: **a line belongs to the member whose verified login handset it is.**
`whatsapp_numbers.user_id` becomes `interactions.user_id` on every message
through that line, and that column decides who reads the message's words
(`Interaction::textVisibleTo()`, see "A WhatsApp message's words are its line
owner's" above). So:

- **No person chooses a line's owner.** There is no reassignment screen: one
  lets an administrator assign themselves a colleague's conversations.
  `OrganizationManagementTest::test_no_route_sets_a_numbers_owner` refuses a
  write route over numbers.
- **Pairing claims the line** (`PairSellerNumber::bind()`), and connecting or the
  webhook creating a number asks the same question from the other side
  (`WhatsappNumber::handsetHolder()`). Never the connector by default: a WABA can
  carry other people's lines, and the guard above proves only one is theirs.
- **A message on a line with no owner has none.** The connector fallback in
  `RecordWhatsAppEvent::userId()` is for the *customer's* assignment only.

### The second factor is inbound, and that is a cost decision

`ChallengeWhatsappLogin::issue()` — the hardened mode, password first — shows a
code on screen and waits for the person to send it from their own handset.
**Nothing is ever sent outbound** on that path, which is why the factor costs
nothing: the browser is
polling, the screen advancing is the confirmation, and a wrong code gets the
same silence a wrong pairing code gets. An outbound OTP would be an
AUTHENTICATION template — billed on every attempt, needing its own Meta
approval, and forcing `WhatsAppCategory::Authentication` into existence, which
this codebase leaves out on purpose.

Four things carry it:

- **The code alone is not enough.** It must arrive from the handset already
  paired to that account, or somebody who reads the code off a screen could
  finish the login from their own phone.
- **`Auth::validate()`, never `attempt()`.** A correct password must not produce
  a session for an account carrying a factor; signing them in first leaves the
  factor as something to undo, one early `return` from being skipped.
- **Unpairing turns it off in effect.** A factor outliving the handset able to
  answer it is a lockout with no way out but support — and it is not a way
  around anything, since unpairing is behind a session.
- **Unpairing is refused when nothing else would let the person in.** An account
  with no password and no confirmed address (`User::hasWayInWithoutHandset()`)
  has the handset as its only way in; taking it away leaves a login nobody can
  finish, and sign-up over WhatsApp would make a *new* account rather than hand
  back the old one. `ProfileController::destroyWhatsappPairing` refuses and the
  profile shows why instead of the button — both halves, because the button is
  only a courtesy.

Recovery answers the same thing whether the account exists or not
(`ForgotPasswordController`) — including the throttled case, which only ever
happens to an address that exists. A differing status or message is account
enumeration.

### Changing the handset takes more than a session or a code

Whoever holds the handset holds the account. Keep all three:

- **Disconnecting it, issuing a pairing code and turning the hardened mode off
  take the current password** when the account has one
  (`ConfirmsCurrentPassword`). A new request that weakens how an account is
  signed into uses the trait, and its route joins `throttle:5,1,password-check`:
  one counter, or each route is five more guesses a minute.
- **`PAREAR` never takes a number from another live account by itself.** The
  handset is asked and `TRANSFERIR` answers (`TransferSellerNumber`). `claim()`
  does take it, so it runs only after the webhook has checked or the handset
  has answered.
- **The owner is told by mail** (`AnnounceHandsetChange`), after the commit, and
  only at a verified address. Never over WhatsApp (owner, 2026-12-07).

`HandsetTakeoverTest` holds them.

### Signing in from the handset is the default, and it gives something up

"Entrar com WhatsApp" (`ChallengeWhatsappLogin::open()`) opens a code that names
**no account**; whoever answers it from a verified handset is who comes in, with
`remember` on. The hardened mode above — password first, handset second — is
the other mode of the same action and is untouched. The unbound one is a
device-code flow: a relayed code (somebody persuaded to tap a prefilled `LOGIN`)
signs the attacker in, and so does a recycled number. Nothing designs that away
while the handset is the only proof; what answers it, and must not be undone:

- **Every handset sign-in is announced on the handset** (`SendAccessNotice`,
  billed to AKOP under `UsageFeature::AccessNotice`) with the word that ends it.
  `ENCERRAR` (`EndSessionsFromHandset`) pulls `RevokeSessions` for the sender.
  **Not `sair`**: `Shortcuts` maps it to `AssistantIntent::Stop`, and reusing it
  would sign out people who meant to mute.
- **A hardened account is never signed in this way.** It answers, the poll
  spends the challenge and sends the page to the password form. Without that the
  button is a way around the password for everybody who turned the mode on —
  which is also why the mode cannot be turned on without a password.
- **The sender is resolved by `User::forWhatsappNumber()` and nothing else**, the
  first answer wins (`Cache::add`), and answering is throttled per **sending
  handset** and silent past the ceiling — a guessed live code would sign the
  victim's browser into the guesser's account, so the guesser is the one to slow
  down.
- **The browser never names an account**, so there is no number field and the
  page says what silence means the same way to everybody.

A password stays optional and is still only ever chosen through a signed link:
an account without one asks for it from the profile (`SendPasswordSetupLink`),
and the link is the invitation's, so the table at the head of this section
keeps its flows.

### Signed URLs are credentials

The signed password link (`invitation.create`) is authorized by its signature
and nothing else: route model binding on that route runs with no tenant, and
the global scope adds no constraint without one, so unsigned it would resolve
any user by id. Both verbs share the URI and the form posts to
`request()->fullUrl()` — `current()` drops the signature.

Because the signature lives in the query string and pages import fonts from a
third-party origin, `App\Http\Middleware\SetSecurityHeaders` states the policy
instead of trusting the browser's default. Error responses that unwind past the
middleware are stamped by the `Exceptions::respond()` hook in `bootstrap/app.php`.

A signature cannot be revoked. The one way to take a live invitation back is to
remove the member — binding excludes soft-deleted users, which kills the link.

## Security

- No JavaScript in a view: no inline `<script>`, no `onclick=`. The content security
  policy (`SetSecurityHeaders`) does not run it, and nothing but the browser's
  console says so. A new outside origin is added to that middleware
- Every model must define `$fillable` — no `$guarded = []` shortcuts
- Every controller action that mutates data must call `$this->authorize()` or use a Policy
- Validate all input via Form Request classes — no inline `$request->validate()` in controllers:

```php
class StoreProposalRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'content' => ['required', 'string'],
        ];
    }
}
```

- Use array notation for validation rules (never pipe strings):

```php
// ✅
'email' => ['required', 'email', 'unique:users']

// ❌
'email' => 'required|email|unique:users'
```

## Caching

- `Cache::flexible()` for stale-while-revalidate (serve stale, refresh in background);
  `Cache::memo()` for per-request memoization of repeated identical calls
- Never cache inside a loop — cache the full result set, then iterate

**`Cache::flexible()` does not lock a cold miss.** `Repository::flexible()`
takes a lock only on the *stale-refresh* branch; when the key is absent it
calls the callback immediately, so every concurrent caller runs it. That is
harmless for a query and expensive for a model call — two people asking about
the same customer within the same few seconds pay twice and get two answers.
Where the callback costs money, pair it with an in-flight marker, which is a
different question ("is somebody already computing this?") and needs the
atomicity `add()` has and `has()`/`put()` does not:

```php
if (! Cache::add("recommendation:inflight:{$key}", true, 180)) {
    return $alreadyRunningReply;
}
```

Key the marker off the same fingerprint as the value, so it expires when the
state it describes moves rather than on a clock of its own.

## Queue & Jobs

- `retry_after` in `config/queue.php` must always be greater than the job's `$timeout`
- Exponential backoff: `public function backoff(): array { return [10, 30, 60]; }`
- `ShouldDispatchAfterCommit` on anything dispatched inside a transaction — jobs and
  events alike; `->afterCommit()` for mail

### A new job's `$timeout` is not a number it gets to choose alone

Three settings in three files have to agree, and `QueueConfigurationTest` is what
notices when they stop:

- **`retry_after` > the job's `$timeout`.** Under it, the broker hands a job that
  is still running to a second worker — the work happens twice and, for an AI
  call, is billed twice, with no error anywhere.
- **`stopwaitsecs` > the slowest job its lane can pick up**, in
  `deploy/supervisor/akop-pro-queue.conf`. Under it, a deploy SIGKILLs the job
  mid-flight: no `failed()`, no `failed_jobs` row, the record stuck on
  `processing`.
- **The queue it dispatches to has to be drained by some program** in that same
  file. A job pointed at a lane nobody consumes dispatches fine and sits in Redis
  forever.

Raising a `$timeout` past 220s means editing the supervisor config in the same
commit. **Default to leaving the queue alone** — `default` is where almost
everything belongs. `webhooks` exists for one reason: `ProcessWhatsAppWebhook`
is the only work a *customer* waits on in real time, and a dedicated program
keeps it from queueing behind a model call. Long work on that lane defeats it.

### Nothing running in the background can report its own death

A command that never starts and a worker that is not running both throw nothing,
so the log stays empty through either outage. `SchedulerPulse` and `QueuePulse`
(both `App\Support\Pulse`) close that with a clock neither process owns: each
writes a beat, and `WatchBackgroundWork` reads both on ordinary web requests.

If you add a third background process, it needs a `Pulse` of its own rather than
a check inside itself — and its alert Mailable must **not** be `ShouldQueue`,
because the queue is one of the things being reported on. The full account is in
the README, under "Neither process can report its own death".

### Scheduled checks report by exception — with one named exception

`whatsapp:check-tokens` and `akop:phone-duplicates --mail` write **only when they
find something**, because a weekly "all clear" teaches its reader to filter it
and the thirty-first one — the one that says 1 — gets filtered with the rest.
Follow that shape for any new check.

`akop:weekly-digest` is the single deliberate exception and is not a precedent
for a second one. It sends every week regardless, because it is not an alarm: it
carries the figures a decision is being made from, and a baseline with the quiet
weeks removed is not a baseline. It also shares an inbox with the stall alarms,
which is a known cost rather than an oversight — the README says what pushes
back on it and when to delete it.

## The WhatsApp assistant

- **One inline model call per reply, and no more.** `HandleAssistantCommand`
  allows 60 seconds for a whole answer while a salesperson watches the chat. A
  command needing a second call answers immediately with what it has and
  delivers the rest on a chain — `NextStepCommand` promising and
  `DeliverNextStep` keeping the promise is the shape to copy. Two chained calls inline is 135 seconds against a 60-second ceiling:
  the job times out, retries, and pays again.
- **`Dossier::for()` is not free.** It defaults to bringing the conversation
  summary up to date first, which is a 90-second model call whenever the
  conversation actually moved — which is exactly when somebody asks about that
  customer. Anything with a person waiting passes `refresh: false`.
- **`Shortcuts` decides grammar, never records.** It may recognize that a
  message *is* a command; it may never decide that a message *names a customer*.
  A wildcard there ("a short message is probably a name") hands `valeu`,
  `tudo bem?` and `quanto custa` to `ResolveCustomer`, whose last rung matches
  at 72% similarity — so the reply is either "não achei ninguém com o nome
  tudo bem" or, worse, the right answer about the wrong customer. A bare name
  is the classifier's job; the fixed-phrase table's job is to take the words
  most easily mistaken for one out of its reach first.
- **The pending-write check runs before everything else**, and things depend on
  it. `'ok'` is both an affirmative (`HandleAssistantCommand::AFFIRMATIONS`) and
  a fixed phrase in `Shortcuts::whole()`; it confirms a draft only because the
  affirmative check is reached first. Reordering the two would silently stop
  "ok" from confirming anything.

## The direct connection — the sidecar passes for Chrome, so its Chrome must be current

The linked-device sidecar (`direct-connection/`) presents itself to WhatsApp as
Google Chrome on macOS: the browser tuple in `src/service/main.js`, and the
`User-Agent` it sends when reading the client revision from
`web.whatsapp.com/sw.js` (`src/service/version.js`, copied in
`spike/run.mjs`). The revision refreshes itself; **the Chrome version in that
`User-Agent` does not**, and nothing fails when it ages — it just becomes a
browser nobody runs any more, which is the kind of oddity that sets a fleet
apart from real WhatsApp Web traffic.

**Check it on every change under `direct-connection/`, and whenever any task
touches the direct connection.** Read the current stable major from the source, never from
memory:

```bash
curl -s 'https://versionhistory.googleapis.com/v1/chrome/platforms/mac/channels/stable/versions?pageSize=1'
```

and, if it moved, bump the major in both files. Keep the rest of the string as
it is: Chrome's reduced User-Agent always reports `Intel Mac OS X 10_15_7` and
`.0.0.0`, whatever the real macOS and build are, so "fixing" either to a real
value would make it less like Chrome, not more. `tests/Feature/CustomerPaletteTest.php`
carries a Chrome User-Agent too, as an OS-detection fixture — that one is not
an impersonation and stays as it is.

## Events & Notifications

- Event discovery, never manual listener maps; `php artisan event:cache` in production
- Queue notifications — never send synchronously in a request cycle

## Mail

- All Mailables implement `ShouldQueue`. Prefer Markdown mailables

## HTTP Client

- Always set explicit timeouts — never leave them at default:
  `Http::timeout(30)->connectTimeout(5)->get($url)`
- Give an external API a macro client in `AppServiceProvider` — base URL, token and
  both timeouts in one place — then call `Http::claude()->post('/messages', $payload)`

## Scheduling

- `withoutOverlapping()` on any command that may run longer than its interval
- `onOneServer()` when it must not run twice; `runInBackground()` for non-blocking tasks

## Error Handling

- All exception renderers (`ValidationException`, `NotFoundHttpException`, etc.) are
  registered in `bootstrap/app.php` — both JSON (`wantsJson()`) and HTML
- **Never use try/catch in controllers** — exceptions bubble up and are handled centrally
- Define `report()` and `render()` on custom Exception classes for domain-specific handling

## Collections

- Higher-order messages where readable: `$proposals->each->analyze()`
- `->toQuery()` to convert a collection back to a query builder

## Blade Views

- Use `$attributes->merge()` on all custom components to pass through HTML attributes
- Prefer `@pushOnce` over `@push` for scripts/styles that should only appear once
- Always prefer Blade components (`<x-...>`) over `@include` for reusable partials
- **Never use `@json()` for a `data-ak-*` (or any) HTML attribute value.** Laravel's `ComponentTagCompiler` treats static (non-`:`-prefixed) attribute values on `<x-...>` component tags as opaque strings and never runs the directive compiler over them — `data-ak-filters='@json($value)'` ships the literal text `@json($value)` to the browser, silently breaking any JS that parses it (filters, search, tabs, chips, avatar upload, etc.), with no visible error.
  - The mirror-image fix `:attr="json_encode($value)"` has the same bug in reverse: it only compiles inside `<x-...>` tags — on a plain HTML tag (`<div>`, `<button>`) the `:` prefix is left as literal text.
  - The universal, always-safe form is a normal Blade echo inside a double-quoted attribute, which works identically on `<div>` and `<x-...>`:
    ```blade
    {{-- ✅ correct everywhere --}}
    <div data-ak-chips="{{ json_encode($config) }}">
    <x-forms.select data-ak-filters="{{ json_encode($filterBind) }}">

    {{-- ❌ never — breaks on component tags, invisible in source --}}
    <x-forms.select data-ak-filters='@json($filterBind)'>

    {{-- ❌ never — breaks on plain HTML tags --}}
    <div data-ak-chips=":data-ak-chips="json_encode($config)"">
    ```
- **The same trap applies to the attribute directives** (`@disabled`, `@checked`, `@selected`, `@readonly`) inside an `<x-...>` tag. They work on a plain HTML tag, but on a component tag the `ComponentTagCompiler` reads the `@` as part of the attribute name and the result is a **Blade compile error** — not silent like `@json`, but just as confusing, because the error points at the end of the file (`unexpected token "endif", expecting end of file`) instead of at the line. On a component tag, use the `:` form, which does get compiled:
    ```blade
    {{-- ✅ on <x-...>: bound attribute --}}
    <x-forms.button :disabled="! $organization->hasDecided()">Conectar</x-forms.button>

    {{-- ✅ on a plain HTML tag: the directive --}}
    <input type="radio" @checked($isCurrent)>

    {{-- ❌ breaks the Blade compile, with the error pointing at the wrong place --}}
    <x-forms.button @disabled(! $organization->hasDecided())>Conectar</x-forms.button>
    ```
    `:disabled="false"` does not render the attribute and `:disabled="true"` does — the attribute bag already handles booleans, no ternary needed.

## Testing

The project uses **PHPUnit** (`phpunit/phpunit` ^12), not Pest — no `it()` / `expect()`. Tests are
classes in `Tests\Feature` extending `Tests\TestCase`, with `test_*` methods and data providers via
the `#[DataProvider]` attribute. See `tests/Feature/UpdatableSlotTest.php`.

`TenancyContractTest` is the one class that tests the codebase rather than the product: it scans
`App\Jobs` by reflection and refuses a `handle()`/`failed()` that neither enters a tenant with
`Tenancy::runFor()` nor carries `#[WithoutTenant('why')]`. Add a rule there when a mistake has no
symptom of its own — that is the whole class of bug it exists for.

`phpunit.xml` declares **one** suite, matched by the `Test.php` filename suffix over the whole
`tests` tree. There are no unit tests today — the invariant that matters most, RLS, only exists
against a real PostgreSQL — and a suite entry pointing at a directory nobody created is how a test
somebody adds later silently never runs.

**The JS modules have their own suite: Vitest, in `tests/js/*.test.js`, run with `npm test`.**
`vitest.config.js` gives them jsdom, so a test types into a real `<input>` and the module hears real
`input`/`beforeinput` events. It exists for logic a Feature test cannot reach — what a field shows
while somebody types, where the caret lands, whether an untouched field sends a save — and is not a
second place to assert markup: whether a view *renders* a hook stays a PHPUnit test against the
HTML. The `.test.js` suffix keeps the two runners from picking up each other's files.

**CI (`.github/workflows/ci.yml`) runs both suites and Pint** on every push to `main` and every pull
request, against PostgreSQL with the two roles `composer test:db` creates. It has no `.env`: it gets
`.env.example` and a fresh key, on purpose: a test that leans on a developer's own `.env` (the
assistant's WABA id is the usual one) passes locally and fails there. **A test pins every
config value it depends on** with `config([...])`; a value that happens to be in somebody's `.env`
is a test that passes on one machine. To reproduce CI locally, put a `.env.testing` (gitignored)
built from `.env.example` next to `.env` — Laravel loads it instead when `APP_ENV=testing`.

- Use `LazilyRefreshDatabase` instead of `RefreshDatabase` (faster)
- Use model assertions:

```php
$this->assertModelExists($proposal);
$this->assertModelMissing($deletedProposal);
```

- Use factory states for readable test setup:

```php
Proposal::factory()->analyzed()->forUser($user)->create();
```

- Use `Exceptions::fake()` to assert exceptions were thrown without crashing the test
- Shared fixtures go in `tests/Concerns/` — `RefreshesTenantDatabase` (the two DB users RLS needs),
  `FakesWhatsAppGraph` (the Graph API as Embedded Signup sees it) and `DrivesTheAssistant` (a paired
  salesperson, a customer, and the job that answers one message end to end). Laravel calls a trait's
  `setUp{TraitName}` on its own, so a concern can carry its own setup.
- A concern that fakes HTTP for a whole suite must route its answers through **one reassignable
  closure** — `DrivesTheAssistant::$assistantGraph` — for the merge reason directly below. A
  `['*' => …]` installed in a concern's setup can never be overridden by a test, and the test passes
  against the wrong response rather than failing.

**No test reaches the network**: `TestCase` calls `Http::preventStrayRequests()`, and
`phpunit.xml` blanks the WhatsApp tokens. The queue is `sync` in tests, so a job added to an
action runs inside every old test of that action, with the credentials of the developer's `.env`.
Never turn either off; fake the answer. `rescue(fn () => Job::dispatch(…))` protects nothing, by
the way: the dispatch happens when the returned object is destroyed, outside the `rescue()`. Use a
block closure that returns nothing.

**`Http::fake()` accumulates — a second call does not replace the first.** Stubs are appended and
the *first* one that matches wins, so a class whose `setUp()` fakes `['*' => …]` silently ignores
every per-test override. The test still passes, against the wrong response: a test named "a refused
send is not billed" quietly exercises a successful send. Where the whole class needs a default and
some tests need to change it, route every answer through one closure the tests reassign, the way
`WhatsAppUsageMeterTest::$graph` does:

```php
$this->graph = fn () => Http::response(['messages' => [['id' => 'wamid.SENT']]]);
Http::fake(fn () => ($this->graph)());
```

### Prove the test measures something

Before calling a test verified, take away the thing it covers and confirm it goes **red**. Remove
the middleware, revert the fix, delete the rule — then put it back.

This is not ceremony. A test here goes green for the wrong reason easily — a component rendered
with no organization entered asserts every tenant panel against an empty state rather than a
rendered one, and nothing about the run says so. Two traps make it necessary in this codebase
specifically:

- `QUEUE_CONNECTION=sync` runs a job inside the request that dispatched it, so a job that is broken
  on a real worker passes anyway (see the tenancy section above);
- the auth guard memoizes the user it resolved and the test client keeps one container across
  requests, so a credential revoked mid-test keeps answering `200`. Call
  `$this->app['auth']->forgetGuards()` between the revocation and the assertion —
  `PasswordChangeTest` and `SessionRevocationTest` both do.

## Media (Spatie MediaLibrary)

`User` and `Organization` both have an avatar, through the `App\Models\Concerns\HasAvatar` concern: an `avatar` collection (`singleFile()`) and a `thumb` conversion (120×120, `nonQueued`). The concern already brings `InteractsWithMedia` along — the model only needs `use HasAvatar` + `implements HasMedia`.

```php
$user->avatarUrl()   // URL of the media.show route, or null when there is no image
$user->initials()    // what shows up instead when it is null
User::withAvatar()   // eager loads the media relation — mandatory in lists
```

There is no `image()` helper, and `avatarUrl()` does **not** fall back to an external service when there is no photo: it returns `null` and whoever renders it uses the initials (`<x-avatar>` does both).

### Media is tenant data — three invariants

1. **Private disk — never `public`, but not necessarily local.** `config/media-library.php`'s `disk_name` (`env('MEDIA_DISK', 'media')`) defaults to the local `media` disk (`storage/app/media`) for local dev, but **production sets `MEDIA_DISK=s3`** — S3-compatible storage (`config/filesystems.php`'s `s3` disk, with `root` as the app's own top-level folder). Both are equally private — neither disk has a public `url`/link in `public/`, and `media.show` below is the only door out of either — but only the local one is a real filesystem path. Never point a collection at the `public` disk, and never assume the disk in front of you is local — see `Media::getPath()` below.
2. **`media.organization_id` is mandatory and under RLS.** The column is stamped by `App\Models\Media` (the configured `media_model`) via `BelongsToOrganization`. A row without an organization is invisible to everyone — `NULL` matches no policy.
3. **The only way out is `media.show`, spelled by `Media::showUrl()`.** `MediaController` authorizes (`MediaPolicy`) and only then serves the file, accepting only an already-generated conversion. Do not build a file URL by any other path: the response is cached for a year and the id alone does not name the bytes, because a rebuilt database reuses ids.

Upload validation: always an explicit `mimes:png,jpg,jpeg,webp`. `image` on its own has accepted SVG — which is a document with script in it and would become XSS on the app's own origin.

When giving media to another model, check the existing collections and conversions before registering new ones. A model can register more than one collection without losing `HasAvatar`'s — alias the trait method instead of overriding it outright, or the avatar registration is silently dropped:

```php
use HasAvatar {
    registerMediaCollections as registerAvatarMediaCollection;
}

public function registerMediaCollections(): void
{
    $this->registerAvatarMediaCollection();
    $this->addMediaCollection('whatever');
}
```

### Caching a derived, expensive-to-recompute value on a `Media` row

`custom_properties` (a plain `json` column MediaLibrary already provides) is the
right place for something computed once from a file's content and reused many
times — `App\Actions\Media\ExtractDocumentText` writes an uploaded document's
plain text there as the file lands (`StoreWhatsAppAttachment`), so every later
reader takes the stored text instead of re-parsing the file. Two things that
pattern has to get right:

- **Sanitize to valid UTF-8 before `setCustomProperty()->save()`.** The column
  is cast to `array`, saved via `json_encode()`, which throws outright on
  invalid UTF-8 — and real-world `.txt`/`.md` uploads in Windows-1252/
  ISO-8859-1 are common, not an edge case. Detect and convert
  (`mb_detect_encoding` + `mb_convert_encoding`), falling back to `mb_scrub()`
  only if detection fails — never let the parsing step's own try/catch be the
  only one guarding the save.
- **A parser that can't read the file must not fail the upload.** Catch,
  `report()`, store an empty string. One bad document should not block the
  others or the request it arrived in.
- **`Media::getPath()` only works on a local disk — do not call it.** It does
  not fail loudly on `s3`: `Illuminate\Filesystem\FilesystemAdapter::path()`
  just runs the path prefixer against the disk's `root` config regardless of
  driver, so on `s3` it silently returns a string like
  `akop-pro/1/file.pdf` — the bucket's `root` plus the relative path, not
  anywhere `file_get_contents()` or `PdfParser::parseFile()` can open. Every
  local test and dev run passes with `getPath()`, because `MEDIA_DISK` is
  `media` (local) everywhere except production — the one place it breaks.
  Read bytes through
  `Storage::disk($media->disk)->get($media->getPathRelativeToRoot())`
  instead, which works for either driver; `Smalot\PdfParser\Parser` takes
  those bytes directly via `parseContent()`. A reader that needs an actual
  file on disk (PhpWord's `IOFactory::load()`, which opens `.docx` with
  `ZipArchive`) has to materialize a temp file from those bytes rather than
  hand it `getPath()`.

Upload validation for non-image documents is still content-sniffed, not
filename-based, same reasoning as the image `mimes` rule above — but note
`mimes:` guesses the extension from the file's *content*
(`UploadedFile::guessExtension()`), not the claimed filename extension. A real
`.md`/`.txt` file both sniff to `text/plain` → `txt`, so listing `txt` in
`mimes:` already covers both; adding `md` to the list would not (there is no
`.md` entry in Symfony's mime-to-extension map).
