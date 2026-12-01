<?php

declare(strict_types=1);

namespace XDep\AiBundle\Admin;

/**
 * Геометрия столбиков расхода по дням. Рисует шаблон встроенным SVG, здесь только числа.
 *
 * @internal
 */
final class SpendChart
{
    public const int WIDTH = 760;
    public const int HEIGHT = 220;
    private const int COMPACT_WIDTH = 350;
    private const int COMPACT_HEIGHT = 174;
    private const int LEFT = 64;
    private const int RIGHT = 12;
    private const int TOP = 12;
    private const int BOTTOM = 34;

    /**
     * @param array<string, int> $days  «ГГГГ-ММ-ДД» → миллионные доли рубля, по порядку
     * @param int|null           $limit предел на день, миллионные доли рубля
     *
     * @return array{width: int, height: int, empty: bool, bars: list<array{x: float, y: float, w: float, h: float, day: string, label: string, micro_rub: int, over: bool}>, limit_y: float|null, limit: int|null, left: int, right: float, ticks: list<array{y: float, micro_rub: int, label: string}>, x_labels: list<array{x: float, label: string, anchor: string}>, bottom: int}
     */
    public static function build(array $days, ?int $limit, bool $compact = false): array
    {
        $width = $compact ? self::COMPACT_WIDTH : self::WIDTH;
        $height = $compact ? self::COMPACT_HEIGHT : self::HEIGHT;
        $labelInterval = $compact ? 10 : 5;
        $count = max(1, \count($days));
        $peak = max([0, ...array_values($days)]);
        // Сильно удалённый предел оставляем в подписи, чтобы фактические суммы были видны на шкале.
        $limitOnScale = null !== $limit && (0 === $peak || $limit <= 2 * $peak);
        $max = self::niceMax(max($peak, $limitOnScale ? $limit : 0));
        // Оставляем место слева для длинной подписи шкалы и отступа до линии.
        $left = max(self::LEFT, mb_strlen(self::tickLabel($max)) * 8 + 12);
        $right = $width - self::RIGHT;
        $plotW = $right - $left;
        $plotH = $height - self::TOP - self::BOTTOM;
        $slot = $plotW / $count;
        $y = static fn (int $value): float => self::TOP + $plotH - ($max > 0 ? $plotH * $value / $max : 0);

        $bars = [];
        $labels = [];
        $i = 0;
        foreach ($days as $day => $value) {
            $x = $left + $i * $slot;
            $bars[] = [
                'x' => round($x + $slot * 0.15, 1), 'y' => round($y($value), 1), 'w' => round($slot * 0.7, 1),
                'h' => round(self::TOP + $plotH - $y($value), 1), 'day' => $day, 'label' => substr($day, 8, 2).'.'.substr($day, 5, 2),
                'micro_rub' => $value, 'over' => null !== $limit && $value > $limit,
            ];
            $isLast = $i === $count - 1;
            if ($isLast || (0 === $i % $labelInterval && $i < $count - 3)) {
                $labels[] = [
                    'x' => (float) match (true) {
                        0 === $i => $left, $isLast => $right, default => round($x + $slot / 2, 1),
                    },
                    'label' => substr($day, 8, 2).'.'.substr($day, 5, 2),
                    'anchor' => match (true) {
                        0 === $i => 'start', $isLast => 'end', default => 'middle',
                    },
                ];
            }
            ++$i;
        }
        $ticks = [];
        foreach (array_unique([0, intdiv($max, 2), $max]) as $value) {
            $ticks[] = ['y' => round($y($value), 1), 'micro_rub' => $value, 'label' => self::tickLabel($value)];
        }

        return [
            'width' => $width, 'height' => $height, 'empty' => 0 === $peak, 'bars' => $bars,
            'limit_y' => $limitOnScale ? round($y($limit), 1) : null, 'limit' => $limit,
            'left' => $left, 'right' => (float) $right, 'ticks' => $ticks, 'x_labels' => $labels,
            'bottom' => $height - self::BOTTOM + 18,
        ];
    }

    private static function tickLabel(int $microRub): string
    {
        if ($microRub > 0 && $microRub < 10_000) {
            return rtrim(number_format($microRub / 1_000_000, 6, ',', ''), '0').' ₽';
        }

        return number_format($microRub / 1_000_000, $microRub < 10_000_000 ? 2 : 0, ',', ' ').' ₽';
    }

    /**
     * Верх шкалы: ближайшее «круглое» число, которое делится пополам без дробей.
     */
    private static function niceMax(int $value): int
    {
        if ($value <= 0) {
            return 0;
        }
        $step = 10 ** (int) floor(log10($value));
        foreach ([1, 2, 3, 4, 5, 6, 8, 10] as $mult) {
            if ($value <= (int) round($step * $mult)) {
                return (int) round($step * $mult);
            }
        }

        return $value;
    }
}
