<?php

namespace App\Http\Controllers\Organization;

use App\Actions\Media\SyncAvatar;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organization\UpdateHistoryImportRequest;
use App\Http\Requests\Organization\UpdateOrganizationRequest;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use App\View\Components\Organization\HistoryImport;
use App\View\Components\Organization\MemberList;
use App\View\Components\Organization\NumberList;
use App\View\Components\Profile\OrgBrand;
use App\View\Components\Profile\WhatsappSetup;
use App\View\Components\Profile\WhatsappSetupEntry;
use App\View\Components\Whatsapp\ConnectCard;
use Illuminate\Http\Request;

/**
 * Organization management screen: data, team and WhatsApp numbers.
 */
class OrganizationController extends Controller
{
    public function index(Request $request)
    {
        $organization = $this->current();

        // The whole screen is management: whoever neither administers nor
        // manages has nothing to see here (the link does not show in the
        // navigation either).
        $this->authorize('viewAny', User::class);

        if ($request->wantsJson()) {
            return response()->json([
                'updatableSlots' => [MemberList::slot(), NumberList::slot()],
            ]);
        }

        // See ProfileController::show — a single model, a lazy load strict mode
        // does not report.
        $organization->loadMissing('media', 'historyImportDecidedBy');

        return view('organization.index', [
            'organization' => $organization,
            'members' => MemberList::query(),
            'numbers' => NumberList::query(),
            'canManageTeam' => $request->user()->can('create', User::class),
        ]);
    }

    public function update(UpdateOrganizationRequest $request, SyncAvatar $syncAvatar)
    {
        $organization = $this->current();

        $this->authorize('update', $organization);

        $organization->fill($request->safe()->only(['name', 'business_description', 'products_services']));

        if ($request->has(['show_brand_name']) || $request->has(['show_brand_mark'])) {
            $organization->setBrandVisibility(
                $request->has('show_brand_name') ? $request->boolean('show_brand_name') : null,
                $request->has('show_brand_mark') ? $request->boolean('show_brand_mark') : null,
            );
        }

        $organization->save();

        $syncAvatar->handle(
            $organization,
            $request->file('avatar'),
            $request->boolean('remove_avatar'),
        );

        return response()->json([
            'message' => 'Dados da organização atualizados.',
            'type' => 'success',
            // The name/logo swap on the dashboard is a slot, not a `reload`:
            // no reason to interrupt with the alert-modal a `reload` response
            // would otherwise trigger just for a toast-worthy change. Also
            // covers a plain name edit, which the same block renders.
            'updatableSlots' => [OrgBrand::slot($organization, $request->user()->can('update', $organization))],
        ]);
    }

    /**
     * The LGPD decision about the Coexistence history.
     *
     * Its own endpoint, rather than one more field in the data form: saving the
     * organization's name must not carry along an irreversible choice about a
     * third party's data. It applies to future connections only — Meta's window
     * is 24h and does not reopen, so changing it here neither imports nor erases
     * the past of an already-connected number.
     */
    public function updateHistoryImport(UpdateHistoryImportRequest $request)
    {
        $organization = $this->current();

        $this->authorize('update', $organization);

        $organization->update([
            'import_whatsapp_history' => $request->boolean('import_whatsapp_history'),
            // Always rewritten, including when the choice repeats the previous
            // one: reaffirming the decision is a new act, and its date is what
            // counts.
            'import_whatsapp_history_decided_at' => now(),
            'import_whatsapp_history_decided_by' => $request->user()->id,
        ]);

        return response()->json([
            'message' => $organization->import_whatsapp_history
                ? 'Os próximos números conectados vão importar o histórico do celular.'
                : 'Os próximos números conectados não vão importar o histórico do celular.',
            'type' => 'success',
            // Every screen showing this decision, rendered: the setup card on
            // the home (whose Conectar it unlocks), the setting in
            // /organization and the evidence screen's connect card. Whichever
            // is not on the page is ignored by the client. Returning them saves
            // the JS from reassembling the sentence and the `disabled` on its
            // own — the server remains the only one saying whether connecting
            // is possible.
            'updatableSlots' => $this->decisionSlots($request->user()),
        ]);
    }

    /**
     * The cards showing the decision, re-rendered from the database.
     *
     * The decision is editable on the home's setup card, in `/organization`
     * and on the evidence screen, and nothing stops two of them from being open
     * at once — a stale card would show a choice that is no longer the stored
     * one, and it is while looking at it that the admin clicks Conectar. The
     * connecting screens ask for this when the tab regains focus.
     */
    public function showHistoryImport(Request $request)
    {
        $organization = $this->current();

        // `update`, not `view`: the cards carry the Embedded Signup
        // configuration id, and only an admin is handed the endpoints that use
        // it. `view` would let anyone in the organization pull that HTML.
        $this->authorize('update', $organization);

        return response()->json([
            'updatableSlots' => $this->decisionSlots($request->user()),
        ]);
    }

    /**
     * @return list<array{id: string, content: string}>
     */
    private function decisionSlots(User $user): array
    {
        return [WhatsappSetup::slot($user), HistoryImport::slot(), ConnectCard::slot(), WhatsappSetupEntry::slot($user)];
    }

    /**
     * The organization comes from the tenant, not from the URL: the user has
     * only one, and an id in the route would be one more thing to authorize.
     */
    private function current(): Organization
    {
        return Tenancy::current() ?? abort(403);
    }
}
