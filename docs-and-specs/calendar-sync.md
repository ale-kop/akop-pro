# Calendar sync — Google Calendar & Microsoft Outlook

**Status: open** — product feature, not started.

A salesperson creates a task or event on a customer's agenda. Today that entry
lives only inside AKOP Pro — invisible to the calendar app already open on their
phone. Calendar sync makes the same entry appear in Google Calendar or Outlook
as a native event, and brings changes made there back into the agenda.

The feature is bidirectional: AKOP Pro → calendar (push) and calendar → AKOP Pro
(pull via webhook + incremental sync). The two providers — Google Calendar API
and Microsoft Graph API — have different webhook lifetimes, validation
handshakes, and sync protocols, but they share enough structure to sit behind
one internal interface.

---

## Why two providers and no abstraction library

There is no Laravel package or PHP SDK that wraps both calendars behind a
unified API without adding a layer that hides what goes wrong. The WhatsApp
integration is the precedent: a dedicated HTTP client, action classes for each
operation, and a model for token storage. Calendar sync follows the same shape.

The two providers diverge in three places that a single abstraction would
paper over:

- **Webhook lifetime.** Google allows up to 30 days; Microsoft caps at ~3 days.
  The renewal schedule is different enough that one cron job needs to know which
  it is renewing.
- **Sync protocol.** Google uses a `syncToken` query parameter on `events.list`;
  Microsoft uses an opaque `@odata.deltaLink` URL. Both signal expiration with
  `410 Gone`, but the recovery shape differs.
- **Webhook validation.** Google sends an async `sync` notification (headers
  only, empty body). Microsoft sends a synchronous `POST` with a
  `validationToken` query parameter and requires the exact token echoed back as
  `text/plain` within 10 seconds, or the subscription is never created.

What *is* shared is the flow: OAuth → store tokens → register webhook → receive
notification → run incremental sync → reconcile. The enum
(`CalendarProvider`) carries the divergence; the job and the action read it.

---

## What is an external calendar connection

One row per user per provider. A user who connects both Google and Outlook has
two rows. The model stores everything needed to talk to the provider without a
request context: OAuth tokens, sync state, and webhook registration.

### `calendar_connections` table

| Column | Type | Purpose |
|---|---|---|
| `id` | `bigint PK` | |
| `organization_id` | `bigint FK` | Tenant scoping, RLS |
| `user_id` | `bigint FK` | The salesperson who connected |
| `provider` | `varchar` | `google` or `microsoft` — `CalendarProvider` enum |
| `provider_account_id` | `varchar` | Google `sub` or Microsoft `oid` — prevents duplicate connections |
| `provider_email` | `varchar` | The email on the external account (display only) |
| `access_token` | `text (encrypted)` | Current access token |
| `refresh_token` | `text (encrypted)` | Long-lived refresh token |
| `token_expires_at` | `timestamp` | When the access token expires |
| `calendar_id` | `varchar` | Which calendar to sync (`primary` for Google, calendar ID for Outlook) |
| `sync_token` | `text nullable` | Google `nextSyncToken` or Microsoft `@odata.deltaLink` |
| `webhook_channel_id` | `varchar nullable` | Google channel UUID or Microsoft subscription ID |
| `webhook_resource_id` | `varchar nullable` | Google `resourceId` (needed to stop the channel) |
| `webhook_secret` | `varchar` | Random token sent with the channel, verified on every notification |
| `webhook_expires_at` | `timestamp nullable` | When the webhook registration expires |
| `connected_at` | `timestamp` | When OAuth completed |
| `disconnected_at` | `timestamp nullable` | Soft marker — null while active |
| `last_synced_at` | `timestamp nullable` | Last successful incremental sync |
| `last_error` | `text nullable` | Last sync/token failure, cleared on success |
| `created_at` | `timestamp` | |
| `updated_at` | `timestamp` | |

**Indexes:** `(organization_id)` for RLS, `(user_id, provider)` unique for
preventing duplicate provider connections per user,
`(webhook_channel_id)` for webhook lookup, `(webhook_expires_at)` for the
renewal cron.

**RLS:** The table gets a tenant isolation policy like every other tenant table.
The webhook controller is the one caller that arrives without a tenant — it
resolves the connection by `webhook_channel_id` and enters the tenant from
`organization_id`, exactly as `RecordWhatsAppEvent` does today.

### `calendar_events` table (link table)

