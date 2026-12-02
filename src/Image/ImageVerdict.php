<?php

declare(strict_types=1);

namespace XDep\AiBundle\Image;

use XDep\AiBundle\Guard\Masker;

/**
 * Принять фото или отклонить. У принятого — пометка для чат-модели, у отклонённого — текст для человека.
 */
final readonly class ImageVerdict
{
    private function __construct(
        public bool $accepted,
        public string $text,
    ) {
        $length = mb_strlen($text);
        if ('' === trim($text) || $length > 300) {
            throw new \InvalidArgumentException('Текст вердикта по фото — от 1 до 300 знаков.');
        }
    }

    /** Принять. Пометку увидит чат-модель вместо фото: «[Фото N: пометка]». */
    public static function accept(string $note): self
    {
        return new self(true, Masker::mask($note));
    }

    /** Отклонить. Текст увидит человек: что не так и что прислать. */
    public static function reject(string $text): self
    {
        return new self(false, $text);
    }
}
