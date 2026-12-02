<?php

declare(strict_types=1);

namespace XDep\AiBundle\Image;

use XDep\AiBundle\Tool\ToolParameters;

/**
 * Осмотр фото, который описывает проект: что модель должна определить на каждом фото и в каких значениях.
 *
 * Класс с атрибутом реализует {@see ImageInspector} и по наблюдению решает, принять ли фото. Навык подключает
 * осмотр ключом: `skills.<навык>.images.inspector`.
 *
 * Схема — карта «поле → описание»: строка только с перечнем (enum), целое число с обеими границами или да/нет.
 * Свободного текста нет: надпись на фото не попадёт в диалог дословно.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class AsImageInspector
{
    /** Поле, которое модуль добавляет к схеме проекта: в кадре документ или банковская карта. */
    public const string SENSITIVE = 'xdep_sensitive';

    public ToolParameters $parameters;

    /**
     * @param string                              $key          ключ, по которому навык выбирает осмотр
     * @param string                              $instructions что определить на фото: модель получает это после правил модуля
     * @param array<string, array<string, mixed>> $schema       поля одного наблюдения
     */
    public function __construct(
        public string $key,
        public string $instructions,
        public array $schema,
    ) {
        if (1 !== preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key)) {
            throw new \InvalidArgumentException(\sprintf('Ключ осмотра «%s»: латиница в нижнем регистре, цифры и «_», до 64 знаков.', $key));
        }
        $length = mb_strlen(trim($instructions));
        if ($length < 1 || $length > 2000) {
            throw new \InvalidArgumentException(\sprintf('Указания осмотра «%s» — от 1 до 2000 знаков.', $key));
        }
        $this->parameters = ToolParameters::closed($schema);
    }

    /**
     * JSON Schema одного наблюдения: поля проекта и флаг модуля.
     *
     * @return array<string, mixed>
     */
    public function observation(): array
    {
        $schema = $this->parameters->definition();
        $schema['properties'] = (array) $schema['properties'];
        $schema['properties'][self::SENSITIVE] = ['type' => 'boolean', 'description' => 'В кадре документ, удостоверяющий личность, или банковская карта.'];
        $schema['required'][] = self::SENSITIVE;

        return $schema;
    }
}