| Column | Type | Purpose |
|---|---|---|
| `id` | `bigint PK` | |
| `organization_id` | `bigint FK` | RLS |
| `calendar_connection_id` | `bigint FK` | Which connection owns this mapping |
| `agenda_entry_id` | `bigint FK nullable` | The AKOP Pro agenda entry (null if remote-only, not yet linked) |
| `provider_event_id` | `varchar` | Google event ID or Microsoft event ID |
| `provider_etag` | `varchar nullable` | `etag` for optimistic concurrency |
| `last_synced_at` | `timestamp` | Last time this mapping was confirmed |
| `created_at` | `timestamp` | |
| `updated_at` | `timestamp` | |

**Unique constraint:** `(calendar_connection_id, provider_event_id)` — one
mapping per external event per connection.

This table is the reconciliation point. When AKOP Pro creates an agenda entry,
it also creates the remote event and records the mapping here. When a webhook
arrives, incremental sync fetches the changed events, looks up the mapping, and
updates (or creates) the agenda entry.

---

## Schema decisions that the calendar forces

### `agenda_entries.customer_id` becomes nullable

Today `customer_id` is NOT NULL — every agenda entry belongs to a customer.
External calendars contain events that have no customer: internal meetings, a
doctor's appointment, lunch. Calendar sync cannot ignore these (they occupy the
salesperson's time and belong on their board), and inventing a phantom customer
to hold them is worse than no customer at all.

The migration makes the column nullable. Existing rows are unaffected. The
calendar board already handles a null customer gracefully for display — the
entry shows without a customer link. `AgendaEntryController::store()` continues
to require `customer_id` for manually created entries (the validation rule
stays); only the sync writer omits it.

#### The companion change, which is the migration's real cost

Rendering is not the problem. **Reaching the entry at all is**, because every
seller-scoped read of the agenda currently finds the salesperson *through the
customer*:

| Where | Clause |
|---|---|
| `CalendarService::scoped()` | `whereHas('customer', assigned_to = me)` |
| `DashboardOverviewService::agendaWithin()` | same — the week card and the assistant's `agenda` |
| `DashboardOverviewService::todayAgenda()` | same — the 07:00 digest |
| `CompleteTaskCommand::open()` | same — the `concluir` list |

`whereHas` never matches a null relation. A synced entry with no customer would
be written and then be **invisible on all four surfaces**, including the board
this section says it belongs on. It would not error and nothing would be logged;
it would simply not be there — which reads as sync being broken rather than as a
clause being too narrow.

Underneath it is not a query problem but a missing fact: **with `customer_id`
null there is no owner on the row at all.** `agenda_entries.created_by` exists
and is nullable, and is already null for every entry `RecordPendingRequests`
writes — so it cannot today be read as "whose entry is this".

So the nullable migration travels with two things, and neither is optional:

- **The sync writer sets `created_by`** to the connection's user, giving a
  customerless entry an owner.
- **The four reads become "this customer is mine *or* this entry is mine"** —
  `whereHas('customer', …)->orWhere('created_by', $user->id)`, wrapped so it
  does not leak out of whatever other conditions each caller has.

The second half is what makes `created_by` load-bearing rather than
informational, which it has not been until now. Anything added later that scopes
agenda entries to a person has to follow the same rule, and the cheapest way to
enforce that is a scope on the model — `scopeOwnedBy(User $user)` — so the
clause has one home instead of five.

**Check the list above before implementing**: it was accurate on 2026-09-08 and
a fifth caller is exactly the kind of thing that appears between a plan and its
execution. `grep -rn "whereHas('customer'" app` is the whole audit.

### `agenda_entries` gains an `end_time` column

External events have a start *and* an end. Today the model has only
`start_time` (a bare `time` string, deliberately not cast to Carbon). A
calendar event of "10:00–11:00" synced as just "10:00" would be incomplete on
the board and impossible to push back correctly.

`end_time` follows the same shape: a bare `time` string, nullable, not cast.
The same reasoning from the `start_time` docblock applies — attaching a date to
a clock face is how the timezone bug happens.

All-day events have both `start_time` and `end_time` null — the same shape a
manually created dateless entry already has.

---

## OAuth flow

### Provider registration

- **Google:** Google Cloud Console → create OAuth 2.0 client (Web application).
  Authorized redirect URI: `https://{app}/auth/google-calendar/callback`.
  Request `calendar.events` scope (Sensitive tier) — avoids the Restricted tier
  of the root `calendar` scope, which requires a CASA Tier 2 security audit for
  public apps.
- **Microsoft:** Azure portal → App Registration → add a Web redirect URI:
  `https://{app}/auth/microsoft-calendar/callback`. Enable `Calendars.ReadWrite`,
  `offline_access`, `User.Read` under API Permissions.

### Config

A new config file, `config/calendar.php`, following the same pattern as
`config/akop.php`:

