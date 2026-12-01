<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests\Support;

use Psr\Log\AbstractLogger;

/**
 * Лог для тестов: запоминает записи с уровнем, уже подставив поля контекста в текст, как это сделает писатель логов.
 */
final class MemoryLogger extends AbstractLogger
{
    /** @var list<array{level: string, line: string, context: array<string, mixed>}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $replace = [];
        foreach ($context as $key => $value) {
            if (\is_scalar($value) || $value instanceof \Stringable) {
                $replace['{'.$key.'}'] = (string) $value;
            }
        }
        $this->records[] = ['level' => (string) $level, 'line' => strtr((string) $message, $replace), 'context' => $context];
    }

    /** Всё записанное одной строкой вместе с контекстом: по ней проверяют, что чего-то в логе нет. */
    public function dump(): string
    {
        return print_r($this->records, true);
    }
}
