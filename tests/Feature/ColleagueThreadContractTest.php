<?php

namespace Tests\Feature;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * A colleague thread is a `customers` row only its owner sees (README,
 * "Colleague conversations", "Privacy"), and the isolation is
 * application-level: RLS stops at the organization. Two lists hold it,
 * because no pattern can decide whether a query is safe and a list makes
 * somebody say so.
 *
 * - **The children.** `AgendaEntry` and `Interaction` carry no scope: a scope
 *   there hid the thread's own timeline and agenda from its owner and let
 *   Meta's redeliveries past the guard. So every file that starts one of their
 *   queries is named here with why it cannot show a thread to the wrong
 *   person.
 * - **The exits.** Every place that steps past the customer scope, or names
 *   the viewer through `visibleTo()` / `threadsOf()`.
 *
 * A new file fails until it is listed; a listed file that no longer matches
 * fails too, so the list cannot rot into cover for the next one.
 */
class ColleagueThreadContractTest extends TestCase
{
    /**
     * The models' own queries, and the tables reached past them: raw SQL and
     * the query builder carry no scope and no relation to drop one.
     */
    private const CHILD_QUERY = '/\b(AgendaEntry|Interaction)::(query|where[A-Za-z]*|with[A-Za-z]*|find[A-Za-z]*|first[A-Za-z]*|latest|oldest|count|exists|select|sole|on)\(|(?i:\b(from|join)\s+(interactions|agenda_entries)\b)|(table|join|from)\([\'"](interactions|agenda_entries)\b/';

    /** A join or a builder query on `customers` applies no global scope, so it is a way past this one. */
    private const EXIT = '/THREADS_SCOPE|visibleTo\(|threadsOf\(|Customer::withoutGlobalScopes\(|(?i:\b(from|join)\s+customers\b)|(table|join|from)\([\'"]customers\b/';

    /** File => why its agenda or message queries cannot show a thread to anyone but its owner. */
    private const CHILD_READERS = [
        'app/Actions/Agenda/RecordAppointments.php' => 'by customer_id, for the customer the scan picked; never runs for a thread',
        'app/Actions/Agenda/RecordPendingRequests.php' => 'by customer_id, for the customer the scan picked',
        'app/Actions/Assistant/Commands/CompleteTaskCommand.php' => 'constrained to the seller: the customer\'s assigned_to',
        'app/Actions/Assistant/Commands/UndoCommand.php' => 'an id the seller\'s own last write holds, put through CustomerPolicy',
        'app/Actions/Deals/RecordDealFromConversation.php' => 'an id out of this customer\'s own reading; never runs for a thread',
        'app/Actions/FollowUp/AnswerFollowUp.php' => 'locks an id, then answers only what FollowUpQueue::reasonsFor() finds for the seller\'s own customer',
        'app/Actions/FollowUp/UndoFollowUpAnswer.php' => 'an id the seller\'s own answer holds, put through FollowUpAnswerPolicy',
        'app/Actions/LinkedDevice/ApplyLinkedDeviceChange.php' => 'a writer\'s key, on the conversation the owner\'s resolver found',
        'app/Actions/LinkedDevice/RecordLinkedDeviceMessages.php' => 'a writer\'s key',
        'app/Actions/WhatsApp/RecordOutboundMessage.php' => 'a writer\'s key (wa_message_id)',
        'app/Actions/WhatsApp/RecordWhatsAppEvent.php' => 'a writer\'s key: the redelivery guard and the receipts',
        'app/Console/Commands/ReportAgendaDuplicates.php' => 'constrained to the seller: the customer\'s assigned_to',
        'app/Jobs/AnalyzeConversationHistory.php' => 'a subquery for the customer the outer row already names, and the outer query carries the customer scope',
        'app/Jobs/BackfillConversationHighlights.php' => 'by customer_id, for a customer found through the customer scope — a thread is never one',
        'app/Jobs/ExtractCapturedDocumentText.php' => 'a job holding an id',
        'app/Jobs/HandleAssistantCommand.php' => 'an id from the seller\'s own offer, put through CustomerPolicy',
        'app/Jobs/NotifyFailedMessage.php' => 'a job holding an id; it tells the message\'s own sender',
        'app/Jobs/StoreWhatsAppAttachment.php' => 'a job holding an id',
        'app/Jobs/TranscribeWhatsAppAudio.php' => 'a job holding an id',
        'app/Models/ConversationHighlight.php' => 'a subquery for the last inbound message of the customer the outer row already names',
        'app/Policies/MediaPolicy.php' => 'the media\'s own message, whose customer it then authorizes',
        'app/Services/CalendarService.php' => 'constrained to the viewer: assigned_to, or Customer::visibleTo()',
        'app/Support/Conversation/ConversationWalk.php' => 'by customer_id; insights are never queued for a thread, and the shadow memory finds its customer through the customer scope',
        'app/Support/Experiments/NarrativeGateCorpus.php' => 'a writer\'s key, on customers it created itself in its own organization; never in production',
        'app/Services/Customers/ConversationSharing.php' => 'constrained to the link\'s owner (user_id) and customer; CustomerPolicy::share never offers a thread',
        'app/Services/Customers/Dossier.php' => 'by customer_id, for a customer ResolveCustomer found (threads never are)',
        'app/Services/DashboardOverviewService.php' => 'constrained to the viewer: the customer\'s assigned_to',
        'app/Services/FollowUpQueue.php' => 'constrained to the viewer: their own customers(), which carries the scope',
        'app/View/Components/Customers/Agenda.php' => 'by customer_id, for a customer the route bound through visibleTo()',
        'app/View/Components/Customers/Timeline.php' => 'by customer_id, for a customer the route bound through visibleTo()',
        'app/View/Components/Whatsapp/MessageLog.php' => 'constrained to the viewer: Customer::visibleTo()',
    ];