```php
return [
    'google' => [
        'client_id'     => env('GOOGLE_CALENDAR_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CALENDAR_CLIENT_SECRET'),
        'redirect_uri'  => env('GOOGLE_CALENDAR_REDIRECT_URI'),
        'scopes'        => [
            'https://www.googleapis.com/auth/calendar.events',
            'https://www.googleapis.com/auth/userinfo.email',
        ],
    ],

    'microsoft' => [
        'client_id'     => env('MICROSOFT_CALENDAR_CLIENT_ID'),
        'client_secret' => env('MICROSOFT_CALENDAR_CLIENT_SECRET'),
        'redirect_uri'  => env('MICROSOFT_CALENDAR_REDIRECT_URI'),
        'tenant'        => env('MICROSOFT_CALENDAR_TENANT', 'common'),
        'scopes'        => [
            'offline_access',
            'Calendars.ReadWrite',
            'User.Read',
        ],
    ],

    /*
     * The base URL for incoming webhooks. Both providers POST here; the
     * controller routes by path. Must be HTTPS in production.
     */
    'webhook_base_url' => env('CALENDAR_WEBHOOK_URL'),
];
```

Secrets (`CLIENT_SECRET`) use Laravel's encrypted environment variables, as the
WhatsApp integration does.

### Routes

```php
// routes/web.php — inside auth middleware group
Route::prefix('auth')->group(function () {
    Route::get('google-calendar/redirect', [GoogleCalendarAuthController::class, 'redirect'])
        ->name('auth.google-calendar.redirect');
    Route::get('google-calendar/callback', [GoogleCalendarAuthController::class, 'callback'])
        ->name('auth.google-calendar.callback');

    Route::get('microsoft-calendar/redirect', [MicrosoftCalendarAuthController::class, 'redirect'])
        ->name('auth.microsoft-calendar.redirect');
    Route::get('microsoft-calendar/callback', [MicrosoftCalendarAuthController::class, 'callback'])
        ->name('auth.microsoft-calendar.callback');
});

// routes/web.php — webhook routes, outside auth, CSRF exempted
Route::prefix('webhooks')->group(function () {
    Route::post('google-calendar', [GoogleCalendarWebhookController::class, 'handle'])
        ->name('webhooks.google-calendar');
    Route::post('microsoft-calendar', [MicrosoftCalendarWebhookController::class, 'handle'])
        ->name('webhooks.microsoft-calendar');
});
```

CSRF exemption in `bootstrap/app.php`:

```php
$middleware->preventRequestForgery(except: [
    'whatsapp/webhook',
    'webhooks/google-calendar',     // ← new
    'webhooks/microsoft-calendar',  // ← new
]);
```

### OAuth action classes

Two action classes, one per provider, following the WhatsApp
`ConnectWhatsappAccount` pattern:

- `App\Actions\Calendar\ConnectGoogleCalendar` — exchanges authorization code
  for tokens, stores encrypted tokens in `calendar_connections`, registers the
  initial webhook channel, runs the first full sync.
- `App\Actions\Calendar\ConnectMicrosoftCalendar` — same shape, Microsoft
  endpoints.

Both carry the timezone trap documented in `AGENTS.md`: `token_expires_at` must
be built with `config('app.timezone')` passed explicitly to
`Carbon::createFromTimestamp()`.

### Google OAuth specifics

```
Authorization URL: https://accounts.google.com/o/oauth2/v2/auth
  ?client_id={id}
  &redirect_uri={uri}
  &response_type=code
  &scope=https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/userinfo.email
  &access_type=offline       ← required for refresh_token
  &prompt=consent             ← ensures refresh_token is returned on re-auth
  &state={csrf_token}
  &include_granted_scopes=true

Token exchange: POST https://oauth2.googleapis.com/token
  code={code}&client_id={id}&client_secret={secret}&redirect_uri={uri}&grant_type=authorization_code
```

### Microsoft OAuth specifics

```
Authorization URL: https://login.microsoftonline.com/{tenant}/oauth2/v2.0/authorize
  ?client_id={id}
  &response_type=code
  &redirect_uri={uri}
  &response_mode=query
  &scope=offline_access Calendars.ReadWrite User.Read
  &state={csrf_token}
  &prompt=select_account

Token exchange: POST https://login.microsoftonline.com/{tenant}/oauth2/v2.0/token
  client_id={id}&client_secret={secret}&code={code}&redirect_uri={uri}&grant_type=authorization_code
  &scope=offline_access Calendars.ReadWrite User.Read
```

### Token refresh

