<?php

namespace Tests\Feature;

use App\Actions\WhatsApp\SendWhatsAppTemplate;
use App\Exceptions\WhatsAppApiException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Templates are the only way a proactive notice reaches anybody: free-form text
 * is refused outside 24h of the recipient's last message, and every notice this
 * app sends is by definition outside it.
 */
class SendWhatsAppTemplateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.graph_url', 'https://graph.facebook.com');
        config()->set('services.whatsapp.graph_version', 'v23.0');
        config()->set('services.whatsapp.assistant.phone_number_id', 'ASSISTANT-NUMBER-ID');
        config()->set('services.whatsapp.assistant.token', 'assistant-token');
        // The customer-facing number must never be the one that carries a
        // notice: it belongs to the salesperson's WABA, not to ours.
        config()->set('services.whatsapp.phone_number_id', 'CUSTOMER-NUMBER-ID');
        config()->set('services.whatsapp.token', 'customer-token');

        Http::preventStrayRequests();
    }

    public function test_it_sends_through_akop_pros_own_number(): void
    {
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.SENT']]])]);

        $result = app(SendWhatsAppTemplate::class)
            ->handle('+55 (20) 98888-0001', 'clientes_parados', ['Ana', '4', 'Marcos', '28/07']);

        $this->assertSame('wamid.SENT', $result['messages'][0]['id']);

        Http::assertSent(function ($request) {
            $this->assertStringContainsString('/ASSISTANT-NUMBER-ID/messages', $request->url());
            $this->assertStringNotContainsString('CUSTOMER-NUMBER-ID', $request->url());
            $this->assertSame('Bearer assistant-token', $request->header('Authorization')[0]);

            $this->assertSame('template', $request['type']);
            $this->assertSame('5520988880001', $request['to']);
            $this->assertSame('clientes_parados', $request['template']['name']);
            $this->assertSame('pt_BR', $request['template']['language']['code']);

            $this->assertSame(
                ['Ana', '4', 'Marcos', '28/07'],
                array_column($request['template']['components'][0]['parameters'], 'text'),
            );

            return true;
        });
    }

    /**
     * A template with no placeholders must not carry an empty `components`
     * array — Meta reads that as a parameter-count mismatch and refuses.
     */
    public function test_it_omits_components_when_the_template_takes_no_parameters(): void
    {
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.SENT']]])]);

        app(SendWhatsAppTemplate::class)->handle('5520988880001', 'algum_modelo');

        Http::assertSent(fn ($request) => ! isset($request['template']['components']));
    }

    /**
     * Meta refuses a body parameter carrying a line break, a tab or 4+ spaces
     * (errors 132000/131008), and it refuses it hours later, in a queue, with
     * nobody watching. Failing at the call site names the offending value.
     */
    public function test_it_refuses_a_parameter_that_meta_would_reject(): void
    {
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.SENT']]])]);

        foreach (["Marcos\nSilva", "Marcos\tSilva", 'Marcos     Silva', "Marcos\r\nSilva"] as $bad) {
            try {
                app(SendWhatsAppTemplate::class)->handle('5520988880001', 'clientes_parados', [$bad]);
                $this->fail('Expected the parameter to be refused: '.json_encode($bad));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('line break', $e->getMessage());
            }
        }

        // Nothing may leave: the point is to stop before spending the call.
        Http::assertNothingSent();
    }

    public function test_a_single_space_is_still_a_valid_parameter(): void
    {
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.SENT']]])]);

        app(SendWhatsAppTemplate::class)
            ->handle('5520988880001', 'clientes_parados', ['Marcos Silva Junior']);

        Http::assertSent(fn ($request) => $request['template']['components'][0]['parameters'][0]['text'] === 'Marcos Silva Junior');
    }

    public function test_it_raises_the_graph_error_when_meta_refuses(): void
    {
        Http::fake(['*' => Http::response([
            'error' => ['message' => 'Template name does not exist', 'code' => 132001],
        ], 400)]);

        $this->expectException(WhatsAppApiException::class);
        $this->expectExceptionMessage('Template name does not exist');

        app(SendWhatsAppTemplate::class)->handle('5520988880001', 'nao_existe', ['Ana']);
    }
}
