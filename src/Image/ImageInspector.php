<?php

declare(strict_types=1);

namespace XDep\AiBundle\Image;

/**
 * Решение проекта по одному фото. Класс помечается {@see AsImageInspector}.
 */
interface ImageInspector
{
    /**
     * @param array<string, bool|int|string> $observation значения полей схемы проекта, уже проверенные по ней
     */
    public function verdict(array $observation): ImageVerdict;
}
