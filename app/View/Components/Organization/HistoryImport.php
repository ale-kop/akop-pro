<?php

namespace App\View\Components\Organization;

use App\Support\Tenancy;
use App\View\Components\Concerns\Renderable;
use Illuminate\View\Component;

/**
 * "Histórico do celular" in `/organization` — the LGPD decision about importing
 * a newly connected number's existing conversations, as a setting of the
 * organization.
 *
 * It applies to both channels. For the direct connection, "não importar" pairs without the
 * history (`PairLinkedDevice::importsHistory()`), while "importar" and
 * undecided both go to the seller's triage with it — the seller still keeps
 * personal chats out, chat by chat, either way. For a Coexistence renewal it
 * is asked before Meta's popup, since that import window never reopens.
 *
 * An administrator decides or revises it here. The radios start unchecked
 * until a decision exists and the request requires one, so an empty Salvar
 * records no "não importar" nobody chose.
 */
class HistoryImport extends Component
{
    use Renderable;

    public const SLOT_ID = 'organization-history-import-slot';

    public static function slot(): array
    {
        return (new static)->toSlot();
    }

    public function render()
    {
        $organization = Tenancy::current()?->loadMissing('historyImportDecidedBy');

        return view('organization.partials.history-import', [
            'slotId' => static::SLOT_ID,
            'organization' => $organization,
            'decided' => (bool) $organization?->hasDecidedAboutHistoryImport(),
            'canEdit' => $organization !== null && (bool) auth()->user()?->can('update', $organization),
        ]);
    }
}
