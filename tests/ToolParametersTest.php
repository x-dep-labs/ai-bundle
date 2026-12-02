<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use XDep\AiBundle\Tool\ToolParameters;

final class ToolParametersTest extends TestCase
{
    public function testNumericBoundsAreChecked(): void
    {
        $parameters = new ToolParameters([
            'properties' => ['count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 3], 'share' => ['type' => 'number', 'minimum' => 0, 'maximum' => 0.5]],
            'required' => ['count'],
        ]);

        self::assertTrue($parameters->accepts(['count' => 1, 'share' => 0.5]));
        self::assertFalse($parameters->accepts(['count' => 4]));
        self::assertFalse($parameters->accepts(['count' => 0]));
        self::assertFalse($parameters->accepts(['count' => 2, 'share' => 0.51]));
    }

    public function testBoundsOnlyForNumbersAndInOrder(): void
    {
        foreach ([
            ['type' => 'string', 'minimum' => 1],
            ['type' => 'integer', 'minimum' => 'один'],
            ['type' => 'integer', 'minimum' => 5, 'maximum' => 1],
        ] as $field) {
            try {
                new ToolParameters(['properties' => ['x' => $field]]);
                self::fail('Схема должна быть отклонена: '.json_encode($field, \JSON_UNESCAPED_UNICODE));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testClosedSchemaRequiresEveryField(): void
    {
        $parameters = ToolParameters::closed([
            'kind' => ['type' => 'string', 'enum' => ['a', 'b']],
            'count' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10],
            'visible' => ['type' => 'boolean'],
        ]);

        self::assertSame(['kind', 'count', 'visible'], $parameters->definition()['required']);
        self::assertFalse($parameters->definition()['additionalProperties']);
        self::assertFalse($parameters->accepts(['kind' => 'a', 'count' => 1]), 'Все поля обязательны');
        self::assertFalse($parameters->accepts(['kind' => 'a', 'count' => 1, 'visible' => true, 'extra' => 1]), 'Лишних нет');
        self::assertTrue($parameters->accepts(['kind' => 'a', 'count' => 1, 'visible' => true]));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function openSchemas(): iterable
    {
        yield 'строка без перечня' => [['note' => ['type' => 'string']]];
        yield 'целое без границ' => [['count' => ['type' => 'integer', 'minimum' => 0]]];
        yield 'дробное число' => [['share' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1]]];
        yield 'префикс модуля' => [['xdep_flag' => ['type' => 'boolean']]];
        yield 'имя не по правилу' => [['Kind' => ['type' => 'boolean']]];
        yield 'пусто' => [[]];
        yield '21 поле' => [array_fill_keys(array_map(static fn (int $i): string => 'f'.$i, range(1, 21)), ['type' => 'boolean'])];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('openSchemas')]
    public function testClosedSchemaRejectsFreeText(array $fields): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ToolParameters::closed($fields);
    }
}
