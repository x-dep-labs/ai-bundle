<?php

declare(strict_types=1);

namespace XDep\AiBundle\Turn;

use XDep\AiBundle\Guard\Masker;
use XDep\AiBundle\Image\SeenImage;

/**
 * Записи истории диалога в том виде, в котором их читает `TurnRunner::run()`.
 *
 * Проект хранит диалог сам: модуль ничего не запоминает между ходами. Эти функции собирают запись, которую
 * следующий ход прочтёт правильно, и не хранят ничего. Запись не нужно править руками: ключи читает ядро.
 *
 * Порядок: после хода сохраните `user()` и (если ход дошёл до человека) `assistant()`. Реплику сотрудника
 * добавьте `staff()`. В историю не идут ходы со статусом `failed`, `interrupted` и `cancelled`, а при `waiting`
 * ответа ещё нет: сохраняется только `user()`.
 */
final class History
{
    private function __construct()
    {
    }

    /**
     * Реплика человека. `$refusal` — код отказа из `TurnResult::refusal()`: такую реплику модель не увидит,
     * вместо неё придёт короткая отметка, что реплика отклонена. `$images` — `TurnResult::$images`: вместо фото модель
     * получит пометки («[Фото 1: …]», «[Фото 2 не подошло.]»).
     *
     * @param list<SeenImage> $images
     *
     * @return array{role: string, content: string, refusal?: string, images?: list<array<string, mixed>>}
     */
    public static function user(string $text, ?string $refusal = null, array $images = []): array
    {
        return ['role' => 'user', 'content' => $text]
            + (null === $refusal ? [] : ['refusal' => $refusal])
            + ([] === $images ? [] : ['images' => array_map(static fn (SeenImage $image): array => $image->toArray(), $images)]);
    }

    /**
     * Ответ помощника: текст, статус, служебные отметки хода, инструменты с параметрами и вопросы о недостающих полях.
     * Данных карточек в записи нет: у карточки остаётся имя инструмента и исход показа.
     *
     * @return array{role: string, content: string, status: string, answer?: string, offer?: true, tools?: list<array{name: string, outcome: string, arguments?: array<string, mixed>}>, clarifications?: list<array{name: string, field: string}>}
     */
    public static function assistant(TurnResult $result): array
    {
        $record = ['role' => 'assistant', 'content' => $result->text, 'status' => $result->status];
        if (null !== $result->answer) {
            $record['answer'] = $result->answer;
        }
        if ($result->offered) {
            $record['offer'] = true;
        }
        foreach ($result->shown as $shown) {
            $record['tools'][] = ['name' => $shown->tool, 'outcome' => $shown->outcome()]
                + ([] !== $shown->arguments ? ['arguments' => $shown->arguments] : []);
        }
        foreach ($result->requestedInputs as $input) {
            // TurnResult публичный: проект может собрать его сам, кривой запрос пропускается, а не роняет ход.
            if (null !== ($clarification = self::clarification($input))) {
                $record['clarifications'][] = $clarification;
            }
        }

        return $record;
    }

    /**
     * Реплика сотрудника: модель читает её как сказанную помощником, с подписью «Ответ <кто>: …». Текст проходит
     * маскировку: в чат сотрудник может вставить телефон или номер карты, а модуль не отдаёт их модели.
     *
     * @return array{role: string, content: string}
     */
    public static function staff(string $text, string $who = 'Сотрудник'): array
    {
        return ['role' => 'assistant', 'content' => Masker::mask('Ответ '.$who.': '.$text)];
    }

    /** @return array{name: string, field: string}|null */
    private static function clarification(mixed $input): ?array
    {
        if (!\is_array($input) || !\is_string($input['name'] ?? null) || !\is_string($input['field'] ?? null)) {
            return null;
        }

        return ['name' => $input['name'], 'field' => $input['field']];
    }
}
