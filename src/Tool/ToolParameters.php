<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tool;

/** Закрытая схема объекта с именованными скалярными полями для публичного инструмента. */
final readonly class ToolParameters
{
    /** @var array<string, mixed> */
    private array $schema;

    /** @param array<string, mixed> $schema */
    public function __construct(array $schema = [])
    {
        $schema += ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
        $properties = $schema['properties'];
        $required = $schema['required'] ?? [];
        if ('object' !== $schema['type'] || false !== $schema['additionalProperties']
            || array_diff(array_keys($schema), ['type', 'properties', 'required', 'additionalProperties', 'description'])
            || !\is_array($properties) || !\is_array($required) || !array_is_list($required)
            || array_filter($required, static fn (mixed $key): bool => !\is_string($key) || !isset($properties[$key]))) {
            throw new \InvalidArgumentException('Параметры инструмента должны образовывать закрытый объект с объявленными полями.');
        }

        foreach ($properties as $name => $field) {
            if (!\is_string($name) || '' === $name || !\is_array($field)
                || !\in_array($field['type'] ?? null, ['string', 'integer', 'number', 'boolean'], true)
                || array_diff(array_keys($field), ['type', 'enum', 'minLength', 'maxLength', 'minimum', 'maximum', 'description'])
                || (isset($field['enum']) && (!\is_array($field['enum']) || !array_is_list($field['enum']) || [] === $field['enum']))) {
                throw new \InvalidArgumentException('Неподдерживаемая схема поля инструмента.');
            }
            foreach (['minLength', 'maxLength'] as $length) {
                if (\array_key_exists($length, $field) && ('string' !== $field['type'] || !\is_int($field[$length]) || $field[$length] < 0)) {
                    throw new \InvalidArgumentException('Ограничение длины должно быть целым неотрицательным числом для строкового поля.');
                }
            }
            if (($field['minLength'] ?? 0) > ($field['maxLength'] ?? \PHP_INT_MAX)) {
                throw new \InvalidArgumentException('Минимальная длина поля превышает максимальную.');
            }
            foreach (['minimum', 'maximum'] as $bound) {
                if (\array_key_exists($bound, $field) && (!\in_array($field['type'], ['integer', 'number'], true)
                    || !(\is_int($field[$bound]) || (\is_float($field[$bound]) && is_finite($field[$bound]))))) {
                    throw new \InvalidArgumentException('Границы значения задаются числами и только у числового поля.');
                }
            }
            if (($field['minimum'] ?? -\INF) > ($field['maximum'] ?? \INF)) {
                throw new \InvalidArgumentException('Нижняя граница поля больше верхней.');
            }
        }
        $this->schema = $schema;
    }

    /**
     * Схема ответа модели, где нет места свободному тексту: строки только из перечня, целые числа с обеими границами,
     * да и нет. Все поля обязательны, лишних нет.
     *
     * @param array<string, array<string, mixed>> $fields имя поля → его описание
     */
    public static function closed(array $fields): self
    {
        if ([] === $fields || \count($fields) > 20) {
            throw new \InvalidArgumentException('В закрытой схеме от 1 до 20 полей.');
        }
        foreach ($fields as $name => $field) {
            if (1 !== preg_match('/^[a-z][a-z0-9_]{0,31}$/', $name) || str_starts_with($name, 'xdep_')) {
                throw new \InvalidArgumentException(\sprintf('Имя поля «%s»: латиница в нижнем регистре, цифры и «_», до 32 знаков, без префикса xdep_.', $name));
            }
            $type = $field['type'] ?? null;
            if ('string' === $type && !isset($field['enum'])) {
                throw new \InvalidArgumentException(\sprintf('Строковое поле «%s» — только с перечнем значений (enum).', $name));
            }
            if ('integer' === $type && (!isset($field['minimum']) || !isset($field['maximum']))) {
                throw new \InvalidArgumentException(\sprintf('Целое поле «%s» — только с границами minimum и maximum.', $name));
            }
            if ('number' === $type) {
                throw new \InvalidArgumentException(\sprintf('Поле «%s»: дробные числа в закрытой схеме не допускаются.', $name));
            }
        }

        return new self(['properties' => $fields, 'required' => array_keys($fields)]);
    }

    public function hasField(string $field): bool
    {
        return isset($this->schema['properties'][$field]);
    }

    public function hasFields(): bool
    {
        return [] !== $this->schema['properties'];
    }

    /** @return array<string, mixed> JSON-описание для провайдера */
    public function definition(bool $withPublicAnswer = false): array
    {
        $schema = $this->schema;
        if ($withPublicAnswer) {
            // Поле описывает ответ помощника. Коннектор личной карточки по-прежнему не принимает аргументы.
            $schema['properties']['public_answer'] = ['type' => 'string', 'description' => 'Ответ на отдельный общий вопрос по правилу 5, иначе пустая строка.'];
            $schema['required'][] = 'public_answer';
        }
        $schema['properties'] = (object) $schema['properties'];

        return $schema;
    }

    /** @return array<string, mixed>|null null — модель прислала неподходящие аргументы */
    public function decode(mixed $json, bool $withPublicAnswer = false, ?string &$publicAnswer = null): ?array
    {
        // Некоторые провайдеры опускают строку аргументов при вызове функции без параметров.
        if ((null === $json || '' === $json) && !$this->hasFields()) {
            return [];
        }
        if (!\is_string($json)) {
            return null;
        }
        $object = json_decode($json, depth: 12);
        if (!$object instanceof \stdClass) {
            return null;
        }
        $values = (array) $object;
        if ($withPublicAnswer && \array_key_exists('public_answer', $values)) {
            $reply = $values['public_answer'];
            unset($values['public_answer']);
            if (!\is_string($reply)) {
                return null;
            }
        }
        if (!$this->accepts($values)) {
            return null;
        }
        $publicAnswer = $reply ?? null;

        return $values;
    }

    /** @param array<string, mixed> $values */
    public function accepts(array $values): bool
    {
        $fields = $this->schema['properties'];
        if (array_diff($this->schema['required'] ?? [], array_keys($values)) || array_diff_key($values, $fields)) {
            return false;
        }
        foreach ($values as $key => $value) {
            $field = $fields[$key];
            $valid = match ($field['type']) {
                'string' => \is_string($value) && mb_strlen($value) >= ($field['minLength'] ?? 0) && mb_strlen($value) <= ($field['maxLength'] ?? \PHP_INT_MAX),
                'integer' => \is_int($value) && self::within($value, $field),
                'number' => (\is_int($value) || (\is_float($value) && is_finite($value))) && self::within($value, $field),
                'boolean' => \is_bool($value),
                // Других типов конструктор не пускает.
                default => false,
            };
            if (!$valid || (isset($field['enum']) && !\in_array($value, $field['enum'], true))) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $field */
    private static function within(int|float $value, array $field): bool
    {
        return $value >= ($field['minimum'] ?? -\INF) && $value <= ($field['maximum'] ?? \INF);
    }
}
