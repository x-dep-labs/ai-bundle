<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests\Support;

use XDep\AiBundle\Image\AsImageInspector;
use XDep\AiBundle\Image\ImageInspector;
use XDep\AiBundle\Image\ImageVerdict;

/**
 * Осмотр для тестов: принимает чёткое фото предмета, остальное отклоняет.
 */
#[AsImageInspector(
    key: 'item',
    instructions: 'Определи, есть ли на фото предмет и чёткое ли фото.',
    schema: [
        'kind' => ['type' => 'string', 'enum' => ['object', 'nothing']],
        'quality' => ['type' => 'string', 'enum' => ['good', 'blurry']],
        'items' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10],
    ],
)]
final class PhotoInspector implements ImageInspector
{
    /** @var list<array<string, bool|int|string>> */
    public array $seen = [];
    public bool $explode = false;

    public function verdict(array $observation): ImageVerdict
    {
        $this->seen[] = $observation;
        if ($this->explode) {
            throw new \RuntimeException('Сбой в коде проекта.');
        }

        return match (true) {
            'nothing' === $observation['kind'] => ImageVerdict::reject('На фото не видно предмета. Сфотографируйте его целиком.'),
            'blurry' === $observation['quality'] => ImageVerdict::reject('Фото размыто. Переснимите, пожалуйста, при хорошем свете.'),
            default => ImageVerdict::accept(\sprintf('предмет, фото чёткое, предметов: %d', $observation['items'])),
        };
    }

    public static function attribute(): AsImageInspector
    {
        return (new \ReflectionClass(self::class))->getAttributes(AsImageInspector::class)[0]->newInstance();
    }
}
