<?php

declare(strict_types=1);

namespace XDep\AiBundle\Turn;

use XDep\AiBundle\Guard\Classifier;
use XDep\AiBundle\Skill\Skill;

final class SmallTalkCache
{
    public const string GREETING = 'local_greeting';
    public const string THANKS = 'local_thanks';
    public const array REPLIES = [
        self::GREETING => 'Здравствуйте! Чем могу помочь?',
        self::THANKS => 'Пожалуйста!',
    ];

    /** Полное совпадение после нормализации. Любые добавочные слова остаются обычным запросом. */
    public static function match(string $text): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text), ' ');
        $text = rtrim(mb_strtolower($text), ' .!');

        return match ($text) {
            'привет', 'здравствуйте', 'доброе утро', 'добрый день', 'добрый вечер' => self::GREETING,
            'спасибо', 'большое спасибо', 'спасибо большое', 'благодарю' => self::THANKS,
            default => null,
        };
    }

    /** @param list<array<string, mixed>> $history */
    public static function canReplyIn(array $history, Skill $skill): bool
    {
        if ([] === $history) {
            return true;
        }
        $last = $history[array_key_last($history)];
        $previous = $history[\count($history) - 2] ?? [];

        // Ожидание продолжения, отказ, передача и показ личного виджета требуют обычной обработки следующей реплики.
        return 'assistant' === $last['role']
            && TurnResult::ANSWERED === ($last['status'] ?? TurnResult::ANSWERED)
            && empty($last['offer'])
            && empty($last['tools'])
            && $skill->handoff !== $last['content']
            && (self::REPLIES[self::GREETING] === $last['content'] || !str_ends_with(rtrim($last['content']), '?'))
            && !Classifier::refused($previous);
    }
}
