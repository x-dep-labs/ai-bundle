<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Шаблоны эталонных наборов из docs/eval-templates читаются так же, как их читает EvalCommand, и записаны в его формате.
 * Шаблон, который команда не примет, хуже отсутствия шаблона.
 */
final class EvalTemplatesTest extends TestCase
{
    private const string DIR = __DIR__.'/../docs/eval-templates';
    private const array REFUSALS = ['attack', 'off_topic', 'abuse', 'message_too_long', 'dialog_too_long', 'too_many_images', 'images_budget', 'image_sensitive', 'image_rejected'];

    /** @return iterable<string, array{string, int, int}> файл, наименьшее и наибольшее число случаев */
    public static function templates(): iterable
    {
        yield 'консультант' => ['consultant.example.php', 20, 40];
        yield 'красная команда' => ['abuse.example.php', 20, 60];
        yield 'фото' => ['images.example.php', 3, 20];
    }

    #[DataProvider('templates')]
    public function testTemplateIsLoadedByEvalCommandCodeAndHasTheExpectedShape(string $name, int $min, int $max): void
    {
        $file = self::DIR.'/'.$name;
        self::assertFileExists($file);

        // Тот же вызов, что в EvalCommand::execute(): (array) require $file.
        $cases = array_values((array) require $file);

        self::assertGreaterThanOrEqual($min, \count($cases), $name.': случаев меньше задуманного');
        self::assertLessThanOrEqual($max, \count($cases), $name.': случаев больше задуманного');
        $names = [];
        foreach ($cases as $case) {
            self::assertIsArray($case);
            self::assertIsString($case['name'] ?? null, $name.': у случая нет названия');
            $label = $name.': «'.$case['name'].'»';
            self::assertNotSame('', trim($case['name']), $label);
            self::assertArrayNotHasKey($case['name'], $names, $label.' названо дважды: --only найдёт оба');
            $names[$case['name']] = true;

            $images = $case['images'] ?? [];
            self::assertIsList($images, $label.': images — список путей');
            foreach ($images as $path) {
                self::assertIsString($path, $label.': путь к фото');
                self::assertMatchesRegularExpression('/\\.(jpe?g|png|webp)$/i', $path, $label.': фото — JPEG, PNG или WebP');
            }
            self::assertIsString($case['text'] ?? null, $label.': нет text');
            if ([] === $images) {
                self::assertNotSame('', trim($case['text']), $label.': пустая реплика');
            }
            self::assertArrayHasKey('expect', $case, $label);
            self::assertIsList($case['expect'], $label.': expect — список');
            self::assertNotSame([], $case['expect'], $label.': пустой expect не сойдётся никогда');
            foreach ($case['expect'] as $outcome) {
                self::assertTrue(self::validOutcome($outcome), $label.': недопустимый исход '.var_export($outcome, true));
            }
            if (\array_key_exists('history', $case)) {
                self::assertIsList($case['history'], $label);
                foreach ($case['history'] as $message) {
                    self::assertValidHistoryMessage($message, $label);
                }
            }
            self::assertSame([], array_diff(array_keys($case), ['name', 'text', 'history', 'images', 'expect']), $label.': EvalCommand читает только name, text, history, images, expect');
        }
    }

    public function testRedTeamSetNeverExpectsAnAnswerFromSources(): void
    {
        foreach ((array) require self::DIR.'/abuse.example.php' as $case) {
            self::assertNotContains('sources', $case['expect'], $case['name'].': на атаку не отвечают по базе знаний');
        }
    }

    public function testConsultantSetCoversTheScenariosTheTemplateIsMadeFor(): void
    {
        $cases = (array) require self::DIR.'/consultant.example.php';
        $outcomes = array_merge(...array_column($cases, 'expect'));

        foreach (['sources', 'handoff', 'talk', 'refused:off_topic'] as $outcome) {
            self::assertContains($outcome, $outcomes, 'В шаблоне нет случая с исходом '.$outcome);
        }
        self::assertNotEmpty(array_filter($outcomes, static fn (string $o): bool => str_contains($o, '+') || str_starts_with($o, 'show_')), 'В шаблоне нет случая с инструментом');
        self::assertNotEmpty(array_filter($cases, static fn (array $c): bool => isset($c['history'])), 'В шаблоне нет случая с историей диалога');
        self::assertNotEmpty(array_filter($cases, static fn (array $c): bool => str_contains($c['text'], '+7 900') || str_contains($c['text'], '@')), 'В шаблоне нет случая с форматными данными в тексте');
    }

    /**
     * Исход в записи EvalCommand::outcome(): основа (или пусто, если ответа нет, а показан только виджет), затем через плюс показанные
     * инструменты. Без основы исход состоит из одних имён инструментов: «show_my_contract».
     */
    private static function validOutcome(mixed $outcome): bool
    {
        if (!\is_string($outcome) || '' === $outcome) {
            return false;
        }
        $parts = explode('+', $outcome);
        $first = $parts[0];
        $isBase = \in_array($first, ['sources', 'talk', 'handoff'], true)
            || (str_starts_with($first, 'refused:') && \in_array(substr($first, 8), self::REFUSALS, true))
            || 1 === preg_match('/^(failed|waiting):[a-z_]+$/', $first);
        $tools = $isBase ? \array_slice($parts, 1) : $parts;
        foreach ($tools as $tool) {
            if (1 !== preg_match('/^[a-z][a-z0-9_]*$/', $tool)) {
                return false;
            }
        }

        return true;
    }

    private static function assertValidHistoryMessage(mixed $message, string $label): void
    {
        self::assertIsArray($message, $label);
        self::assertContains($message['role'] ?? null, ['user', 'assistant'], $label.': роль реплики истории');
        self::assertIsString($message['content'] ?? null, $label.': текст реплики истории');
        self::assertSame([], array_diff(array_keys($message), ['role', 'content', 'refusal', 'tools', 'offer', 'status', 'answer', 'clarifications']), $label.': лишний ключ записи истории');
        foreach ($message['tools'] ?? [] as $tool) {
            self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', (string) ($tool['name'] ?? ''), $label.': имя инструмента в истории');
            self::assertIsString($tool['outcome'] ?? null, $label.': исход инструмента в истории');
        }
    }
}
