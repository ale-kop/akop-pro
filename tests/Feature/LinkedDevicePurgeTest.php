<?php

namespace Tests\Feature;

use App\Enums\InteractionType;
use App\Models\AgendaEntry;
use App\Models\Company;
use App\Models\ConversationInsight;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Interaction;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * The one-shot that clears the direct connection's first run: every row it wrote goes, and
 * so does every customer born only from those rows — never one a person or
 * another channel had a hand in.
 */
class LinkedDevicePurgeTest extends TestCase
{
    use RefreshesTenantDatabase;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media');
        $this->seller = User::factory()->create();
        Tenancy::useId($this->seller->organization_id);
    }

    private function customer(string $number, array $attributes = []): Customer
    {
        return Customer::create([
            'name' => '+'.$number,
            'whatsapp_number' => $number,
            'created_by' => $this->seller->id,
            'assigned_to' => $this->seller->id,
            ...$attributes,
        ]);
    }

    private function message(Customer $customer, ?string $source = Interaction::SOURCE_LINKED_DEVICE): Interaction
    {
        return Interaction::create([
            'customer_id' => $customer->id,
            'user_id' => $this->seller->id,
            'type' => InteractionType::WhatsApp,
            'content' => 'feliz ano novo',
            'occurred_at' => now()->subYears(5),
            'metadata' => array_filter(['source' => $source, 'direction' => 'in']),
        ]);
    }

    private function purge(): void
    {
        (require database_path('migrations/2026_11_03_083333_purge_akop_zap_first_run.php'))->up();
    }

    public function test_a_customer_born_only_from_akop_zap_goes_with_what_the_ai_made_of_it(): void
    {
        $born = $this->customer('5520900000001');
        $this->message($born);
        AgendaEntry::create(['customer_id' => $born->id, 'title' => 'Responder', 'source' => 'auto']);
        Deal::start($born, ['title' => 'Apartamento', 'user_id' => $this->seller->id]);
        ConversationInsight::create(['customer_id' => $born->id, 'status' => 'done', 'content' => ['summary' => 'x']]);

        $this->purge();

        $this->assertSame(0, Customer::withTrashed()->count());
        $this->assertSame(0, Interaction::withTrashed()->count());
        $this->assertSame(0, AgendaEntry::withTrashed()->count());
        $this->assertSame(0, Deal::count());
        $this->assertSame(0, ConversationInsight::count());
    }

    public function test_a_customer_anybody_else_touched_keeps_everything_but_akop_zaps_rows(): void
    {
        $webhook = $this->customer('5520900000002');
        $this->message($webhook);
        $kept = $this->message($webhook, null);

        $task = $this->customer('5520900000003');
        $this->message($task);
        AgendaEntry::create(['customer_id' => $task->id, 'title' => 'Ligar', 'source' => 'manual']);

        $company = $this->customer('5520900000004', ['company_id' => Company::create(['name' => 'Obra'])->id]);
        $this->message($company);

        $priced = $this->customer('5520900000005');
        $this->message($priced);
        Deal::start($priced, ['title' => 'Casa', 'user_id' => $this->seller->id])
            ->forceFill(['value_cents' => 100_00, 'value_source' => 'informed'])->save();

        $this->customer('5520900000006');

        $this->purge();

        $this->assertSame(5, Customer::count());
        $this->assertSame([$kept->id], Interaction::withTrashed()->pluck('id')->all());
        $this->assertSame(1, AgendaEntry::count());
    }

    public function test_the_files_akop_zap_stored_leave_the_disk(): void
    {
        $customer = $this->customer('5520900000007', ['email' => 'kept@example.com']);
        $row = $this->message($customer);
        $path = tempnam(sys_get_temp_dir(), 'purge-');
        file_put_contents($path, 'bytes');
        $media = $row->addMedia($path)->toMediaCollection(Interaction::ATTACHMENTS);
        Storage::disk('media')->assertExists($media->getPathRelativeToRoot());

        $this->purge();

        Storage::disk('media')->assertMissing($media->getPathRelativeToRoot());
        $this->assertSame(0, Interaction::withTrashed()->count());
        $this->assertSame(1, Customer::count());
    }
}