    /** File => why it steps past the customer scope or names the viewer. */
    private const EXITS = [
        'app/Models/Customer.php' => 'defines the scope, visibleTo() and threadsOf(), and binds routes through visibleTo()',
        'app/Models/AgendaEntry.php' => 'an entry\'s own customer: whoever reached the entry was allowed to',
        'app/Models/ConversationHighlight.php' => 'a highlight\'s own customer: whoever reached the highlight was allowed to',
        'app/Models/FollowUpAnswer.php' => 'an answer\'s own customer: whoever reached the answer was allowed to',
        'app/Models/Interaction.php' => 'a message\'s own customer: whoever reached the message was allowed to; and onItsSellersLine() reads that customer\'s seller, never a row',
        'app/Models/User.php' => 'the one writer of a thread\'s copy of the colleague\'s name',
        'app/Actions/Agenda/RecordPendingRequests.php' => 'the scan: a system path, threads are read for tasks',
        'app/Jobs/DetectPendingRequests.php' => 'a job holding an id the scan picked',
        'app/Actions/WhatsApp/ResolveWhatsAppCustomer.php' => 'the thread lookup and creation, for a definite owner',
        'app/Actions/Organizations/ConvertColleagueThreads.php' => 'finds the threads naming a member who left, to make them customers, in the owner\'s organization',
        'app/Actions/Organizations/RemoveMember.php' => 'deletes the removed member\'s own threads',
        'app/Http/Controllers/CustomerPersonalController.php' => 'whether the viewer\'s own row survived "Pessoal"',
        'app/View/Components/Customers/CustomerList.php' => 'the viewer\'s own threads, in their own group',
        'app/Services/CalendarService.php' => 'the team board, named for the viewer',
        'app/View/Components/Whatsapp/MessageLog.php' => 'the log, named for the viewer',
        'app/Support/PhoneDuplicates.php' => 'raw SQL on the owner connection; every query states kind = customer',
    ];

    public function test_every_agenda_and_message_reader_is_accounted_for(): void
    {
        $this->assertSame(
            $this->sorted(array_keys(self::CHILD_READERS)),
            $this->matching(self::CHILD_QUERY),
            'A file starts an AgendaEntry:: or Interaction:: query without being listed, or a listed one no '
            .'longer does. Those models carry no thread scope: say in CHILD_READERS why this query cannot '
            .'show a colleague thread to anybody but its owner — or constrain it with Customer::visibleTo().',
        );
    }

    public function test_every_way_past_the_customer_scope_is_accounted_for(): void
    {
        $this->assertSame(
            $this->sorted(array_keys(self::EXITS)),
            $this->matching(self::EXIT),
            'A file steps past the customer scope (or a raw customers query) without being listed, or a '
            .'listed one no longer does. Name it in EXITS with why a colleague thread reached there is the '
            .'viewer\'s own, or a system path holding an id.',
        );
    }

    /** The raw SQL has no scope to lean on, so every query on customers in it says so itself. */
    public function test_every_raw_customers_query_states_its_kind(): void
    {
        $sql = file_get_contents(base_path('app/Support/PhoneDuplicates.php'));

        $this->assertSame(substr_count($sql, 'FROM customers'), substr_count($sql, "kind = \\'customer\\'"));
    }

    /** @return list<string> */
    private function matching(string $pattern): array
    {
        $files = [];

        foreach (Finder::create()->files()->in(base_path('app'))->name('*.php') as $file) {
            if (preg_match($pattern, $file->getContents())) {
                $files[] = 'app/'.str_replace('\\', '/', $file->getRelativePathname());
            }
        }

        return $this->sorted($files);
    }

    /** @return list<string> */
    private function sorted(array $files): array
    {
        sort($files);

        return array_values($files);
    }
}
