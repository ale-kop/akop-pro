<?php

namespace Tests\Feature;

use App\Actions\WhatsApp\SyncSmbAppData;
use App\Exceptions\WhatsAppApiException;
use App\Jobs\ImportWhatsAppBusinessAppData;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * Importing the data that already existed on the phone can only be requested
 * within 24h of the Coexistence onboarding, and it does not repeat: getting this
 * wrong costs the customer's entire past, with no visible symptom afterwards.
 */
class SyncSmbAppDataTest extends TestCase
{
    use RefreshesTenantDatabase;

    public function test_it_asks_only_for_the_contacts_by_default(): void
    {
        Http::fake(['*' => Http::response(['success' => true])]);

        $account = $this->account();

        app(SyncSmbAppData::class)->handle($account, '2222');

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/2222/smb_app_data')
            && $request['messaging_product'] === 'whatsapp'
            && $request['sync_type'] === 'smb_app_state_sync');
    }

    /**
     * The history is what carries conversation content from data subjects who
     * never talked to AKOP Pro — it only goes out when the caller asks.
     */
    public function test_it_asks_for_the_history_when_the_import_is_enabled(): void
    {
        Http::fake(['*' => Http::response(['success' => true])]);

        app(SyncSmbAppData::class)->handle($this->account(), '2222', true);

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request['sync_type'] === 'history');
    }

    /**
     * The decision travels in the job, resolved by whoever dispatched it: what
     * counts is the choice in force when the number was connected, not whatever
     * is in the column the moment the worker picks up the queue.
     */
    public function test_the_job_imports_the_history_when_the_connection_decided_so(): void
    {
        Http::fake(['*' => Http::response(['success' => true])]);

        $account = $this->account();

        Tenancy::forget();

        (new ImportWhatsAppBusinessAppData($account->organization_id, '1111', '2222', true))
            ->handle(app(SyncSmbAppData::class));

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request['sync_type'] === 'history');
    }

    /**
     * With no authorization at dispatch, contacts only — and not even a lookup
     * of the column, which may have changed since.
     *
     * It runs with no ambient tenant on purpose: the worker is outside any
     * request, so the job has to enter the organization itself. Without that,
     * RLS hides the account and the import vanishes quietly — the same silence
     * as an import that simply did not happen.
     */
    public function test_the_job_skips_the_history_when_the_connection_did_not(): void
    {
        Http::fake(['*' => Http::response(['success' => true])]);

        $account = $this->account(importHistory: true);

        Tenancy::forget();

        (new ImportWhatsAppBusinessAppData($account->organization_id, '1111', '2222', false))
            ->handle(app(SyncSmbAppData::class));

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['sync_type'] === 'smb_app_state_sync');
    }

    public function test_it_fails_loudly_when_the_meta_refuses_the_sync(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'Janela expirada']], 400)]);

        $this->expectException(WhatsAppApiException::class);

        app(SyncSmbAppData::class)->handle($this->account(), '2222');
    }

    public function test_the_job_leaves_no_tenant_behind(): void
    {
        Http::fake(['*' => Http::response(['success' => true])]);

        $account = $this->account();

        Tenancy::forget();

        (new ImportWhatsAppBusinessAppData($account->organization_id, '1111', '2222', false))
            ->handle(app(SyncSmbAppData::class));

        $this->assertNull(Tenancy::current());
    }

    /**
     * Disconnected between the onboarding and the queue: there is nothing to
     * import, and throwing here would only fill failed_jobs with noise.
     */
    public function test_the_job_stops_quietly_when_the_account_is_gone(): void
    {
        Http::fake();

        $account = $this->account();

        Tenancy::forget();

        (new ImportWhatsAppBusinessAppData($account->organization_id, 'waba-que-sumiu', '2222', false))
            ->handle(app(SyncSmbAppData::class));

        Http::assertNothingSent();
    }

    /**
     * The retry budget is bounded by Meta's window, not by an attempt count:
     * insisting after the 24h from the onboarding is a guaranteed-refused
     * attempt, and `$tries` would end the job before the window even if the
     * failures were transient. `maxExceptions` is what keeps a permanent error
     * from spinning inside the window.
     */
    public function test_the_retry_budget_expires_with_metas_window(): void
    {
        $job = new ImportWhatsAppBusinessAppData(1, '1111', '2222', false);

        $this->assertTrue($job->retryUntil()->lessThan(now()->addHours(24)));
        $this->assertSame(5, $job->maxExceptions);
        $this->assertObjectNotHasProperty('tries', $job);
    }

    private function account(string $wabaId = '1111', bool $importHistory = false): WhatsappAccount
    {
        $user = User::factory()->create([
            'organization_id' => Organization::factory()->create([
                'import_whatsapp_history' => $importHistory,
            ]),
        ]);

        Tenancy::useId($user->organization_id);

        return WhatsappAccount::withoutGlobalScopes()->create([
            'organization_id' => $user->organization_id,
            'user_id' => $user->id,
            'waba_id' => $wabaId,
            'access_token' => 'token-do-cliente',
        ]);
    }
}
