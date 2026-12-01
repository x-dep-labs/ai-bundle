<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use XDep\AiBundle\Grounding\AnswerRules;
use XDep\AiBundle\Tests\Support\RecordingListener;
use XDep\AiBundle\Turn\VerdictGate;

final class VerdictGateTest extends TestCase
{
    public function testAnswerBySourcesReachesPersonWithoutServiceLine(): void
    {
        $listener = new RecordingListener();
        $gate = new VerdictGate(3, $listener);

        // Границы кусков не совпадают с границами строк: служебная строка приходит по частям.
        foreach (['SOUR', 'CES: 1,', ' 3', "\n", 'Отследить заказ', ' можно в личном кабинете.'] as $chunk) {
            $gate->text($chunk);
            self::assertTrue($gate->keepGoing());
        }
        $gate->finish();

        self::assertSame(AnswerRules::SOURCES, $gate->verdict());
        self::assertSame([1, 3], $gate->numbers());
        self::assertSame('Отследить заказ можно в личном кабинете.', $listener->all(), 'Человек не видит служебную строку');
        self::assertSame('Отследить заказ можно в личном кабинете.', $gate->shown());
    }

    public function testNothingIsShownUntilServiceLineIsComplete(): void
    {
        $listener = new RecordingListener();
        $gate = new VerdictGate(2, $listener);

        $gate->text('SOURCES: 2');
        self::assertSame([], $listener->chunks);
        $gate->text("\n\nОтвет.");

        self::assertSame(['Ответ.'], $listener->chunks, 'Пустые строки перед ответом человеку не уходят');
    }

    /**
     * @return iterable<string, array{string, string, list<int>}>
     */
    public static function tolerated(): iterable
    {
        yield 'разметка звёздочками' => ["**SOURCES: 1**\nТекст", AnswerRules::SOURCES, [1]];
        yield 'строчные буквы' => ["sources: 2\nТекст", AnswerRules::SOURCES, [2]];
        yield 'без двоеточия' => ["SOURCES 1 2\nТекст", AnswerRules::SOURCES, [1, 2]];
        yield 'ответ в той же строке' => ['SOURCES: 1 Текст ответа', AnswerRules::SOURCES, [1]];
        yield 'лишние номера отброшены' => ["SOURCES: 1, 7\nТекст", AnswerRules::SOURCES, [1]];
        yield 'реплика в той же строке' => ['TALK Здравствуйте!', AnswerRules::TALK, []];
    }

    /**
     * @param list<int> $numbers
     */
    #[DataProvider('tolerated')]
    public function testOddlyWrittenServiceLineIsStillRead(string $answer, string $verdict, array $numbers): void
    {
        $gate = new VerdictGate(2);
        $gate->text($answer);
        $gate->finish();

        self::assertSame($verdict, $gate->verdict());
        self::assertSame($numbers, $gate->numbers());
        self::assertNotSame('', $gate->body());
    }

    public function testTalkIsHeldBackAndCheckedAsAWhole(): void
    {
        $listener = new RecordingListener();
        $gate = new VerdictGate(0, $listener);
        $gate->text("TALK\nЗдравствуйте! Чем могу помочь?");
        $gate->finish();

        self::assertSame([], $listener->chunks, 'Реплика без сведений не идёт человеку по мере появления');
        self::assertSame('', $gate->shown());
        self::assertTrue($gate->talkIsHarmless());
        self::assertSame('Здравствуйте! Чем могу помочь?', $gate->body());
    }

    public function testTalkWithFiguresOrTooLongIsNotHarmless(): void
    {
        $figures = new VerdictGate(0);
        $figures->text("TALK\nСкидка у нас 5% до конца месяца.");
        $figures->finish();
        self::assertFalse($figures->talkIsHarmless(), 'Цифры — это условия, а их без сведений называть нельзя');

        $long = new VerdictGate(0);
        $long->text("TALK\n".str_repeat('Очень длинный рассказ о работе сервиса. ', 10));
        self::assertFalse($long->keepGoing(), 'Длинную реплику без сведений дослушивать незачем');
        self::assertTrue($long->stoppedByGate());
        self::assertFalse($long->talkIsHarmless());
    }

    public function testHandoffNamesReasonAndStopsModelThatKeepsWriting(): void
    {
        $gate = new VerdictGate(2);
        $gate->text('HANDOFF: conflict');
        self::assertTrue($gate->keepGoing(), 'Модель молчит — вызов доходит до конца сам, и провайдер сообщает расход');
        $gate->finish();
        self::assertSame(AnswerRules::HANDOFF, $gate->verdict());
        self::assertSame('conflict', $gate->reason());
        self::assertFalse($gate->stoppedByGate());

        $chatty = new VerdictGate(2);
        $chatty->text("HANDOFF: no_answer\nНо вообще скидка обычно…");
        self::assertFalse($chatty->keepGoing());
        self::assertSame('', $chatty->shown());

        $unknown = new VerdictGate(2);
        $unknown->text('HANDOFF: что-то своё');
        $unknown->finish();
        self::assertSame('no_answer', $unknown->reason(), 'Незнакомая причина считается отсутствием ответа');
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function broken(): iterable
    {
        yield 'ответ без служебной строки' => ['Гарантийный талон — это документ.', 2];
        yield 'ссылка на сведения, которых не давали' => ["SOURCES: 4\nТекст", 2];
        yield 'ссылка без номеров' => ["SOURCES:\nТекст", 2];
        yield 'ссылка, когда сведений не было' => ["SOURCES: 1\nТекст", 0];
    }

    #[DataProvider('broken')]
    public function testAnswerOutsideRulesIsNeverShown(string $answer, int $evidence): void
    {
        $listener = new RecordingListener();
        $gate = new VerdictGate($evidence, $listener);
        $gate->text($answer);
        $gate->finish();

        self::assertSame(VerdictGate::BAD, $gate->verdict());
        self::assertSame([], $listener->chunks);
        self::assertFalse($gate->keepGoing());
        self::assertTrue($gate->stoppedByGate());
    }

    public function testObviouslyOrdinaryTextIsRejectedWithoutWaitingForLineEnd(): void
    {
        $gate = new VerdictGate(2);
        $gate->text('Доставка');
        self::assertSame(VerdictGate::BAD, $gate->verdict(), 'Ждать конца строки незачем: служебной она уже не станет');
    }

    public function testPersonStopIsPassedThrough(): void
    {
        $gate = new VerdictGate(1, new RecordingListener(stopAfterChunks: 1));
        $gate->text("SOURCES: 1\nНачало ответа");

        self::assertFalse($gate->keepGoing());
        self::assertFalse($gate->stoppedByGate(), 'Остановил человек, а не шлюз служебной строки');
    }
}
