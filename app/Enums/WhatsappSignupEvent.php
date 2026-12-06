<?php

namespace App\Enums;

/**
 * Events the Embedded Signup popup emits through postMessage.
 *
 * Not a column cast: Meta adds events without warning, and an enum on the column
 * would make the novelty blow up on write instead of being recorded. The column
 * keeps the raw string; this enum exists for whoever needs to decide something
 * from it — same pattern as MessageStatus.
 */
enum WhatsappSignupEvent: string
{
    case Finish = 'FINISH';

    /**
     * Completion of a Coexistence onboarding: the number stays in the WhatsApp
     * Business app and arrives already registered, so the phone registration step
     * is skipped — and this is the event that triggers importing the phone's
     * data, inside the 24h window.
     */
    case FinishBusinessAppOnboarding = 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING';

    case Cancel = 'CANCEL';
    case Error = 'ERROR';

    /**
     * The only value here that Meta does not send — we do.
     *
     * The popup can fail on an error rendered *inside* Meta's own window (an
     * invalid business id, for one) and emit no postMessage whatsoever: no
     * FINISH, no CANCEL, no ERROR. The person is left staring at a code that is
     * not in the documentation, and support has nothing at all to read — which
     * is worse than the abandonment we do record. This row exists to say "the
     * window closed and Meta told us nothing", with who and when.
     *
     * It does not interfere with the session logging App Review asks for: Meta's
     * own events keep being recorded exactly as they arrive, and this one is
     * recognizable both by its value and by `source: akop-pro` in the payload.
     */
    case ClosedWithoutResult = 'CLOSED_WITHOUT_RESULT';

    public static function tryFromValue(?string $value): ?self
    {
        return $value === null ? null : self::tryFrom($value);
    }

    public function isFinished(): bool
    {
        return in_array($this, [self::Finish, self::FinishBusinessAppOnboarding], strict: true);
    }

    /**
     * Only an onboarding coming from the phone app has data to import. A number
     * registered directly on the Cloud API has no prior history.
     */
    public function isCoexistence(): bool
    {
        return $this === self::FinishBusinessAppOnboarding;
    }

    public function label(): string
    {
        return match ($this) {
            self::Finish => 'Cadastro concluído',
            self::FinishBusinessAppOnboarding => 'Conta existente conectada',
            self::Cancel => 'Cadastro abandonado',
            self::Error => 'Erro no cadastro',
            self::ClosedWithoutResult => 'Janela fechada sem resposta da Meta',
        };
    }
}
