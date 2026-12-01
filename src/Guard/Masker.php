<?php

declare(strict_types=1);

namespace XDep\AiBundle\Guard;

/**
 * Прячет в тексте человека данные, которые узнаются по формату: телефон, почту, номер карты, паспорт, СНИЛС и ИНН.
 *
 * На их месте остаётся метка без номера — «[телефон]». Обратно значение не восстановить: оно не хранится нигде.
 * Работает до всего остального: модель, поиск, классификатор, журнал и подписчики получают уже текст с метками.
 *
 * Чего маскировка не умеет: имена, адреса и всё, что сказано словами. Это данные без формата, их узнаёт только
 * модель; локальной модели в модуле нет. У провайдера есть своя маскировка на ключе — она вторая линия.
 */
final class Masker
{
    public const array LABELS = [
        'email' => '[почта]', 'card' => '[номер карты]', 'snils' => '[СНИЛС]', 'inn' => '[ИНН]', 'phone' => '[телефон]', 'passport' => '[паспорт]',
    ];

    /** Порядок важен: совпадение, найденное раньше, не отдаёт свои знаки следующим. */
    private const array PATTERNS = [
        'email' => '/[\p{L}\d._%+\-]+@[\p{L}\d\-]+(?:\.[\p{L}\d\-]+)+/u',
        'card' => '/(?<![\d\p{L}])\d(?:[ \-]?\d){12,18}(?!\d)/u',
        'snils' => '/(?<![\d\p{L}])\d{3}[ \-]?\d{3}[ \-]?\d{3}[ \-]?\d{2}(?!\d)/u',
        'inn' => '/(?<![\d\p{L}])(?:\d{12}|\d{10})(?!\d)/u',
        'phone' => '/(?<![\d\p{L}\-])(?:(?:\+7|7|8)[ \-]?\(?\d{3}\)?|\(?9\d{2}\)?|\(\d{3}\))[ \-]?\d{3}[ \-]?\d{2}[ \-]?\d{2}(?!\d)/u',
        'passport' => '/(?<![\d\p{L}])\d{2} ?\d{2} \d{6}(?!\d)|(?:паспорт|сери[яию])\D{0,24}\K\d{2} ?\d{2}\D{0,10}\d{6}(?!\d)/iu',
    ];

    /**
     * Текст, в котором форматные данные заменены метками.
     */
    public static function mask(string $text): string
    {
        return self::replace($text, static fn (string $kind): string => self::LABELS[$kind]);
    }

    /**
     * Текст без форматных данных и без меток: для поиска. Метка «[телефон]» нашла бы записи о телефонах из базы знаний.
     */
    public static function strip(string $text): string
    {
        return trim((string) preg_replace('/\s{2,}/u', ' ', str_replace(self::LABELS, ' ', self::replace($text, static fn (): string => ' '))));
    }

    /**
     * @param callable(string): string $with чем заменить найденное значение этого вида
     */
    private static function replace(string $text, callable $with): string
    {
        foreach (self::PATTERNS as $kind => $pattern) {
            $text = (string) preg_replace_callback(
                $pattern,
                static fn (array $m): string => self::valid($kind, (string) preg_replace('/\D/', '', $m[0])) ? $with($kind) : $m[0],
                $text,
            );
        }

        return $text;
    }

    /**
     * Контрольные числа отсекают случайные цифры: сумма заказа или номер чека не станут «картой» или «ИНН».
     */
    private static function valid(string $kind, string $digits): bool
    {
        $d = array_map('intval', str_split($digits));
        $sum = static fn (array $weights): int => array_sum(array_map(static fn (int $w, int $i): int => $w * $d[$i], $weights, array_keys($weights)));

        switch ($kind) {
            case 'card':
                $total = 0;
                foreach (array_reverse($d) as $i => $digit) {
                    $digit = 1 === $i % 2 ? $digit * 2 : $digit;
                    $total += $digit > 9 ? $digit - 9 : $digit;
                }

                return 0 === $total % 10 && $total > 0;
            case 'snils':
                $control = $sum([9, 8, 7, 6, 5, 4, 3, 2, 1]) % 101;

                return (100 === $control ? 0 : $control) === $d[9] * 10 + $d[10];
            case 'inn':
                if (10 === \count($d)) {
                    return $sum([2, 4, 10, 3, 5, 9, 4, 6, 8]) % 11 % 10 === $d[9] && array_sum($d) > 0;
                }

                return $sum([7, 2, 4, 10, 3, 5, 9, 4, 6, 8]) % 11 % 10 === $d[10] && $sum([3, 7, 2, 4, 10, 3, 5, 9, 4, 6, 8]) % 11 % 10 === $d[11] && array_sum($d) > 0;
            default:
                return true;
        }
    }
}
