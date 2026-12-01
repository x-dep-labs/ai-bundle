<?php

declare(strict_types=1);

namespace XDep\AiBundle\Gateway;

/**
 * Запрос к модели решений: она не пишет текст, а отвечает на заданные вопросы вероятностями.
 */
final readonly class DecisionRequest implements Call
{
    public string $role;

    /**
     * @param array<string, mixed>                $state     о чём спрашиваем; личных данных здесь быть не должно
     * @param array<string, array<string, mixed>> $questions вопросы в формате провайдера: type, instructions, criteria
     */
    public function __construct(
        public string $skill,
        public string $model,
        public array $state,
        public array $questions,
        public string $turnId,
        public int $settingsVersion = 0,
        public ?string $subject = null,
        public string $caller = self::PERSON,
    ) {
        $this->role = 'classifier';
    }
}
