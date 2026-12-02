<?php

declare(strict_types=1);

namespace XDep\AiBundle\Gateway;

/**
 * Проверенные модели. К модели, которой здесь нет, шлюз не обращается.
 */
final readonly class ModelCatalog
{
    /**
     * @param array<string, array{title?: string|null, roles?: list<string>, reasoning?: string|null, input_price?: float|int|null, output_price?: float|int|null, image_tokens?: int|null}> $models
     */
    public function __construct(private array $models)
    {
    }

    public function has(string $id): bool
    {
        return isset($this->models[$id]);
    }

    public function allows(string $id, string $role): bool
    {
        return \in_array($role, $this->models[$id]['roles'] ?? [], true);
    }

    /**
     * Уровень рассуждений, который шлюз задаёт явно. Значение «none» выключает рассуждения:
     * у части моделей они включены по умолчанию и оплачиваются как выходные токены.
     */
    public function reasoning(string $id): ?string
    {
        return $this->models[$id]['reasoning'] ?? null;
    }

    /**
     * Сколько входных токенов отложить под одну картинку. 0 — модель картинок не принимает или их цена не задана.
     */
    public function imageTokens(string $id): int
    {
        return (int) ($this->models[$id]['image_tokens'] ?? 0);
    }

    /**
     * Сколько отложить под вызов, в миллионных долях рубля: верхняя граница его стоимости.
     *
     * Цена в каталоге — рубли за миллион токенов, то есть миллионные доли рубля за токен. Числа входных токенов
     * до вызова никто не знает, поэтому каждый знак запроса считается токеном: у русского текста токенов меньше,
     * чем знаков, так что оценка сверху. Выход считается по потолку ответа целиком. Каждая картинка добавляет
     * к входу {@see imageTokens()} токенов.
     */
    public function reserveMicroRub(string $id, int $inputChars, int $maxOutputTokens, int $images = 0): int
    {
        $model = $this->models[$id] ?? [];
        $input = $inputChars + $images * $this->imageTokens($id);

        return (int) ceil($input * (float) ($model['input_price'] ?? 0) + $maxOutputTokens * (float) ($model['output_price'] ?? 0));
    }

    /**
     * @return array<string, array{title: string, roles: list<string>, reasoning: string|null, input_price: float, output_price: float, image_tokens: int}>
     */
    public function all(): array
    {
        $all = [];
        foreach ($this->models as $id => $model) {
            $all[$id] = [
                'title' => $model['title'] ?? $id,
                'roles' => $model['roles'] ?? [],
                'reasoning' => $model['reasoning'] ?? null,
                'input_price' => (float) ($model['input_price'] ?? 0),
                'output_price' => (float) ($model['output_price'] ?? 0),
                'image_tokens' => (int) ($model['image_tokens'] ?? 0),
            ];
        }

        return $all;
    }

    /**
     * @return list<string>
     */
    public function forRole(string $role): array
    {
        return array_values(array_filter(array_keys($this->models), fn (string $id): bool => $this->allows($id, $role)));
    }
}