A dedicated action, `App\Actions\Calendar\RefreshCalendarToken`, reads the
`provider` enum off the connection and calls the right token endpoint. Called
proactively before any API call when `token_expires_at - now() < 300 seconds`.

**Microsoft's rolling refresh tokens** are the thing to get right: the refresh
response sometimes returns a new `refresh_token` alongside the new
`access_token`. The action must always overwrite the stored `refresh_token` when
one is returned, or the next refresh with the old token fails with
`invalid_grant`.

Google's refresh tokens are stable (they do not rotate on refresh), but can be
revoked or invalidated by the user, password changes, or the 50-token-per-user
limit.

```
Google refresh:  POST https://oauth2.googleapis.com/token
  client_id={id}&client_secret={secret}&refresh_token={token}&grant_type=refresh_token

Microsoft refresh:  POST https://login.microsoftonline.com/{tenant}/oauth2/v2.0/token
  client_id={id}&client_secret={secret}&refresh_token={token}&grant_type=refresh_token
  &scope=offline_access Calendars.ReadWrite User.Read
```

---

## HTTP client registration

Two macros on `Http`, registered in `AppServiceProvider`, following the
`Http::whatsapp()` pattern:

```php
Http::macro('googleCalendar', function (string $token) {
    return Http::baseUrl('https://www.googleapis.com/calendar/v3')
        ->withToken($token)
        ->acceptJson()
        ->connectTimeout(5)
        ->timeout(30);
});

Http::macro('microsoftGraph', function (string $token) {
    return Http::baseUrl('https://graph.microsoft.com/v1.0')
        ->withToken($token)
        ->acceptJson()
        ->connectTimeout(5)
        ->timeout(30);
});
```

---

## Webhook handling

### Google Calendar webhook flow

1. On connection, `ConnectGoogleCalendar` calls
   `POST /calendars/{calendarId}/events/watch` with a UUID channel ID, the
   webhook URL, and a random `token` (stored as `webhook_secret`). TTL: 30 days.
2. Google sends a `sync` notification immediately (just headers, empty body).
   The controller returns `200 OK`.
3. On every calendar change, Google sends a `POST` with headers only:
   - `X-Goog-Channel-ID` — matches `webhook_channel_id`
   - `X-Goog-Channel-Token` — matches `webhook_secret`
   - `X-Goog-Resource-State` — `exists` for actual changes
4. The controller verifies `X-Goog-Channel-Token`, returns `200 OK`
   immediately, and dispatches `SyncCalendarJob`.

### Microsoft Graph webhook flow

1. On connection, `ConnectMicrosoftCalendar` calls
   `POST /v1.0/subscriptions` with `changeType: created,updated,deleted`,
   `resource: me/events`, `clientState` (stored as `webhook_secret`), and
   an `expirationDateTime` ~3 days out.
2. **Before the subscription is created**, Microsoft sends a synchronous
   `POST` to the webhook URL with `?validationToken={token}`. The controller
   must respond within 10 seconds with `200 OK`, `Content-Type: text/plain`,
   and the exact token as the body. **This is the critical difference from
   Google** — it is synchronous, blocking the subscription creation call.
3. On every calendar change, Microsoft sends a `POST` with a JSON body
   containing the `clientState` and resource IDs.
