<?php

namespace App\Http\Controllers\WhatsApp;

use App\Actions\WhatsApp\CreateMessageTemplate;
use App\Actions\WhatsApp\ListMessageTemplates;
use App\Actions\WhatsApp\SendWhatsAppMessage;
use App\Exceptions\WhatsAppApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\WhatsApp\SendMessageRequest;
use App\Http\Requests\WhatsApp\StoreMessageTemplateRequest;
use App\Models\WhatsappAccount;
use App\Support\WhatsApp\ActivityLog;
use App\View\Components\Whatsapp\ApiLog;
use App\View\Components\Whatsapp\MessageLog;
use App\View\Components\Whatsapp\TemplateList;
use Throwable;

/**
 * The screen used to record Meta's App Review video evidence: sending a message
 * (whatsapp_business_messaging) and creating a template
 * (whatsapp_business_management), each in its own recording.
 */
class WhatsAppDemoController extends Controller
{
    public function index(ListMessageTemplates $templates)
    {
        $this->authorize('manage', WhatsappAccount::class);

        // This screen has to open precisely when the Cloud API refuses — it is
        // the one that explains how to reconnect. Letting the exception bubble
        // lands in WhatsAppApiException's render(), which redirects to this same
        // route, which calls the API again: the loop the browser cuts off with
        // ERR_TOO_MANY_REDIRECTS. Only Meta's error is absorbed; anything else
        // bubbles up.
        ['templates' => $list, 'error' => $error] = rescue(
            fn () => ['templates' => $templates->handle(), 'error' => null],
            fn (Throwable $e) => $e instanceof WhatsAppApiException
                ? ['templates' => collect(), 'error' => $e]
                : throw $e,
        );

        return view('whatsapp.demo', [
            'templates' => $list,
            'apiError' => $error?->getMessage(),
            'tokenInvalid' => (bool) $error?->isInvalidToken(),
            'wabaId' => config('services.whatsapp.waba_id'),
            'phoneId' => config('services.whatsapp.phone_number_id'),
            'configured' => filled(config('services.whatsapp.token')),
            // Meta refuses a repeated template name, and each re-recording
            // creates one more: the date-time suffix guarantees a free name on
            // every load.
            'suggestedTemplateName' => 'akop_pro_boas_vindas_'.now()->format('ymd_Hi'),
        ]);
    }

    public function sendMessage(SendMessageRequest $request, SendWhatsAppMessage $send)
    {
        $this->authorize('manage', WhatsappAccount::class);

        $result = $send->handle($request->validated('to'), $request->validated('body'));

        return response()->json([
            'message' => 'Mensagem enviada — id '.($result['messages'][0]['id'] ?? '—'),
            'title' => 'WhatsApp',
            'updatableSlots' => [ApiLog::slot()],
        ]);
    }

    public function storeTemplate(StoreMessageTemplateRequest $request, CreateMessageTemplate $create)
    {
        $this->authorize('manage', WhatsappAccount::class);

        $result = $create->handle($request->validated());

        return response()->json([
            'message' => 'Modelo criado — status '.($result['status'] ?? 'PENDING'),
            'title' => 'WhatsApp',
            'updatableSlots' => [TemplateList::slot(), ApiLog::slot()],
        ]);
    }

    public function clearLog()
    {
        $this->authorize('manage', WhatsappAccount::class);

        ActivityLog::clear();

        return response()->json([
            'message' => 'Registro limpo.',
            'updatableSlots' => [ApiLog::slot()],
        ]);
    }

    /**
     * Polled by the message log so it can tail newly captured messages
     * without a page reload — see MessageLog and poll-slot.js.
     */
    public function messageLog()
    {
        $this->authorize('manage', WhatsappAccount::class);

        return response()->json([
            'updatableSlots' => [MessageLog::slot()],
        ]);
    }
}
