<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Принцип 12: текст, который читает модель или видит человек (правила ответа, описания встроенных инструментов,
 * служебные отметки, заготовленные реплики), — часть контракта. Одно слово меняет решения модели на несвязанных
 * вопросах, поэтому любая правка видна в снимке, а в коммите со снимком указан результат проб.
 *
 * Обновить снимок: XDEP_UPDATE_SNAPSHOTS=1 vendor/bin/phpunit --filter ModelTextTest.
 */
final class ModelTextTest extends TestCase
{
    private const string ROOT = __DIR__.'/..';
    private const string SNAPSHOT = self::ROOT.'/tests/fixtures/model-text.txt';
    /** Где живёт текст для модели и человека. Сообщения исключений сюда не входят. */
    private const array DIRECTORIES = ['src/Grounding', 'src/Turn', 'src/Guard', 'src/Tool', 'src/Image'];

    public function testP12ModelFacingTextMatchesSnapshot(): void
    {
        $actual = self::text();
        if ('1' === getenv('XDEP_UPDATE_SNAPSHOTS')) {
            file_put_contents(self::SNAPSHOT, $actual);
        }

        self::assertSame(
            is_file(self::SNAPSHOT) ? file_get_contents(self::SNAPSHOT) : '',
            $actual,
            'Принцип 12: изменился текст для модели или человека. Прогоните оценку (xdep:ai:eval и проверки диалогов проекта), обновите снимок и укажите результат оценки в коммите.',
        );
    }

    private static function text(): string
    {
        $files = [];
        foreach (self::DIRECTORIES as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT.'/'.$directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);
        $out = [];
        foreach ($files as $file) {
            $literals = [];
            $throwing = false;
            foreach (token_get_all((string) file_get_contents($file)) as $token) {
                if (';' === $token) {
                    $throwing = false;
                }
                if (!\is_array($token)) {
                    continue;
                }
                if (\T_THROW === $token[0]) {
                    $throwing = true;
                } elseif (!$throwing && \in_array($token[0], [\T_CONSTANT_ENCAPSED_STRING, \T_ENCAPSED_AND_WHITESPACE], true) && preg_match('/\p{Cyrillic}/u', $token[1])) {
                    $literals[] = str_replace("\n", '\n', $token[1]);
                }
            }
            if ([] !== $literals) {
                $out[] = '## '.substr($file, \strlen(self::ROOT) + 1);
                array_push($out, ...$literals);
            }
        }

        return implode("\n", $out)."\n";
    }
}
