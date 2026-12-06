<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Models\WhatsappAccount;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Http;

/**
 * The Graph API as Embedded Signup sees it, plus the two bits of setup every
 * onboarding test needs.
 *
 * It lived duplicated in `WhatsAppEmbeddedSignupTest` and
 * `WhatsAppSignupSessionTest` — a fixture describing the *same* Meta account
 * (same WABA, same four numbers) written twice, which is how one side ends up
 * answering something the other does not and the two suites start disagreeing
 * about what Meta returns.
 *
 * `setUpFakesWhatsAppGraph` is called by Laravel on its own: `setUpTraits()`
 * looks for `setUp` + the trait's name.
 */
trait FakesWhatsAppGraph
{
    protected const WABA = 'WABA-DO-CLIENTE';

    protected function setUpFakesWhatsAppGraph(): void
    {
        config()->set('services.whatsapp', [
            'graph_url' => 'https://graph.facebook.com',
            'graph_version' => 'v23.0',
            'app_id' => 'app-id',
            'app_secret' => 'app-secret',
        ]);

        // Patterns unmatched in Http::fake would really go out to the Graph API.
        Http::preventStrayRequests();
    }

    /**
     * @param  array<int, string>  $wabaIds  Every WABA the client authorized in the pass.
     * @param  int  $expiresAt  Meta's own convention: 0 is a token that does not expire.
     */
    protected function fakeGraph(array $wabaIds = [self::WABA], int $expiresAt = 0): void
    {
        $numbersOf = fn (string $wabaId) => Http::response([
            'data' => $wabaId === self::WABA
                ? [
                    ['id' => '2222', 'display_phone_number' => '+55 20 98888-0001', 'verified_name' => 'AKOP Pro'],
                    ['id' => '3333', 'display_phone_number' => '+55 20 98888-0002', 'verified_name' => 'AKOP Pro'],
                ]
                : [
                    ['id' => '4444', 'display_phone_number' => '+55 20 98888-0003', 'verified_name' => 'AKOP Pro'],
                    ['id' => '5555', 'display_phone_number' => '+55 20 98888-0004', 'verified_name' => 'AKOP Pro'],
                ],
        ]);

        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'token-do-cliente']),
            '*/debug_token*' => Http::response([
                'data' => [
                    'expires_at' => $expiresAt,
                    'granular_scopes' => [
                        ['scope' => 'whatsapp_business_management', 'target_ids' => $wabaIds],
                    ],
                ],
            ]),
            '*/'.self::WABA.'/phone_numbers*' => $numbersOf(self::WABA),
            '*/SEGUNDO-WABA/phone_numbers*' => $numbersOf('SEGUNDO-WABA'),
            '*/subscribed_apps' => Http::response(['success' => true]),
            // A number Meta has just onboarded and its listing does not show
            // yet — the connecting person's own handset, read directly by
            // `ConnectWhatsappAccount` to check the line.
            '*/9999?*' => Http::response(['id' => '9999', 'display_phone_number' => '+55 20 98888-0001']),
            // After the patterns above: this one would match them too.
            '*' => Http::response(['owner_business_info' => ['id' => 'business-1']]),
        ]);
    }

    /**
     * The login handset of whoever connects in these tests — the first number
     * of the fake WABA (`2222`), because the line connected has to be the
     * connecting person's own handset (`ConnectWhatsappAccount`).
     */
    protected const HANDSET = '5520988880001';

    /**
     * An admin with the history decision already on record, paired to the
     * handset the fake WABA holds.
     *
     * `finish` refuses a connection from an organization that never answered —
     * Meta's import window is 24h and does not reopen, so the choice precedes the
     * onboarding. See EmbeddedSignupController::finish.
     */
    /**
     * The WABAs on record already, so the completion is a renewal. Embedded
     * Signup connects nothing new for anybody but the superadmin
     * (`ConnectWhatsappAccount::guardOnlyRenewals()`): a new number connects
     * through the direct connection, and what is left of Meta's flow is renewing these.
     *
     * @param  list<string>  $wabaIds
     */
    protected function alreadyConnected(User $owner, array $wabaIds = [self::WABA]): void
    {
        foreach ($wabaIds as $wabaId) {
            WhatsappAccount::create(['user_id' => $owner->id, 'waba_id' => $wabaId, 'access_token' => 'token-antigo']);
        }
    }

    protected function admin(bool $importHistory = false, ?string $handset = self::HANDSET): User
    {
        $admin = User::factory()->admin()->create([
            'whatsapp_number' => $handset,
            'whatsapp_verified_at' => $handset ? now() : null,
        ]);

        Tenancy::current()->update([
            'import_whatsapp_history' => $importHistory,
            'import_whatsapp_history_decided_at' => now(),
            'import_whatsapp_history_decided_by' => $admin->id,
        ]);

        return $admin;
    }
}
