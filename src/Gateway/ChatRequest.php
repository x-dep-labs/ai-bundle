<?php

declare(strict_types=1);

namespace XDep\AiBundle\Gateway;

/**
 * Один вызов модели.
 *
 * Навык и потолок выходных токенов обязательны: без навыка нельзя проверить рубильник
 * и посчитать расход, без потолка нельзя ограничить стоимость вызова.
 */
final readonly class ChatRequest implements Call
{
    /**
     * @param list<array<string, mixed>> $messages       сообщения в формате OpenAI: role, content, tool_calls, tool_call_id
     * @param list<array<string, mixed>> $tools          описания инструментов в формате OpenAI
     * @param string|null                $subject        постоянная обезличенная метка собеседника; персональные данные сюда не передаются
     * @param float|null                 $temperature    разброс ответа; null — значение поставщика модели
     * @param string                     $caller         кто вызывает: константа {@see Call}
     * @param array<string, mixed>|null  $responseFormat JSON Schema ответа
     */
    public function __construct(
        public string $skill,
        public string $model,
        public array $messages,
        public int $maxTokens,
        public string $turnId,
        public int $settingsVersion = 0,
        public string $role = 'chat',
        public array $tools = [],
        public ?string $subject = null,
        public ?float $temperature = null,
        public string $caller = self::PERSON,
        /** Одно текстовое уточнение после результата инструмента. */
        public bool $textOnly = false,
        /** JSON Schema ответа: модель отвечает строго по ней (response_format json_schema). null — свободный текст. */
        public ?array $responseFormat = null,
    ) {
        if ($maxTokens < 1) {
            throw new \InvalidArgumentException('Потолок выходных токенов должен быть положительным.');
        }
        if ('' === $skill || '' === $model || '' === $turnId) {
            throw new \InvalidArgumentException('Навык, модель и номер хода обязательны.');
        }
    }
}
