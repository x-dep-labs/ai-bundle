<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tool;

/**
 * Ответ проекта на факт личной карточки: фраза со значением и, если из реплики неясно, о чём речь, варианты для выбора.
 *
 * Всё содержимое идёт только человеку. Выбор по словам реплики и по клику решает проект: модель вариантов не видит.
 */
final readonly class FactAnswer
{
    /**
     * @param string|null                            $caption фраза над карточкой. При неясности — итог или список: клиент без поддержки выбора видит её
     * @param string                                 $prompt  вопрос над вариантами: «По какому заказу?»
     * @param list<array{id: string, label: string}> $choices варианты; id — ключ проекта, он возвращается при клике
     * @param string|null                            $chosen  id варианта, по которому дана фраза (проект выбрал по словам реплики или человек кликнул)
     */
    public function __construct(
        public ?string $caption,
        public string $prompt = '',
        public array $choices = [],
        public ?string $chosen = null,
    ) {
        foreach ($choices as $choice) {
            if (!self::isChoice($choice)) {
                throw new \InvalidArgumentException('Вариант выбора — это непустые id и подпись.');
            }
        }
    }

    /** Варианты собирает проект, а PHP не проверяет типы элементов массива: проверка принимает любое значение. */
    private static function isChoice(mixed $choice): bool
    {
        return \is_string($choice['id'] ?? null) && '' !== $choice['id'] && \is_string($choice['label'] ?? null) && '' !== $choice['label'];
    }
}
