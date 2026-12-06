<?php

namespace Tests\Feature;

use App\Support\Assistant\DueDate;
use App\Support\Assistant\Moment;
use App\Support\Assistant\StartTime;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The other half of a written agenda entry the model is deliberately not
 * allowed to produce.
 *
 * Frozen to the same Tuesday `DueDateTest` uses, for the same reason: a parser
 * tested against the real clock passes all week and fails on a Friday, which is
 * precisely the bug it exists to catch.
 */
class StartTimeTest extends TestCase
{
    private const TODAY = '2026-09-15 14:30:00';

    #[DataProvider('phrases')]
    public function test_it_reads_an_hour_off_the_end_of_what_was_typed(
        string $payload,
        string $expectedTitle,
        ?string $expectedTime,
    ): void {
        [$title, $time] = StartTime::extract($payload);

        $this->assertSame($expectedTitle, $title);
        $this->assertSame($expectedTime, $time);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: ?string}>
     */
    public static function phrases(): array
    {
        return [
            'às Nh' => ['reunião às 15h', 'reunião', '15:00'],
            'Nh, sem lead' => ['reunião 15h', 'reunião', '15:00'],
            'Nhs' => ['reunião 15hs', 'reunião', '15:00'],
            'N horas' => ['reunião às 15 horas', 'reunião', '15:00'],
            'N hrs' => ['reunião às 15hrs', 'reunião', '15:00'],
            'HH:MM' => ['reunião 15:30', 'reunião', '15:30'],
            'HhMM' => ['reunião 15h30', 'reunião', '15:30'],
            'HhMMmin' => ['reunião às 15h30min', 'reunião', '15:30'],
            'meia hora antes do meio-dia' => ['almoço 11:30', 'almoço', '11:30'],

            'meio-dia' => ['almoço com o cliente ao meio-dia', 'almoço com o cliente', '12:00'],
            'meio dia, sem hífen' => ['almoço meio dia', 'almoço', '12:00'],
            'meia-noite' => ['virada do sistema à meia-noite', 'virada do sistema', '00:00'],

            // Twelve-hour speech, which is how a transcript writes it.
            'N da tarde' => ['ligar às 3 da tarde', 'ligar', '15:00'],
            'N da manhã' => ['ligar às 9 da manhã', 'ligar', '09:00'],
            'N da noite' => ['ligar às 8 da noite', 'ligar', '20:00'],
            'N da madrugada' => ['deploy às 2 da madrugada', 'deploy', '02:00'],
            'hora por extenso, com período' => ['ligar às três da tarde', 'ligar', '15:00'],
            'hora por extenso, com marcador' => ['ligar às quinze horas', 'ligar', '15:00'],
            'hora feminina por extenso' => ['ligar à uma da tarde', 'ligar', '13:00'],
            'vinte e três horas' => ['virada às vinte e três horas', 'virada', '23:00'],

            // The rule the whole class is built around: a bare number at the
            // end is not an hour unless something says it is.
            'dia N não é hora' => ['visita dia 15', 'visita dia 15', null],
            'número solto não é hora' => ['comprar 15', 'comprar 15', null],
            'às N é hora' => ['reunião às 15', 'reunião', '15:00'],

            // Out of range is a failed match, not a clamped value.
            'hora impossível' => ['reunião às 30h', 'reunião às 30h', null],
            'minuto impossível' => ['reunião 15:99', 'reunião 15:99', null],

            // The word before must survive intact. This is the bug the EDGE
            // lookbehind exists for: `[àa]s?\s+` happily matched the final "a"
            // of "quinta" and the title came back "reunião quint".
            'não come a última letra da palavra anterior' => ['reunião quinta 15h30', 'reunião quinta', '15:30'],
            'nem quando a palavra termina em as' => ['ligar pro vendas 15h', 'ligar pro vendas', '15:00'],

            // Same judgement `DueDate::extract()` makes about a bare date: if
            // taking the hour out leaves nothing, the hour was the note.
            'só a hora' => ['15h', '15h', null],

            'sem hora nenhuma' => ['mandar a proposta revisada', 'mandar a proposta revisada', null],

            // A transcript ends in a full stop almost every time.
            'com ponto final' => ['reunião às 15h.', 'reunião', '15:00'],
        ];
    }

