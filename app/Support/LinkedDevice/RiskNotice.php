<?php

namespace App\Support\LinkedDevice;

/**
 * What a seller reads and agrees to before the linked-device channel links their WhatsApp.
 *
 * The device records the version it was agreed under, which is a hash of the
 * words: changing a sentence is a new version, so nobody is ever held to a
 * wording they did not see (direct-connection/README.md, "Pairing"). The same words for a personal
 * and a Business app number (decision 5) — it is the number either one sells
 * from.
 */
class RiskNotice
{
    public const CONSENT = 'Ao conectar, você declara que entendeu os riscos descritos acima e autoriza a conexão do seu WhatsApp ao AKOP Pro. Você pode desconectar quando quiser.';

    /** @var list<string> paragraphs, as the card shows them */
    public const PARAGRAPHS = [
        'O AKOP Pro conecta o seu WhatsApp como um aparelho conectado, do mesmo jeito que o WhatsApp Web. Essa forma de conexão não é oficial do WhatsApp, e existe o risco de o WhatsApp restringir o seu número.',
        'Esta conexão só lê: nunca envia mensagens, nunca marca nada como lido e nunca mostra você como online. Na conexão, você escolhe quais conversas ficam de fora; as conversas novas entram sozinhas, e qualquer uma pode ser marcada como pessoal depois.',
        'Ele aparece como "Google Chrome (macOS)" em Aparelhos conectados. Você pode desconectar quando quiser, aqui ou no celular.',
    ];

    public static function version(): string
    {
        return hash('sha256', implode("\n", [...self::PARAGRAPHS, self::CONSENT]));
    }
}
