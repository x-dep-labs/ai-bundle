<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\TestCase;
use XDep\AiBundle\Guard\Limits;

final class LimitsTest extends TestCase
{
    /** @return list<array{role: string, content: string}> */
    private static function dialog(int $turns): array
    {
        $history = [];
        for ($i = 1; $i <= $turns; ++$i) {
            $history[] = ['role' => 'user', 'content' => 'вопрос '.$i];
            $history[] = ['role' => 'assistant', 'content' => 'ответ '.$i];
        }

        return $history;
    }

    public function testWindowKeepsTheLastMessages(): void
    {
        $window = (new Limits(historyMessages: 4))->window(self::dialog(5));

        self::assertSame(['вопрос 4', 'ответ 4', 'вопрос 5', 'ответ 5'], array_column($window, 'content'));
    }

    public function testWindowNeverStartsWithAnAnswer(): void
    {
        $window = (new Limits(historyMessages: 3))->window(self::dialog(5));

        self::assertSame(['вопрос 5', 'ответ 5'], array_column($window, 'content'));
    }

    public function testZeroMeansWholeDialog(): void
    {
        self::assertCount(20, (new Limits(historyMessages: 0))->window(self::dialog(10)));
    }

    public function testShortDialogIsUntouchedAndDefaultIsTwenty(): void
    {
        $limits = new Limits();

        self::assertSame(20, $limits->historyMessages);
        self::assertCount(6, $limits->window(self::dialog(3)));
        self::assertSame([], $limits->window([]));
    }

    public function testSettingIsReadFromConfigurationAndChecked(): void
    {
        self::assertSame(8, Limits::fromArray(['history_messages' => '8'])->historyMessages);
        self::assertSame(20, Limits::fromArray(['message_chars' => 500])->historyMessages);

        $this->expectException(\InvalidArgumentException::class);
        Limits::fromArray(['history_messages' => 5000]);
    }
}
