<?php

declare(strict_types=1);

namespace XDep\AiBundle\Guard;

/**
 * Календарные периоды бюджета: день, неделя с понедельника, месяц.
 */
final class Period
{
    public const string DAY = 'day';
    public const string WEEK = 'week';
    public const string MONTH = 'month';

    public const array ALL = [self::DAY, self::WEEK, self::MONTH];

    public const array TITLES = [self::DAY => 'день', self::WEEK => 'неделя', self::MONTH => 'месяц'];

    public static function start(string $period, \DateTimeImmutable $now): \DateTimeImmutable
    {
        return match ($period) {
            self::DAY => $now->setTime(0, 0),
            self::WEEK => $now->modify('monday this week')->setTime(0, 0),
            self::MONTH => $now->modify('first day of this month')->setTime(0, 0),
            default => throw new \InvalidArgumentException(\sprintf('Неизвестный период бюджета «%s».', $period)),
        };
    }

    /**
     * Когда период закончится и расход начнёт считаться заново.
     */
    public static function end(string $period, \DateTimeImmutable $now): \DateTimeImmutable
    {
        return match ($period) {
            self::DAY => self::start($period, $now)->modify('+1 day'),
            self::WEEK => self::start($period, $now)->modify('+7 days'),
            self::MONTH => self::start($period, $now)->modify('first day of next month'),
            default => throw new \InvalidArgumentException(\sprintf('Неизвестный период бюджета «%s».', $period)),
        };
    }

    /**
     * Имя текущего периода: по нему видно, сообщали ли уже о пороге в этом дне, неделе, месяце.
     */
    public static function key(string $period, \DateTimeImmutable $now): string
    {
        return self::start($period, $now)->format('Y-m-d');
    }
}
