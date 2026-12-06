<?php

namespace App\Enums;

/**
 * What produced a billable act.
 *
 * `kind` and `payer` are derived here rather than stored by the caller, so an
 * impossible row — an AI call charged to the organization, a customer's own
 * message charged to AKOP — cannot be written by getting one argument wrong at
 * one call site.
 */
enum UsageFeature: string
{
    // --------------------------------------------------------------- AI calls
    case Briefing = 'briefing';
    case ConversationInsight = 'conversation_insight';
    case AssistantIntent = 'assistant_intent';
    case Transcription = 'transcription';

    /** Reading a settled conversation for a request the customer is still waiting on. */
    case PendingRequest = 'pending_request';

    /** Deciding whether to reach out to one customer now, and with what. */
    case Recommendation = 'recommendation';

    /** Answering something a salesperson asked about one customer, in their own words. */
    case CustomerAnswer = 'customer_answer';

    /** The retired shadow customer memory. Kept because past usage rows name it. */
    case CustomerMemory = 'customer_memory';

    // ------------------------------------------------------ WhatsApp outbound

    /** A free-form answer from AKOP Pro's own number to a salesperson. */
    case AssistantReply = 'assistant_reply';

    /** An approved UTILITY template — the digest, a delivery failure alert. */
    case NoticeTemplate = 'notice_template';

    /** A message sent to a customer through the organization's own number. */
    case CustomerMessage = 'customer_message';

    /** "Novo acesso confirmado" after a handset sign-in, and the answer to `ENCERRAR`. */
    case AccessNotice = 'access_notice';

    /** The question and the answer of a change of organization (`ENTRAR <code>`, `TROCAR`). */
    case OrganizationMove = 'organization_move';

    public function kind(): UsageKind
    {
        return match ($this) {
            self::Briefing,
            self::ConversationInsight,
            self::AssistantIntent,
            self::Transcription,
            self::PendingRequest,
            self::Recommendation,
            self::CustomerAnswer,
            self::CustomerMemory => UsageKind::AiCall,

            self::AssistantReply,
            self::NoticeTemplate,
            self::CustomerMessage,
            self::AccessNotice,
            self::OrganizationMove => UsageKind::WhatsappOutbound,
        };
    }

    /**
     * Who actually pays for it.
     *
     * The distinction is the whole point of the meter: AKOP pays the model
     * provider and pays Meta for what the assistant sends from its own number.
     * What a salesperson sends through their organization's connected number
     * goes on that organization's own WABA bill — real usage, somebody else's
     * money.
     */
    public function payer(): UsagePayer
    {
        return $this === self::CustomerMessage
            ? UsagePayer::Organization
            : UsagePayer::Akop;
    }

    /**
     * Which of Meta's rate categories this lands in — null for an AI call.
     *
     * It is also the guard that keeps the two meters apart. Both halves name
     * their feature through the same `Measured` context, so a WhatsApp
     * listener asking for the category of `briefing` gets null and refuses to
     * write, instead of recording a message under an AI feature because a
     * value outlived the call that set it.
     */
    public function whatsappCategory(): ?WhatsAppCategory
    {
        return match ($this) {
            // Every template the assistant sends is created UTILITY by
            // `assistant:install-templates`, and a test holds the two together
            // — a MARKETING template added later has to change both or fail.
            self::NoticeTemplate => WhatsAppCategory::Utility,

            // Both are free-form text inside an open 24h window, which is what
            // Meta calls a service message. Free today; billed from
            // 2026-10-01.
            self::AssistantReply,
            self::CustomerMessage,
            self::AccessNotice,
            self::OrganizationMove => WhatsAppCategory::Service,

            default => null,
        };
    }

    /**
     * The `config('services.…')` entry that says which model this feature runs
     * on — null for a WhatsApp send, which has no model.
     */
    public function serviceConfigKey(): ?string
    {
        return match ($this) {
            self::AssistantIntent => 'assistant',
            // The model the automatic read runs on, since that is what it
            // would be if it passes.
            self::CustomerMemory => 'conversation_insight',
            default => $this->kind() === UsageKind::AiCall ? $this->value : null,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Briefing => 'Briefing de vendas',
            self::ConversationInsight => 'Histórico de conversas',
            self::AssistantIntent => 'Assistente — entender o pedido',
            self::Transcription => 'Transcrição de áudio',
            self::PendingRequest => 'Pedidos sem resposta',
            self::Recommendation => 'O que fazer com o cliente',
            self::CustomerAnswer => 'Pergunta sobre o cliente',
            self::CustomerMemory => 'Memória do cliente (em teste)',
            self::AssistantReply => 'Assistente — resposta',
            self::NoticeTemplate => 'Assistente — aviso',
            self::CustomerMessage => 'Mensagem ao cliente',
            self::AccessNotice => 'Aviso de acesso à conta',
            self::OrganizationMove => 'Troca de organização',
        };
    }
}
