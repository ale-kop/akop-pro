<?php

namespace App\Actions\LinkedDevice;

use App\Enums\AgendaEntrySource;
use App\Jobs\AnalyzeConversationHistory;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\User;
use App\Models\WhatsappLinkedDevice;
use App\Support\LinkedDevice\Sidecar;
use Illuminate\Support\Facades\DB;

/**
 * "Pessoal": a chat the direct connection wrote turns out to be family or a friend. What it
 * wrote from that seller's WhatsApp is deleted for good, and the number is
 * excluded in the sidecar so nothing from it is written again (direct-connection/README.md,
 * "Consent: triage at pairing, automatic after").
 *
 * The exclusion goes first: if the sidecar cannot take it, nothing is deleted
 * and the seller is told to try again, rather than ending up with rows gone
 * and the next message written anyway.
 *
 * The summaries the AI wrote from those messages go either way. A rolling read
 * carries its previous summary forward and reads only rows newer than its mark,
 * so one left standing would keep what the chat said for good. A customer left
 * with nothing — no other message, no negócio, no task — was never a customer
 * and goes too; one that is a customer through some other door keeps its record,
 * and its summary is read again from nothing.
 *
 * The agenda entries the scan wrote from those messages go too, for the same
 * reason: each one quotes the message it came from in its description, and an
 * ordinary message delete leaves the entry standing on purpose
 * (`interaction_id` is `nullOnDelete`). Without this, a task quoting a relative's
 * words outlived the chat, and kept the "customer" alive as well (audit of
 * 2026-11-19). Entries a person typed stay, because they are the person's own.
 * Highlights need nothing here, since their foreign key cascades.
 */
class MarkChatPersonal
{
    public function __construct(private readonly Sidecar $sidecar) {}

    /** @return int how many messages were deleted */
    public function handle(Customer $customer, User $seller): int
    {
        $devices = WhatsappLinkedDevice::where('user_id', $seller->id)->get(['id', 'ended_at']);
        $rows = $this->rows($customer, $devices->pluck('id')->all());

        if ($rows->isEmpty()) {
            return 0;
        }

        foreach ($devices->whereNull('ended_at') as $device) {
            $this->sidecar->exclude($device->id, $customer->whatsapp_number);
        }

        $customerGone = DB::transaction(function () use ($customer, $rows) {
            // forceDelete, one model at a time: a soft delete would keep the
            // words of a personal conversation in the table, and a query-builder
            // delete would leave its files behind (MediaLibrary deletes them on
            // the model's own delete).
            $customer->agendaEntries()
                ->withTrashed()
                ->where('source', AgendaEntrySource::Auto)
                ->whereIn('interaction_id', $rows->modelKeys())
                ->get()
                ->each->forceDelete();

            $rows->each->forceDelete();

            $customer->conversationInsights()->get()->each->forceDelete();

            if ($customer->interactions()->exists() || $customer->deals()->exists() || $customer->agendaEntries()->exists()) {
                return false;
            }

            $customer->delete();

            return true;
        });

        if (! $customerGone) {
            AnalyzeConversationHistory::queueFor($customer->refresh());
        }

        return $rows->count();
    }

    /** Rows the direct connection wrote for this customer from these devices. */
    public function rows(Customer $customer, array $deviceIds)
    {
        return $deviceIds === [] ? collect() : $this->query($customer, $deviceIds)->get();
    }

    /**
     * Whether there is anything to offer, asked of the database: the timeline
     * shows a page of the history, and a linked-device row past that page is
     * still one the seller may call personal.
     */
    public function hasRows(Customer $customer, array $deviceIds): bool
    {
        return $deviceIds !== [] && $this->query($customer, $deviceIds)->exists();
    }

    private function query(Customer $customer, array $deviceIds)
    {
        return $customer->interactions()
            ->where('metadata->source', Interaction::SOURCE_LINKED_DEVICE)
            // `->>` reads text, so the ids are compared as text.
            ->whereIn('metadata->linked_device_id', array_map('strval', $deviceIds));
    }
}