    /**
     * `extract()` refuses a payload that is only an hour, which is right when
     * somebody is naming an entry and wrong when the phrase was handed over
     * *as* the hour — which is what the conversation scan does.
     */
    public function test_parse_reads_a_phrase_that_is_only_an_hour(): void
    {
        $this->assertSame('15:00', StartTime::parse('às 15h'));
        $this->assertSame('15:30', StartTime::parse('15:30'));
        $this->assertNull(StartTime::parse('assim que puder'));
    }

    /**
     * The composition, and the reason `Moment` exists: people write the day and
     * the hour in whichever order comes out of their mouth, and running the two
     * parsers in one fixed order silently answers "sem horário" to half of it.
     */
    #[DataProvider('moments')]
    public function test_the_day_and_the_hour_are_read_in_either_order(
        string $payload,
        string $expectedTitle,
        ?string $expectedDate,
        ?string $expectedTime,
    ): void {
        $this->travelTo(Carbon::parse(self::TODAY));

        [$title, $date, $time] = Moment::extract($payload);

        $this->assertSame($expectedTitle, $title);
        $this->assertSame($expectedDate, $date?->toDateString());
        $this->assertSame($expectedTime, $time);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: ?string, 3: ?string}>
     */
    public static function moments(): array
    {
        return [
            'hora depois do dia' => ['reunião quinta às 15h', 'reunião', '2026-09-17', '15:00'],
            'hora antes do dia' => ['reunião às 15h quinta', 'reunião', '2026-09-17', '15:00'],
            'só o dia' => ['mandar a proposta sexta', 'mandar a proposta', '2026-09-18', null],
            'só a hora' => ['ligar às 9 da manhã', 'ligar', null, '09:00'],
            'nenhum dos dois' => ['revisar o contrato', 'revisar o contrato', null, null],
            'dia N com hora' => ['visita dia 20 às 14h', 'visita', '2026-09-20', '14:00'],
            // "dia 15" must survive the hour parser running first over it.
            'dia N sem hora' => ['visita dia 20', 'visita', '2026-09-20', null],
        ];
    }

    /**
     * The same composition for a phrase that is nothing but a moment — the
     * shape `PendingRequestService` quotes back out of a conversation.
     *
     * The hour has to come off before the date is read even here, where there
     * is no title to protect: every `DueDate` pattern is anchored at the end, so
     * "até sexta às 15h" hides Friday behind the clock.
     */
    public function test_parse_reads_a_phrase_that_is_only_a_moment(): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        $this->assertSame(['2026-09-18', '15:00'], $this->parsed('até sexta às 15h'));
        $this->assertSame(['2026-09-18', null], $this->parsed('até sexta'));
        $this->assertSame([null, '15:00'], $this->parsed('às 15h'));
        $this->assertSame([null, null], $this->parsed('assim que puder'));
    }

    /**
     * `DueDate::parse()` is the door that skips the "what is left over is the
     * title" rule — the one `extract()` correctly applies and the scan
     * correctly needs to bypass.
     */
    public function test_a_date_that_is_the_whole_phrase_extracts_to_nothing_and_parses_to_a_day(): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        [$title, $date] = DueDate::extract('sexta');

        $this->assertSame('sexta', $title);
        $this->assertNull($date);

        $this->assertSame('2026-09-18', DueDate::parse('sexta')?->toDateString());
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function parsed(string $phrase): array
    {
        [$date, $time] = Moment::parse($phrase);

        return [$date?->toDateString(), $time];
    }
}