4. The controller verifies `clientState`, returns `202 Accepted` **within
   3 seconds** (Microsoft's hard limit), and dispatches `SyncCalendarJob`.

### Controller classes

```
App\Http\Controllers\Calendar\GoogleCalendarWebhookController
App\Http\Controllers\Calendar\MicrosoftCalendarWebhookController
```

Both are thin: verify the secret, look up the connection by
`webhook_channel_id`, return the status code, dispatch the job. The Microsoft
controller has the additional `validationToken` path.

**Tenant entry**: The webhook arrives without auth. The controller loads the
`CalendarConnection` by `webhook_channel_id` (looked up via a `SECURITY
DEFINER` function if the table is under RLS, same pattern as
`whatsapp_account_organization_id`), reads `organization_id`, and the job enters
the tenant with `Tenancy::runFor()`.

### SECURITY DEFINER function: `calendar_connection_organization_id`

```sql
CREATE FUNCTION calendar_connection_organization_id(p_channel_id text)
RETURNS bigint
LANGUAGE sql
STABLE
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
    SELECT organization_id
    FROM calendar_connections
    WHERE webhook_channel_id = p_channel_id
    LIMIT 1;
$$;
```

Returns the narrowest fact: one integer. Owned by the migrator role, pinned
`search_path`, asserted in `RowLevelSecurityTest`.

---

## Incremental sync

### The job: `SyncCalendarJob`

```php
class SyncCalendarJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 60;
    public int $tries = 3;

    public function __construct(
        public readonly int $organizationId,
        public readonly int $calendarConnectionId,
    ) {}

    public function handle(SyncCalendarEvents $action): void
    {
        Tenancy::runFor($this->organizationId, fn () =>
            $action->handle(
                CalendarConnection::findOrFail($this->calendarConnectionId)
            )
        );
    }

    public function failed(\Throwable $e): void
    {
        Tenancy::runFor($this->organizationId, function () use ($e) {
            CalendarConnection::where('id', $this->calendarConnectionId)
                ->update(['last_error' => Str::limit($e->getMessage(), 500)]);
        });
    }
}
```

Carries `organizationId` explicitly, never resolves it from the model — the
standard job pattern from `AGENTS.md`. Routes to the `webhooks` queue to share
the lane with WhatsApp webhook processing and avoid blocking AI jobs on
`default`.

### The action: `SyncCalendarEvents`

This is the core reconciliation logic. It:

1. Refreshes the access token if needed (calls `RefreshCalendarToken`).
2. Calls the provider's incremental sync endpoint:
   - **Google:** `GET /calendars/{calendarId}/events?syncToken={stored}`.
     Paginates with `pageToken`. Stores the new `nextSyncToken` from the final
     page.
   - **Microsoft:** `GET {stored deltaLink}`. Paginates with `@odata.nextLink`.
     Stores the new `@odata.deltaLink` from the final page.
3. For each changed event in the response:
   - Looks up the `calendar_events` link by `provider_event_id`.
   - **Deleted** (`status: cancelled` on Google, `@removed` on Microsoft):
     soft-deletes the linked `AgendaEntry` if it exists.
   - **Created** (no existing link): creates an `AgendaEntry` of kind `Event`
     with `source: calendar` (a new `AgendaEntrySource` case), and a
     `calendar_events` mapping row.
   - **Updated** (existing link): updates the `AgendaEntry` fields (`title` ←
     `summary`/`subject`, `due_date` ← start date, `start_time` ← start time,
     `end_time` ← end time).
4. Handles `410 Gone` on either provider by clearing `sync_token`, running a
   full sync, and reconciling.
5. Updates `last_synced_at` and clears `last_error` on success; writes
   `last_error` on failure.

### Full sync (initial + 410 recovery)

The first sync after OAuth has no `sync_token`, so it is always a full sync.
The same path runs on `410 Gone`.

- **Google:** `GET /calendars/{calendarId}/events` without `syncToken`,
  paginate, collect all events, store `nextSyncToken` from the final page.
  Use `singleEvents=true` to expand recurring events into individual instances.
- **Microsoft:** `GET /me/calendarView/delta?startDateTime={-30d}&endDateTime={+90d}`,
  paginate, collect all events, store `@odata.deltaLink`. `calendarView/delta`
  naturally expands recurring events.

On a full sync after `410`, the action reconciles: events in the local
`calendar_events` table whose `provider_event_id` is absent from the full
snapshot are soft-deleted (the remote event was deleted while the sync token was
stale).

### Field mapping

| AKOP Pro (`AgendaEntry`) | Google Calendar | Microsoft Graph |
|---|---|---|
| `title` | `summary` | `subject` |
| `description` | `description` | `body.content` (stripped to plain text) |
| `due_date` | `start.date` or `start.dateTime` (date part) | `start.dateTime` (date part) |
| `start_time` | `start.dateTime` (time part, `HH:MM`) | `start.dateTime` (time part) |
| `end_time` | `end.dateTime` (time part, `HH:MM`) | `end.dateTime` (time part) |
| `kind` | always `Event` | always `Event` |
| `source` | `calendar` | `calendar` |
| `customer_id` | `null` (no customer linkage from external) | `null` |

All-day events (Google `start.date` instead of `start.dateTime`) map to an
`AgendaEntry` with `due_date` set and `start_time`/`end_time` null — the same
shape a manually created all-day entry has.

Times from both providers are sent with `timeZone: America/Sao_Paulo`, so the
naive `start_time` column (which is just `HH:MM`, no date or zone) is
consistent with the app's `config('app.timezone')`.

---

## Pushing AKOP Pro changes to the calendar

When a user creates, updates, or completes/deletes an agenda entry that has (or
should have) a calendar counterpart:

### Action: `PushAgendaEntryToCalendar`

Called from `AgendaEntryController` (and from the assistant's agenda commands)
after creating or updating an entry:

1. Checks if the user has an active `CalendarConnection`.
2. If creating: calls the provider's create-event endpoint, stores the
   `provider_event_id` in `calendar_events`.
3. If updating: calls `PATCH` with only changed fields. Uses `etag` /
   `If-Match` for optimistic concurrency where supported.
4. If deleting/completing: calls `DELETE` on the remote event.

**Google create:**

```
POST /calendars/{calendarId}/events
{
  "summary": "Visita ao cliente Fulano",
  "description": "...",
  "start": { "dateTime": "2026-09-15T10:00:00-03:00", "timeZone": "America/Sao_Paulo" },
  "end":   { "dateTime": "2026-09-15T11:00:00-03:00", "timeZone": "America/Sao_Paulo" }
}
```

**Microsoft create:**

```
POST /me/events
{
  "subject": "Visita ao cliente Fulano",
  "body": { "contentType": "Text", "content": "..." },
  "start": { "dateTime": "2026-09-15T10:00:00", "timeZone": "America/Sao_Paulo" },
  "end":   { "dateTime": "2026-09-15T11:00:00", "timeZone": "America/Sao_Paulo" }
}
```

This action runs **synchronously on the web request** for creates and updates
(the latency of one API call is acceptable and the user expects to see the event
immediately), but can be dispatched as a job if latency becomes a problem.

**Conflict rule:** If the remote API returns `412 Precondition Failed` (etag
mismatch), the action fetches the current remote state and lets the remote win
— the user is more likely to have edited in the calendar app, and the AKOP Pro
version is fresher on our side. This is a soft merge, not a hard overwrite.

**Loop prevention:** When `SyncCalendarEvents` updates an `AgendaEntry` from a
remote change, the save must not trigger `PushAgendaEntryToCalendar` back.
The sync action sets a flag (`CalendarEvent.syncing`) or skips the push for
entries whose `source` is `calendar` and whose change originated from the sync
itself. The simplest implementation: `PushAgendaEntryToCalendar` checks
whether the `provider_etag` on the `CalendarEvent` mapping matches the one the
sync just wrote — if it does, the change came from the remote and pushing it
back would be a no-op at best and a loop at worst.

---

## Webhook renewal

Two cron entries in the scheduler, both running as bare local times per the
`AGENTS.md` convention (no `->timezone()` pin):

### `calendar:renew-google-webhooks`

Runs daily. Finds all `CalendarConnection` rows where `provider = google` and
`webhook_expires_at < now() + 2 days`. For each:

1. Creates a new watch channel (new UUID, same webhook URL).
2. Stops the old channel (`POST /channels/stop` with old `id` + `resourceId`).
3. Updates `webhook_channel_id`, `webhook_resource_id`, `webhook_secret`,
   `webhook_expires_at`.

Google channels cannot be renewed in place — you must create a new one and stop
the old one.

### `calendar:renew-microsoft-subscriptions`

Runs every 12 hours (Microsoft's max is ~3 days, so renewing every 12h gives
comfortable margin). Finds all `CalendarConnection` rows where
`provider = microsoft` and `webhook_expires_at < now() + 24 hours`. For each:

1. `PATCH /v1.0/subscriptions/{id}` with a new `expirationDateTime` ~3 days
   out.
2. Microsoft triggers a new validation handshake to the webhook URL — the
   controller must handle this.
3. Updates `webhook_expires_at`.

### Scheduled fallback sync

Webhooks from both providers are best-effort — notifications can be dropped
during outages. A fallback job runs every 4 hours:

```
calendar:sync-all
```

Iterates all active `CalendarConnection` rows, dispatches `SyncCalendarJob` for
each. The sync is incremental (uses the stored `sync_token`), so the cost is
low when nothing has changed.

---

## Token health check

A scheduled command, `calendar:check-tokens`, runs daily and finds connections
where `token_expires_at` is in the past and the last refresh attempt failed.
These are connections where the refresh token itself has been revoked or
expired:

- **Google:** The user revoked access in their Google account, or changed their
  password (Workspace accounts with certain admin policies).
- **Microsoft:** The refresh token has been inactive for 90+ days (rolling
  window), or the user revoked the app in their Microsoft account.

The command marks these connections with a `last_error` and can optionally
notify the user via the existing WhatsApp notification channel ("Sua conexão
com o Google Agenda precisa ser reautorizada").

---

## Disconnection

`App\Actions\Calendar\DisconnectCalendar`:

1. Stops the webhook channel / deletes the subscription.
2. Revokes the access token where the provider supports it (Google:
   `POST https://oauth2.googleapis.com/revoke?token={token}`; Microsoft has no
   direct revocation endpoint — token just expires).
3. Sets `disconnected_at`, clears tokens.
4. Soft-deletes `calendar_events` mappings (the `AgendaEntry` rows stay — they
   are the user's data now, not a mirror).

---

## File tree (new files)

```
config/calendar.php

app/Enums/CalendarProvider.php

app/Models/CalendarConnection.php
app/Models/CalendarEvent.php

app/Actions/Calendar/ConnectGoogleCalendar.php
app/Actions/Calendar/ConnectMicrosoftCalendar.php
app/Actions/Calendar/RefreshCalendarToken.php
app/Actions/Calendar/DisconnectCalendar.php
app/Actions/Calendar/SyncCalendarEvents.php
app/Actions/Calendar/PushAgendaEntryToCalendar.php

app/Http/Controllers/Calendar/GoogleCalendarAuthController.php
app/Http/Controllers/Calendar/MicrosoftCalendarAuthController.php
app/Http/Controllers/Calendar/GoogleCalendarWebhookController.php
app/Http/Controllers/Calendar/MicrosoftCalendarWebhookController.php
app/Http/Controllers/Calendar/CalendarConnectionController.php

app/Jobs/SyncCalendarJob.php

app/Console/Commands/RenewGoogleCalendarWebhooks.php
app/Console/Commands/RenewMicrosoftCalendarSubscriptions.php
app/Console/Commands/SyncAllCalendars.php
app/Console/Commands/CheckCalendarTokens.php

database/migrations/XXXX_XX_XX_create_calendar_connections_table.php
database/migrations/XXXX_XX_XX_create_calendar_events_table.php
database/migrations/XXXX_XX_XX_make_customer_id_nullable_on_agenda_entries.php
database/migrations/XXXX_XX_XX_add_end_time_to_agenda_entries.php
database/migrations/XXXX_XX_XX_add_rls_to_calendar_tables.php
database/migrations/XXXX_XX_XX_create_calendar_connection_organization_id_function.php

tests/Feature/Calendar/GoogleCalendarOAuthTest.php
tests/Feature/Calendar/MicrosoftCalendarOAuthTest.php
tests/Feature/Calendar/GoogleCalendarWebhookTest.php
tests/Feature/Calendar/MicrosoftCalendarWebhookTest.php
tests/Feature/Calendar/SyncCalendarEventsTest.php
tests/Feature/Calendar/PushAgendaEntryTest.php
tests/Feature/Calendar/CalendarConnectionTest.php
tests/Feature/Calendar/WebhookRenewalTest.php
```

---

## `AgendaEntrySource` — new case

```php
enum AgendaEntrySource: string
{
    case Manual    = 'manual';
    case Assistant = 'assistant';
    case Auto      = 'auto';
    case Calendar  = 'calendar';   // ← new

    public function announced(): bool
    {
        return match ($this) {
            self::Auto, self::Calendar => true,
            default => false,
        };
    }
}
```

An entry synced from an external calendar is announced the same way an
automatic entry is — the salesperson needs to know they did not write it.

---

## Multi-tenancy considerations

- `CalendarConnection` and `CalendarEvent` both use `BelongsToOrganization`.
- Both tables get RLS policies.
- Webhook controllers have no auth context. They look up the connection by
  `webhook_channel_id`, which is a UUID not scoped by RLS. A `SECURITY DEFINER`
  function (`calendar_connection_organization_id`) returns the `organization_id`
  for a given `webhook_channel_id`, same pattern as
  `whatsapp_account_organization_id`. The job then enters the tenant with
  `Tenancy::runFor()`.
- The function returns the narrowest fact: one integer. The controller never
  loads a full row through the bypass.
- `RowLevelSecurityTest` is updated to include both new tables and the new
  function in its assertions.

---

## Implementation order

1. **Database.** Migrations for `calendar_connections` and `calendar_events`.
   `customer_id` nullable migration. `end_time` column migration. RLS policies.
   `SECURITY DEFINER` function. Update `RowLevelSecurityTest`.

   **Not database-only.** The nullable `customer_id` is half a change: without
   the ownership clause that goes with it, a customerless entry is written and
   then invisible everywhere — see [The companion
   change](#the-companion-change-which-is-the-migrations-real-cost). Add
   `AgendaEntry::scopeOwnedBy()` and move the four existing reads onto it in
   this step, before anything can write a row the reads cannot find.

2. **Enum + model.** `CalendarProvider` enum. `CalendarConnection` model with
   encrypted token casts. `CalendarEvent` model. New `Calendar` source case
   on `AgendaEntrySource`.

3. **Config + env.** `config/calendar.php`. `.env.example` entries.

4. **HTTP client macros.** `Http::googleCalendar()` and
   `Http::microsoftGraph()` registered in `AppServiceProvider`, same pattern as
   `Http::whatsapp()`.

5. **OAuth.** Auth controllers and actions for both providers. Route
   registration. CSRF exemptions. Connection management UI (a "Conectar Google
   Agenda" / "Conectar Outlook" button on the user settings page).

6. **Token refresh.** `RefreshCalendarToken` action, called proactively before
   API calls.

7. **Webhook controllers.** Google (header-based, async verification) and
   Microsoft (JSON body, synchronous `validationToken` handshake). Dispatching
   `SyncCalendarJob` to the `webhooks` queue.

8. **Sync.** `SyncCalendarEvents` action + `SyncCalendarJob`. Full sync path +
   incremental sync path + `410 Gone` recovery. Loop prevention.

9. **Push.** `PushAgendaEntryToCalendar` action, integrated into
   `AgendaEntryController`.

10. **Cron.** Webhook renewal commands (daily for Google, every 12h for
    Microsoft). Fallback sync (every 4h). Token health check (daily).

11. **Disconnection.** `DisconnectCalendar` action + UI.

12. **Tests.** OAuth flows, webhook handling (including Microsoft validation
    handshake), sync reconciliation, push, renewal, token refresh failure,
    disconnection.

---

## What is explicitly not in scope

- **Syncing attendees.** The agenda entry is for the salesperson, not for their
  customer. The external event may have attendees; the agenda entry does not
  import them.
- **Syncing recurring events as recurrence rules.** A recurring event from
  Google/Outlook creates individual `AgendaEntry` rows for each occurrence
  within the sync window. The app has no recurrence model and does not need one
  — the calendar app is the recurrence engine.
- **Calendar selection UI.** The first version syncs the user's primary/default
  calendar. A picker for other calendars is a follow-up.
- **Two-way conflict resolution beyond etag.** The etag check catches concurrent
  edits. Anything more complex (field-level merge, three-way diff) is deferred.
- **Free/busy lookup or scheduling assistant.** This is sync, not scheduling.
- **Linking synced events to customers by attendee email.** A future enhancement
  could match an event's attendee email to a `Customer.email` and set
  `customer_id` automatically, but the first version leaves `customer_id` null
  for synced events.

---

## API reference summary

### Google Calendar API

| Endpoint | Method | Purpose |
|---|---|---|
| `accounts.google.com/o/oauth2/v2/auth` | GET | OAuth authorization |
| `oauth2.googleapis.com/token` | POST | Token exchange / refresh |
| `/calendars/{id}/events` | GET | List events (full/incremental with `syncToken`) |
| `/calendars/{id}/events` | POST | Create event |
| `/calendars/{id}/events/{eventId}` | PATCH | Update event |
| `/calendars/{id}/events/{eventId}` | DELETE | Delete event |
| `/calendars/{id}/events/watch` | POST | Register webhook channel |
| `/channels/stop` | POST | Stop webhook channel |

Scope: `calendar.events` (Sensitive, avoids the Restricted tier of root
`calendar` scope).

Webhook max lifetime: **30 days**. Renewal: create new channel + stop old one.

### Microsoft Graph API

| Endpoint | Method | Purpose |
|---|---|---|
| `login.microsoftonline.com/{tenant}/oauth2/v2.0/authorize` | GET | OAuth authorization |
| `login.microsoftonline.com/{tenant}/oauth2/v2.0/token` | POST | Token exchange / refresh |
| `/me/calendarView/delta` | GET | Incremental sync (expands recurrences) |
| `/me/events` | POST | Create event |
| `/me/events/{id}` | PATCH | Update event |
| `/me/events/{id}` | DELETE | Delete event |
| `/v1.0/subscriptions` | POST | Create webhook subscription |
| `/v1.0/subscriptions/{id}` | PATCH | Renew subscription |
| `/v1.0/subscriptions/{id}` | DELETE | Delete subscription |

Scopes: `offline_access`, `Calendars.ReadWrite`, `User.Read`.

Webhook max lifetime: **4,230 minutes (~3 days)**. Renewal: `PATCH` with new
`expirationDateTime` (triggers re-validation handshake).

---

## Rate limit awareness

- **Google:** 600 queries per user per minute. Pass `quotaUser={userId}` on
  backend calls so requests are bucketed per user, not per server IP.
  Returns `403` or `429` — implement exponential backoff with jitter.
- **Microsoft:** 10,000 requests per 10 minutes per (app + mailbox), but a
  hard ceiling of **4 concurrent requests** per mailbox. Background workers must
  limit concurrency per connected mailbox. `Retry-After` header on `429`.

Both: exponential backoff with jitter on transient errors (429, 500, 503).
