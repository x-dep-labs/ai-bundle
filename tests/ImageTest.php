<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use XDep\AiBundle\Image\Image;

final class ImageTest extends TestCase
{
    private const string JPEG = "\xFF\xD8\xFF\xE0jpeg";
    private const string PNG = "\x89PNG\r\n\x1A\npng";
    private const string WEBP = 'RIFF0000WEBPVP8 ';

    /** @return iterable<string, array{string, string}> */
    public static function accepted(): iterable
    {
        yield 'JPEG' => ['image/jpeg', self::JPEG];
        yield 'PNG' => ['image/png', self::PNG];
        yield 'WebP' => ['image/webp', self::WEBP];
    }

    #[DataProvider('accepted')]
    public function testAcceptsEachSupportedType(string $mime, string $bytes): void
    {
        $image = new Image('photo-1', $mime, $bytes);

        self::assertSame('data:'.$mime.';base64,'.base64_encode($bytes), $image->dataUrl());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function rejected(): iterable
    {
        yield 'тип подменён' => ['photo-1', 'image/png', self::JPEG];
        yield 'тип не поддерживается' => ['photo-1', 'image/gif', "GIF89a\x01"];
        yield 'пустые байты' => ['photo-1', 'image/jpeg', ''];
        yield 'больше предела' => ['photo-1', 'image/jpeg', self::JPEG.str_repeat('x', Image::MAX_BYTES + 1 - \strlen(self::JPEG))];
        yield 'пустой номер' => ['', 'image/jpeg', self::JPEG];
        yield 'длинный номер' => [str_repeat('я', 65), 'image/jpeg', self::JPEG];
    }

    #[DataProvider('rejected')]
    public function testRejectsInvalidPhoto(string $id, string $mime, string $bytes): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Image($id, $mime, $bytes);
    }

    public function testExactLimitIsAccepted(): void
    {
        $image = new Image('big', 'image/jpeg', self::JPEG.str_repeat('x', Image::MAX_BYTES - \strlen(self::JPEG)));

        self::assertSame(Image::MAX_BYTES, \strlen($image->bytes));
    }

    public function testFromFileDetectsTypeBySignature(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, self::WEBP);

        try {
            $image = Image::fromFile($path);
            self::assertSame('image/webp', $image->mime);
            self::assertSame(basename($path), $image->id);
            self::assertSame('own-id', Image::fromFile($path, 'own-id')->id);

            file_put_contents($path, 'not a picture');
            $this->expectException(\InvalidArgumentException::class);
            Image::fromFile($path);
        } finally {
            unlink($path);
        }
    }
}
