<?php

namespace Tests\Feature;

use App\Support\Assistant\DueDate;
use App\Support\Assistant\Moment;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The half of a written task the model is deliberately not allowed to produce.
 *
 * Every case below is frozen to Tuesday 1 September 2026, because a date parser
 * tested against the real clock is a test that passes all week and fails on a
 * Friday — which is exactly the bug it is meant to catch.
 */
class DueDateTest extends TestCase
{
    /**
     * A Tuesday, mid-month, mid-year: far enough from every boundary that a
     * failure is the parser's and not the calendar's — and mid-month
     * specifically, so "dia 1" has somewhere behind it to be.
     */
    private const TODAY = '2026-09-15 14:30:00';

    #[DataProvider('todayPhrases')]
    public function test_a_phrase_that_means_now_is_today(string $phrase): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        $this->assertSame('2026-09-15', DueDate::parse($phrase)?->toDateString());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function todayPhrases(): array
    {
        return [
            'agora' => ['agora'],
            'maiúscula, com ponto' => ['Agora.'],
            'agora mesmo' => ['agora mesmo'],
            'agorinha' => ['agorinha'],
            'daqui a pouco' => ['daqui a pouco'],
            'daqui pouco' => ['daqui pouco'],
            'daqui a pouquinho' => ['daqui a pouquinho'],
            'já já' => ['já já'],
            'ja ja' => ['ja ja'],
            'mais tarde' => ['mais tarde'],
            'hoje mais tarde' => ['hoje mais tarde'],
            'logo mais' => ['logo mais'],
            'pra agora' => ['pra agora'],
            'fim do dia' => ['fim do dia'],
            'até o fim do dia' => ['até o fim do dia'],
            'no final do dia' => ['no final do dia'],
        ];
    }

    #[DataProvider('partsOfDay')]
    public function test_a_part_of_the_day_does_not_hide_the_date(string $phrase, string $expected): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        $this->assertSame($expected, DueDate::parse($phrase)?->toDateString());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function partsOfDay(): array
    {
        return [
            'hoje à noite' => ['hoje à noite', '2026-09-15'],
            'hoje a noite, sem acento' => ['hoje a noite', '2026-09-15'],
            'hoje de noite' => ['hoje de noite', '2026-09-15'],
            'hoje até o fim do dia' => ['hoje até o fim do dia', '2026-09-15'],
            'amanhã de manhã' => ['amanhã de manhã', '2026-09-16'],
            'amanha de manha, sem acento' => ['amanha de manha', '2026-09-16'],
            'amanhã pela manhã' => ['amanhã pela manhã', '2026-09-16'],
            'amanhã cedo' => ['amanhã cedo', '2026-09-16'],
            'amanhã bem cedinho' => ['amanhã bem cedinho', '2026-09-16'],
            'amanhã à tarde' => ['amanhã à tarde', '2026-09-16'],
            'até sexta à tarde' => ['até sexta à tarde', '2026-09-18'],
            'dia 20 à noite' => ['dia 20 à noite', '2026-09-20'],
        ];
    }

    #[DataProvider('thisWeekPhrases')]
    public function test_this_week_is_friday(string $phrase): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        $this->assertSame('2026-09-18', DueDate::parse($phrase)?->toDateString());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function thisWeekPhrases(): array
    {
        return [
            'essa semana' => ['essa semana'],
            'esta semana' => ['esta semana'],
            'nessa semana' => ['nessa semana'],
            'nesta semana' => ['nesta semana'],
            'ainda essa semana' => ['ainda essa semana'],
            'até essa semana' => ['até essa semana'],
            'fim da semana' => ['fim da semana'],
            'até o fim da semana' => ['até o fim da semana'],
            'no final da semana' => ['no final da semana'],
            'até o fim dessa semana' => ['até o fim dessa semana'],
            'com ponto' => ['Essa semana.'],
            'com parte do dia' => ['essa semana à tarde'],
        ];
    }

