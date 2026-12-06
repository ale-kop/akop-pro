<?php

namespace App\Console\Commands;

use App\Exceptions\AlertHasNoRecipient;
use App\Mail\WhatsappNumberSilent;
use App\Mail\WhatsappTokenExpiring;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Support\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * The Coexistence connection health check: watches the two independent ways a
 * customer's WhatsApp stops working.
 *
 * Token expiry is the case with an actual signal: without this it is invisible
 * until somebody tries to reply (the webhook keeps arriving — the subscription
 * belongs to the app, not to the token — and only sending breaks).
 *
 * Silence has none. The WhatsApp Business app has to be reopened on the phone
 * every ≤14 days or the connection drops, and the token stays valid through it
 * — `token_expires_at` cannot see this at all. `last_event_at` (touched by
 * RecordWhatsAppEvent on every webhook change) is the sign-of-life check that
 * fills that gap: it catches an app not reopened in time, a device unlinked or
 * a number migrated, none of which produce a token error.
 *
 * The command does not fix either case — renewing a token or reopening the
 * app is not something it can do — it warns before or as soon as the account
 * stops.
 */
class CheckWhatsAppTokens extends Command
{
    protected $signature = 'whatsapp:check-tokens
                            {--days=7 : Warning window, in days, for token expiry}
                            {--silent-days=10 : Warning threshold, in days with no webhook activity}
                            {--no-mail : Only write to the log, without queueing e-mail}';

    protected $description = 'Warns about expired/soon-to-expire WhatsApp tokens and numbers gone silent';

