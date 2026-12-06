<?php

namespace App\View\Components\Whatsapp;

use App\Models\Organization;
use App\Services\DashboardOverviewService;
use App\Support\Tenancy;
use App\View\Components\Concerns\Renderable;
use Illuminate\View\Component;

/**
 * The card for connecting WhatsApp Business, with the LGPD decision about the
 * history built into it.
 *
 * It is a slot because the state it shows may have changed elsewhere: the same
 * decision is editable in `/organization`, and nothing stops both screens from
 * being open at once. A stale card would show "the history will be imported"
 * with the database saying the opposite — and it is while looking at that
 * sentence that the admin clicks Conectar. The server renders the truth; the JS
 * only asks for the slot again.
 */
class ConnectCard extends Component
{
    use Renderable;

    public const SLOT_ID = 'whatsapp-connect-card-slot';

    public ?Organization $organization;

    /** @var array<string, mixed> */
    public array $signup;

    /**
     * The only number this screen can connect: the signed-in person's own
     * login handset (`ConnectWhatsappAccount` refuses any other). Null when
     * they have not paired one, and then there is no button to offer.
     */
    public ?string $handset;

    /**
     * The state of the line already connected for that handset, read the way
     * the dashboard reads it: `connected` (nothing to offer — the button would
     * be a second connection of the same number), `token_expired` or `silent`
     * (offered again, as a reconnection), or null when there is none yet.
     */
    public ?string $lineState = null;

    public function __construct()
    {
        $this->organization = Tenancy::current()?->loadMissing('historyImportDecidedBy');

        $user = auth()->user();
        $this->handset = $user?->hasVerifiedWhatsapp() ? $user->whatsapp_number : null;

        if ($this->handset) {
            $health = app(DashboardOverviewService::class)->whatsappHealth($user);

            $this->lineState = $health['number'] ? ($health['issue'] ?? 'connected') : null;
        }

        $this->signup = [
            'appId' => config('services.whatsapp.app_id'),
            'configId' => config('services.whatsapp.signup_config_id'),
            'graphVersion' => config('services.whatsapp.graph_version'),
            'sessionUrl' => route('whatsapp.signup.session'),
            'finishUrl' => route('whatsapp.signup.finish'),
            // Saves the decision before the popup opens.
            'historyUrl' => route('organization.history-import.update'),
            // Returns this slot already rendered, so the card lines up with the
            // database again when the tab regains focus.
            'historyStateUrl' => route('organization.history-import.show'),
        ];
    }

    public static function slot(): array
    {
        return (new static)->toSlot();
    }

    public function render()
    {
        return view('whatsapp.partials.connect-card', ['slotId' => static::SLOT_ID]);
    }
}
