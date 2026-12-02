<?php

declare(strict_types=1);

namespace XDep\AiBundle\Image;

/**
 * Фото, которое человек приложил к реплике: байты и тип. Модуль не хранит фото, а только передаёт их в вызов осмотра.
 *
 * Тип определяется по первым байтам файла, а не по имени или заголовку запроса.
 */
final readonly class Image
{
    public const array MIMES = ['image/jpeg', 'image/png', 'image/webp'];
    /** Предел одного фото. Приведённое фото 1568 пикселей весит 0,1–0,6 МиБ. */
    public const int MAX_BYTES = 5 * 1024 * 1024;
    /** Больше картинок в одном вызове шлюз не отправляет. */
    public const int MAX_PER_CALL = 10;

    /**
     * @param string $id    номер фото у проекта, по нему вердикт связывается с файлом
     * @param string $mime  один из {@see self::MIMES}, совпадает с сигнатурой байтов
     * @param string $bytes содержимое файла
     */
    public function __construct(
        public string $id,
        public string $mime,
        #[\SensitiveParameter] public string $bytes,
    ) {
        if ('' === $id || mb_strlen($id) > 64) {
            throw new \InvalidArgumentException('Номер фото — от 1 до 64 знаков.');
        }
        if (!\in_array($mime, self::MIMES, true)) {
            throw new \InvalidArgumentException('Тип фото не поддерживается: '.$mime.'.');
        }
        if ('' === $bytes || \strlen($bytes) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Фото пустое или больше 5 МиБ.');
        }
        if (self::sniff($bytes) !== $mime) {
            throw new \InvalidArgumentException('Содержимое фото не совпадает с типом '.$mime.'.');
        }
    }

    /**
     * Фото из файла. Тип — по сигнатуре; номер по умолчанию — имя файла.
     */
    public static function fromFile(string $path, ?string $id = null): self
    {
        $bytes = @file_get_contents($path);
        if (false === $bytes) {
            throw new \InvalidArgumentException('Файл фото не читается: '.basename($path).'.');
        }
        $mime = self::sniff($bytes);
        if (null === $mime) {
            throw new \InvalidArgumentException('Файл не JPEG, PNG или WebP: '.basename($path).'.');
        }

        return new self($id ?? basename($path), $mime, $bytes);
    }

    /** Фото для запроса к модели: data URL с base64. */
    public function dataUrl(): string
    {
        return 'data:'.$this->mime.';base64,'.base64_encode($this->bytes);
    }

    private static function sniff(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'image/png',
            \strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF') && 'WEBP' === substr($bytes, 8, 4) => 'image/webp',
            default => null,
        };
    }
}