    public function handle(): int
    {
        $days = max(0, (int) $this->option('days'));
        $silentDays = max(0, (int) $this->option('silent-days'));

        // Both run with no tenant: the cross-organization reads go through
        // SECURITY DEFINER functions, which return only the minimum each check
        // needs — never token or message content.
        $accounts = WhatsappAccount::expiringBefore(now()->addDays($days));
        $silentNumbers = WhatsappNumber::silentSince(now()->subDays($silentDays));

        $expired = $this->checkTokens($accounts, $days);
        $this->checkSilence($silentNumbers, $silentDays);

        // No `finally` clearing the tenant here any more: the two places that
        // enter one do it through `Tenancy::runFor()`, which always leaves.
        // A second exit at this level would only be reachable if one of those
        // had failed to close — and it would hide that rather than fix it.
        //
        // Fails when something has already stopped: that is what makes it
        // show up in the scheduler's monitoring, not just in the log.
        return $expired->isEmpty() && $silentNumbers->isEmpty() ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return Collection<int, object>
     */
    private function checkTokens(Collection $accounts, int $days): Collection
    {
        if ($accounts->isEmpty()) {
            $this->info('No WhatsApp tokens expiring in the next '.$days.' days.');

            return $accounts;
        }

        $expired = $accounts->filter(fn (object $account) => $account->token_expires_at->isPast());

        foreach ($accounts as $account) {
            $this->report($account);
        }

        $this->table(
            ['Organization', 'WABA', 'Expires at', 'Status'],
            $accounts->map(fn (object $account) => [
                $account->organization_id,
                $account->waba_id,
                $account->token_expires_at->format('d/m/Y H:i'),
                $account->token_expires_at->isPast() ? 'EXPIRED' : $account->token_expires_at->diffForHumans(),
            ]),
        );

        return $expired;
    }

    private function checkSilence(Collection $silentNumbers, int $silentDays): void
    {
        if ($silentNumbers->isEmpty()) {
            $this->info('No WhatsApp numbers silent for more than '.$silentDays.' days.');

            return;
        }

        foreach ($silentNumbers as $number) {
            $this->reportSilence($number, $silentDays);
        }

        $this->table(
            ['Organization', 'Number', 'Last event', 'Silent for'],
            $silentNumbers->map(fn (object $number) => [
                $number->organization_id,
                $number->display_phone_number ?? $number->phone_number_id,
                $number->last_event_at->format('d/m/Y H:i'),
                $number->last_event_at->diffForHumans(),
            ]),
        );
    }

    /**
     * The tenant is entered only to put the organization's *name* in the log and
     * the e-mail — the accounts themselves came from a SECURITY DEFINER function,
     * outside any policy. `runFor` rather than a bare `useId()` so the loop's
     * next organization cannot inherit this one.
     */
    private function report(object $account): void
    {
        Tenancy::runFor($account->organization_id, function () use ($account) {
            $expired = $account->token_expires_at->isPast();

            Log::warning('Token do WhatsApp vencendo', [
                'organization_id' => $account->organization_id,
                'organization' => Tenancy::current()?->name,
                'waba_id' => $account->waba_id,
                'token_expires_at' => $account->token_expires_at->toIso8601String(),
                'expired' => $expired,
            ]);

            if (! $this->option('no-mail')) {
                $this->notify($account, $expired);
            }
        });
    }

    /**
     * Warns whoever can renew the connection, and whoever runs the team.
     *
     * Renewing is Embedded Signup run again from the handset whose line it is
     * — on that person's own home, never on /organizacao — so the line's owner
     * is the one who acts and gets the copy that links into the flow. The
     * administrators cannot do it for them; they get the copy naming whose line
     * it is. An administrator who owns the line gets only the first.
     * The log is for us; the e-mail is what reaches whoever needs to act.
     */
    private function notify(object $account, bool $expired): void
    {
        // The command runs every day, but the expiry does not change every day:
        // without this the customer would get seven identical e-mails in the week
        // before expiry, and the warning would become noise right when it matters
        // most. One nudge per state, renewed every seven days — the flip to
        // 'expired' has its own key and goes straight through.
        $alreadyWarned = ! Cache::add(
            'whatsapp-token-alert:'.$account->waba_id.':'.($expired ? 'expired' : 'expiring'),
            true,
            now()->addDays(7),
        );

        if ($alreadyWarned) {
            return;
        }

        // Inside the tenant (report() entered it), so the global scope and the
        // policy both see this organization's rows. Eager-loaded: one row.
        $numbers = WhatsappAccount::with('numbers.user')
            ->firstWhere('waba_id', $account->waba_id)
            ?->numbers ?? collect();

        $owners = $numbers->pluck('user')->filter()->unique('id')
            ->filter(fn (User $owner) => $owner->mailableAddress() !== null)
            ->values();

        $admins = $this->reachableAdmins()
            ->reject(fn (User $admin) => $owners->contains('id', $admin->id))
            ->values();

        if ($owners->isEmpty() && $admins->isEmpty()) {
            $this->reportUnreachable('token', $account->organization_id);

            return;
        }

        $organizationName = Tenancy::current()?->name ?? '';

        // The Mailables are ShouldQueue: this queues, it does not send right away.
        foreach ($owners as $owner) {
            Mail::to($owner->mailableAddress())->send(new WhatsappTokenExpiring(
                organizationName: $organizationName,
                wabaId: $account->waba_id,
                expiresAt: $account->token_expires_at,
                expired: $expired,
                recipientName: explode(' ', $owner->name)[0],
                reconnectUrl: route('profile.show', ['user' => $owner, 'abrir' => 'whatsapp']),
            ));
        }

        $lines = $numbers->map(fn (WhatsappNumber $number) => [
            'number' => $number->label(),
            'owner' => $number->user?->name,
        ])->values()->all();

        $admins->each(fn (User $admin) => Mail::to($admin->mailableAddress())->send(new WhatsappTokenExpiring(
            organizationName: $organizationName,
            wabaId: $account->waba_id,
            expiresAt: $account->token_expires_at,
            expired: $expired,
            lines: $lines,
        )));

        $this->line('  Warning queued for '.$owners->concat($admins)->map->mailableAddress()->join(', '));
    }

    private function reportSilence(object $number, int $silentDays): void
    {
        Tenancy::runFor($number->organization_id, function () use ($number, $silentDays) {
            Log::warning('Número do WhatsApp sem atividade', [
                'organization_id' => $number->organization_id,
                'organization' => Tenancy::current()?->name,
                'phone_number_id' => $number->phone_number_id,
                'last_event_at' => $number->last_event_at->toIso8601String(),
            ]);

            if (! $this->option('no-mail')) {
                $this->notifySilence($number, $silentDays);
            }
        });
    }

    /**
     * Same split as notify(): the line's owner is the one who can act — open
     * the WhatsApp Business app on that phone, or reconnect from their own
     * home if the connection already dropped — and gets the copy that links
     * there. The administrators get the one naming whose line it is.
     */
    private function notifySilence(object $number, int $silentDays): void
    {
        // One nudge per number every seven days — silence does not change
        // day to day, and the command runs daily.
        $alreadyWarned = ! Cache::add(
            'whatsapp-silence-alert:'.$number->phone_number_id,
            true,
            now()->addDays(7),
        );

        if ($alreadyWarned) {
            return;
        }

        // Inside the tenant (reportSilence() entered it). Eager-loaded: one row.
        $owner = WhatsappNumber::with('user')
            ->firstWhere('phone_number_id', $number->phone_number_id)
            ?->user;

        $reachableOwner = $owner?->mailableAddress() !== null ? $owner : null;

        $admins = $this->reachableAdmins()
            ->reject(fn (User $admin) => $admin->is($reachableOwner))
            ->values();

        if ($reachableOwner === null && $admins->isEmpty()) {
            $this->reportUnreachable('silence', $number->organization_id);

            return;
        }

        $organizationName = Tenancy::current()?->name ?? '';
        $numberLabel = $number->display_phone_number ?? $number->phone_number_id;

        if ($reachableOwner) {
            Mail::to($reachableOwner->mailableAddress())->send(new WhatsappNumberSilent(
                organizationName: $organizationName,
                numberLabel: $numberLabel,
                lastEventAt: $number->last_event_at,
                silentDays: $silentDays,
                recipientName: explode(' ', $reachableOwner->name)[0],
                reconnectUrl: route('profile.show', ['user' => $reachableOwner, 'abrir' => 'whatsapp']),
            ));
        }

        $admins->each(fn (User $admin) => Mail::to($admin->mailableAddress())->send(new WhatsappNumberSilent(
            organizationName: $organizationName,
            numberLabel: $numberLabel,
            lastEventAt: $number->last_event_at,
            silentDays: $silentDays,
            ownerName: $owner?->name,
        )));

        $recipients = collect([$reachableOwner])->filter()->concat($admins);
        $this->line('  Silence warning queued for '.$recipients->map->mailableAddress()->join(', '));
    }

    /**
     * The administrators an alert can actually reach: those with a verified
     * address. An unverified one receives nothing (`User::mailableAddress()`),
     * so the others are skipped rather than mailed.
     *
     * @return Collection<int, User>
     */
    private function reachableAdmins(): Collection
    {
        return User::admins()->get()->filter(fn (User $admin) => $admin->mailableAddress() !== null)->values();
    }

    /**
     * Nobody to tell is the outage these alerts exist to announce, so it goes
     * to Flare rather than to a log line nobody reads. See
     * {@see AlertHasNoRecipient}.
     */
    private function reportUnreachable(string $alert, int $organizationId): void
    {
        rescue(fn () => report(AlertHasNoRecipient::forOrganization($alert, $organizationId)), report: false);

        $this->warn("  Nobody to warn in organization #{$organizationId}: no administrator has a verified e-mail.");
    }
}