    #[DataProvider('fridays')]
    public function test_this_week_depends_on_the_day_it_is_said(string $today, string $expected): void
    {
        $this->travelTo(Carbon::parse($today));

        $this->assertSame($expected, DueDate::parse('essa semana')?->toDateString());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function fridays(): array
    {
        return [
            'quinta' => ['2026-09-17 10:00:00', '2026-09-18'],
            'sexta é hoje' => ['2026-09-18 10:00:00', '2026-09-18'],
            'sábado é a próxima' => ['2026-09-19 10:00:00', '2026-09-25'],
            'domingo é a próxima' => ['2026-09-20 10:00:00', '2026-09-25'],
        ];
    }

    public function test_this_week_counts_from_the_day_it_was_said(): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        $this->assertSame('2026-09-11', DueDate::parse('essa semana', Carbon::parse('2026-09-08 09:00:00'))?->toDateString());
    }

    #[DataProvider('notThisWeek')]
    public function test_other_weeks_are_not_this_week(string $phrase, ?string $expected): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        $this->assertSame($expected, DueDate::parse($phrase)?->toDateString());
    }

    /**
     * @return array<string, array{0: string, 1: ?string}>
     */
    public static function notThisWeek(): array
    {
        return [
            'fim de semana' => ['fim de semana', null],
            'semana passada' => ['semana passada', null],
            'só contém' => ['como foi essa semana', null],
            'semana que vem segue igual' => ['semana que vem', '2026-09-21'],
        ];
    }

    public function test_a_typed_task_keeps_this_week(): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        $this->assertSame(['como foi essa semana', null], DueDate::extract('como foi essa semana'));
    }

    #[DataProvider('partsOfDayAlone')]
    public function test_a_part_of_the_day_alone_names_no_date(string $phrase): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        $this->assertNull(DueDate::parse($phrase));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function partsOfDayAlone(): array
    {
        return [
            'à noite' => ['à noite'],
            'de manhã' => ['de manhã'],
            'cedo' => ['cedo'],
        ];
    }

    /** The words may be the task, so only a phrase handed over as a date loses them. */
    public function test_a_typed_task_keeps_a_part_of_the_day(): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        $this->assertSame(['retomar amanhã de manhã', null], DueDate::extract('retomar amanhã de manhã'));
    }

    public function test_the_hour_survives_a_part_of_the_day(): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        [$date, $time] = Moment::parse('quinta de manhã às 10h');

        $this->assertSame('2026-09-17', $date?->toDateString());
        $this->assertSame('10:00', $time);
    }

    /** It counts from the day the phrase was said, as every other phrase does. */
    public function test_a_phrase_that_means_now_counts_from_the_day_it_was_said(): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        $this->assertSame('2026-09-10', DueDate::parse('agora', Carbon::parse('2026-09-10 09:00:00'))?->toDateString());
    }

    #[DataProvider('notTodayPhrases')]
    public function test_a_phrase_that_only_contains_now_is_not_a_date(string $phrase): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        $this->assertNull(DueDate::parse($phrase));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notTodayPhrases(): array
    {
        return [
            'agora não' => ['agora não'],
            'não agora' => ['não agora'],
            'por agora' => ['por agora'],
            'até agora nada' => ['até agora nada'],
            'já, sozinho' => ['já'],
            'logo, sozinho' => ['logo'],
            'em breve' => ['em breve'],
        ];
    }

    /** Typed at the end of a task, "agora" is usually just a word in the title. */
    public function test_a_typed_task_keeps_the_word_agora(): void
    {
        $this->travelTo(Carbon::parse(self::TODAY));

        [$title, $date] = DueDate::extract('ver o que ele quer agora');

        $this->assertSame('ver o que ele quer agora', $title);
        $this->assertNull($date);
    }

    #[DataProvider('phrases')]
    public function test_it_reads_a_date_off_the_end_of_what_was_typed(
        string $payload,
        string $expectedTitle,
        ?string $expectedDate,
    ): void {
        $this->travelTo(Carbon::parse(self::TODAY));

        [$title, $date] = DueDate::extract($payload);

        $this->assertSame($expectedTitle, $title);
        $this->assertSame($expectedDate, $date?->toDateString());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: ?string}>
     */
    public static function phrases(): array
    {
        return [
            'hoje' => ['ligar hoje', 'ligar', '2026-09-15'],
            'amanhã' => ['mandar a proposta amanhã', 'mandar a proposta', '2026-09-16'],
            'amanhã, sem acento' => ['mandar a proposta amanha', 'mandar a proposta', '2026-09-16'],
            'depois de amanhã' => ['cobrar depois de amanhã', 'cobrar', '2026-09-17'],

            // Strictly after today, always — a due date in the past is never
            // what somebody just typed, and "terça" on a Tuesday is next week.
            'weekday' => ['revisar o contrato sexta', 'revisar o contrato', '2026-09-18'],
            'weekday, hoje é terça' => ['revisar terça', 'revisar', '2026-09-22'],
            'weekday spelled out' => ['revisar segunda-feira', 'revisar', '2026-09-21'],
            'weekday, que vem' => ['revisar sexta que vem', 'revisar', '2026-09-18'],
            'weekday, com acento' => ['fechar o pedido sábado', 'fechar o pedido', '2026-09-19'],

            'semana que vem' => ['retomar semana que vem', 'retomar', '2026-09-21'],
            'próxima semana' => ['retomar próxima semana', 'retomar', '2026-09-21'],
            'terça da semana que vem' => ['revisar terça da semana que vem', 'revisar', '2026-09-22'],
            'semana que vem na terça' => ['revisar semana que vem na terça', 'revisar', '2026-09-22'],
            'semana que vem, na sexta' => ['revisar semana que vem, na sexta', 'revisar', '2026-09-25'],
            'sexta-feira da próxima semana' => ['revisar sexta-feira da próxima semana', 'revisar', '2026-09-25'],
            'segunda da semana que vem' => ['revisar segunda da semana que vem', 'revisar', '2026-09-21'],
            'fim do mês' => ['fechar a meta fim do mês', 'fechar a meta', '2026-09-30'],
            'em N dias' => ['cobrar em 3 dias', 'cobrar', '2026-09-18'],
            'daqui a N dias' => ['cobrar daqui a 10 dias', 'cobrar', '2026-09-25'],

            'dia N, ainda à frente' => ['ligar dia 20', 'ligar', '2026-09-20'],
            // Behind in this month, so next month — nobody types a date that
            // has already gone.
            'dia N, já passou' => ['ligar dia 1', 'ligar', '2026-10-01'],
            // Clamped rather than rolled over: "dia 31" in a 30-day month is
            // the 30th, not the 1st of the month after.
            'dia N que o mês não tem' => ['ligar dia 31', 'ligar', '2026-09-30'],

            'dd/mm' => ['enviar nota 25/09', 'enviar nota', '2026-09-25'],
            'dd/mm/aa' => ['enviar nota 15/09/27', 'enviar nota', '2027-09-15'],
            'dd/mm/aaaa' => ['enviar nota 15/09/2027', 'enviar nota', '2027-09-15'],
            'dd-mm' => ['enviar nota 25-09', 'enviar nota', '2026-09-25'],
            'dd/mm já passado vira o ano' => ['enviar nota 20/08', 'enviar nota', '2027-08-20'],

            // The connector goes with the date, not with the title.
            'com "até"' => ['mandar a proposta até sexta', 'mandar a proposta', '2026-09-18'],
            'com "para"' => ['ligar para amanhã', 'ligar', '2026-09-16'],
            'com "no dia"' => ['ligar no dia 20', 'ligar', '2026-09-20'],

            // ── spoken, which is how half of these now arrive ───────────
            // A transcript spells the number out. Every case below answered
            // "sem prazo" before the assistant learned to listen.
            'dia e mês por extenso' => ['fazer uma visita no dia vinte de setembro', 'fazer uma visita', '2026-09-20'],
            'mês por extenso, sem "dia"' => ['visitar nove de outubro', 'visitar', '2026-10-09'],
            'primeiro do mês' => ['mandar a proposta primeiro de outubro', 'mandar a proposta', '2026-10-01'],
            'dezena composta' => ['visitar vinte e cinco de setembro', 'visitar', '2026-09-25'],
            'com acento' => ['ligar três de novembro', 'ligar', '2026-11-03'],
            'sem acento' => ['ligar tres de novembro', 'ligar', '2026-11-03'],
            'dígito com mês por extenso' => ['ligar 20 de setembro', 'ligar', '2026-09-20'],
            'mês abreviado' => ['ligar 20 de set', 'ligar', '2026-09-20'],
            'com o ano dito' => ['ligar nove de setembro de 2027', 'ligar', '2027-09-09'],
            'data por extenso já passada vira o ano' => ['ligar nove de setembro', 'ligar', '2027-09-09'],
            'dia por extenso sozinho' => ['ligar dia nove', 'ligar', '2026-10-09'],
            'dia por extenso composto' => ['ligar dia vinte e cinco', 'ligar', '2026-09-25'],

            // ── with the punctuation a sentence actually ends in ────────
            // Every pattern is anchored at the end, so a full stop hides the
            // date behind it. A transcript ends in one nearly every time, and
            // so does anybody typing a whole sentence.
            'com ponto final' => ['ligar sexta.', 'ligar', '2026-09-18'],
            'com exclamação' => ['mandar a proposta amanhã!', 'mandar a proposta', '2026-09-16'],
            'ditado, com ponto' => ['fazer uma visita no dia vinte de setembro.', 'fazer uma visita', '2026-09-20'],
            'com reticências' => ['ligar 25/09...', 'ligar', '2026-09-25'],
            'vírgula antes da data' => ['fazer uma visita, dia vinte', 'fazer uma visita', '2026-09-20'],

            // The failures, and they all fail the same safe way: no date, and
            // the words left exactly as typed.
            'sem data' => ['mandar a proposta revisada', 'mandar a proposta revisada', null],
            'data que não existe' => ['ligar 32/13', 'ligar 32/13', null],
            'número solto que não é data' => ['negociar desconto de 10', 'negociar desconto de 10', null],
            // "sexta" said at the front is somebody recounting, not a deadline.
            'data no meio da frase' => ['sexta ele pediu a proposta', 'sexta ele pediu a proposta', null],
            // Taking the date out would leave no task at all, so it was never a
            // date — it is what they wrote down.
            'só a data' => ['sexta', 'sexta', null],
            // "de julho" is a month with no day in front of it — the thing
            // being described, not when it is due.
            'mês sem dia' => ['revisar a proposta de julho', 'revisar a proposta de julho', null],
            // A bare number word only reads as a date after "dia". Without
            // that rule, every sentence ending in a quantity became a deadline.
            'número por extenso solto' => ['aumentar o desconto para dez', 'aumentar o desconto para dez', null],
            'quantidade por extenso' => ['pedir vinte e cinco', 'pedir vinte e cinco', null],
            // No date in it, and the title still comes back without the stop:
            // nothing downstream wanted it, and a task reads better without.
            'sem data, com ponto' => ['ligar para o cliente.', 'ligar para o cliente', null],
        ];
    }

    /**
     * A dictated date arrives in words, and every pattern here was first
     * written against digits: the task was offered with the date dropped.
     */
    public function test_a_dictated_date_is_read_out_of_the_task(): void
    {
        $this->travelTo(Carbon::parse('2026-09-01 15:20:00'));

        // With the full stop a transcript ends in, and without it.
        foreach (['', '.'] as $stop) {
            [$title, $date] = DueDate::extract('medir o galpão no dia dez de setembro'.$stop);

            $this->assertSame('medir o galpão', $title);
            $this->assertSame('2026-09-10', $date?->toDateString());
            $this->assertSame('10/09 (qui)', DueDate::describe($date));
        }
    }

    public function test_it_says_the_weekday_back_so_a_wrong_date_can_be_caught(): void
    {
        $this->assertSame('04/09 (sex)', DueDate::describe(Carbon::parse('2026-09-04')));
        $this->assertSame('06/09 (dom)', DueDate::describe(Carbon::parse('2026-09-06')));
    }
}
