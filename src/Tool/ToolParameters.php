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
                || array_diff(array_keys($field), ['type', 'enum', 'minLength', 'maxLength', 'description'])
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
        }
        $this->schema = $schema;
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
                'integer' => \is_int($value),
                'number' => \is_int($value) || (\is_float($value) && is_finite($value)),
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
}
