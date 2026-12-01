<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Правила безопасности, которые проверяются по исходникам: каждое новое место в шаблонах и SQL попадает сюда само.
 * Исключение вписывается в список с причиной — это видно на ревью.
 */
final class SecurityRulesTest extends TestCase
{
    private const string ROOT = __DIR__.'/..';

    /** Где допустим вывод без экранирования: «шаблон» => причина. */
    private const array RAW_ALLOWED = [];

    /**
     * Где SQL собирается с переменной: «файл:переменная» => почему значение не приходит от человека.
     * Значения — имена таблиц, столбцов и готовые фрагменты из констант класса.
     */
    private const array SQL_VARIABLES_ALLOWED = [
        'src/Journal/CallJournal.php:$day' => 'выражение дня из литерала в том же методе',
        'src/Journal/CallJournal.php:$isGuest' => 'выражение CASE из литерала в том же методе',
        'src/Journal/CallJournal.php:$reserve' => 'разность столбцов из литерала в том же методе',
        'src/Journal/CallJournal.php:$onConflict' => 'ON DUPLICATE KEY или ON CONFLICT по платформе, литералы',
        'src/Skill/SkillSettingsStore.php:$columns' => 'список столбцов: закрытый метод, вызывается только с литералами',
    ];

    public function testTemplatesDoNotSwitchOffEscaping(): void
    {
        $found = [];
        foreach (self::files('templates', 'twig') as $file) {
            $text = (string) file_get_contents($file);
            if (preg_match('/\|\s*raw\b|autoescape\s+false|\{%\s*autoescape\s+[\'"]?(false|js)?/i', $text) && !isset(self::RAW_ALLOWED[self::relative($file)])) {
                $found[] = self::relative($file);
            }
        }

        self::assertSame([], $found, 'Вывод без экранирования: текст модели и людей в админке должен экранироваться.');
    }

    public function testSqlIsNotAssembledFromVariables(): void
    {
        $found = [];
        foreach (self::files('src', 'php') as $file) {
            $tokens = \PhpToken::tokenize((string) file_get_contents($file));
            foreach (self::statements($tokens) as $statement) {
                if (!self::looksLikeSql($statement)) {
                    continue;
                }
                foreach (self::assembledFrom($statement) as $variable) {
                    $key = self::relative($file).':'.$variable;
                    if (!isset(self::SQL_VARIABLES_ALLOWED[$key])) {
                        $found[] = $key;
                    }
                }
            }
        }

        self::assertSame([], array_values(array_unique($found)), 'SQL склеен с переменной: значения передаются параметрами, имена — константами класса.');
    }

    /**
     * Каждый запрос наружу: с таймаутом и без перехода по редиректу — ключ провайдера не уходит на чужой адрес,
     * а зависший провайдер не держит ход дольше заданного.
     */
    public function testEveryOutgoingRequestHasTimeoutAndNoRedirects(): void
    {
        $requests = 0;
        $found = [];
        foreach (self::files('src', 'php') as $file) {
            $text = (string) file_get_contents($file);
            if (!preg_match('/HttpClientInterface \$\w+/', $text)) {
                continue;
            }
            // Клиент HTTP везде называется $http — так перебор находит каждый его запрос.
            self::assertMatchesRegularExpression('/HttpClientInterface \$http\b/', $text, self::relative($file).': клиент HTTP не в свойстве $http');
            preg_match_all('/\$this->http->request\(/', $text, $matches, \PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [, $offset]) {
                ++$requests;
                $call = substr($text, $offset, 800);
                $call = substr($call, 0, (int) (strpos($call, ');') ?: \strlen($call)));
                if (!str_contains($call, "'timeout' =>") || !str_contains($call, "'max_redirects' => 0")) {
                    $found[] = self::relative($file).':'.(substr_count(substr($text, 0, $offset), "\n") + 1);
                }
            }
        }

        self::assertGreaterThan(0, $requests);
        self::assertSame([], $found, 'Запрос без timeout или с переходом по редиректу.');
    }

    /**
     * @param list<\PhpToken> $statement
     */
    private static function looksLikeSql(array $statement): bool
    {
        foreach ($statement as $token) {
            if ($token->is([\T_CONSTANT_ENCAPSED_STRING, \T_ENCAPSED_AND_WHITESPACE])
                && preg_match('/\b(SELECT|INSERT\s+INTO|UPDATE|DELETE\s+FROM|WHERE|ORDER\s+BY|GROUP\s+BY)\b/', $token->text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Переменные, приклеенные к строке точкой или вставленные внутрь строки в кавычках.
     *
     * @param list<\PhpToken> $statement
     *
     * @return list<string>
     */
    private static function assembledFrom(array $statement): array
    {
        $variables = [];
        $inString = false;
        $significant = array_values(array_filter($statement, static fn (\PhpToken $t): bool => !$t->isIgnorable()));
        foreach ($significant as $i => $token) {
            if ('"' === $token->text) {
                $inString = !$inString;
            }
            if (!$token->is(\T_VARIABLE) || '$this' === $token->text) {
                continue;
            }
            $before = $significant[$i - 1]->text ?? '';
            $after = $significant[$i + 1]->text ?? '';
            if ($inString || '.' === $before || '.' === $after || '{' === $before) {
                $variables[] = $token->text;
            }
        }

        return $variables;
    }

    /**
     * @param list<\PhpToken> $tokens
     *
     * @return list<list<\PhpToken>>
     */
    private static function statements(array $tokens): array
    {
        $statements = [[]];
        foreach ($tokens as $token) {
            $statements[array_key_last($statements)][] = $token;
            if (';' === $token->text || '{' === $token->text && [] === array_filter(end($statements), static fn (\PhpToken $t): bool => '"' === $t->text)) {
                $statements[] = [];
            }
        }

        return $statements;
    }

    /** @return list<string> */
    private static function files(string $directory, string $extension): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT.'/'.$directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === $extension) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    private static function relative(string $file): string
    {
        return substr($file, \strlen(self::ROOT) + 1);
    }
}
