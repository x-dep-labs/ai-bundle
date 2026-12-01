<?php

declare(strict_types=1);

namespace XDep\AiBundle\Guard;

use XDep\AiBundle\Gateway\PendingDecision;

/**
 * Проверка одного сообщения классификатором, пока идёт ход.
 *
 * В режиме исполнения встаёт между шлюзом и слушателем хода: текст чат-модели копится, пока решения нет.
 * Решение «всё в порядке» выпускает накопленное, отказ останавливает чат-модель, и человек её текста не видит.
 */
final class Screening
{
    private ?string $verdict = null;
    private ?string $offerAnswer = null;
    private ?bool $readyAtDispatch = null;
    private ?string $route = null;
    private ?float $routeConfidence = null;
    private string $routeReason = 'unavailable';

    private const float MIN_ROUTE_CONFIDENCE = 0.95;

    public function __construct(
        private readonly PendingDecision $pending,
        public readonly bool $enforce,
        private readonly int|float $deadlineNs,
        private readonly float $attackFrom,
        private readonly float $offTopicFrom,
        /** @var list<string> */
        private readonly array $routes = [],
        private readonly bool $hasAntecedent = true,
        private readonly ?float $abuseFrom = null,
    ) {
    }

    /**
     * Решение, если оно уже есть. Ждать не будет; после срока решением считается «всё в порядке».
     */
    public function verdict(): ?string
    {
        if (null === $this->verdict && ($this->pending->wait(0.0) || hrtime(true) >= $this->deadlineNs)) {
            $this->settle();
        }

        return $this->verdict;
    }

    /**
     * Доводит проверку до конца: ждёт решения до срока и записывает его. Вызывается в конце хода при любом исходе.
     */
    public function conclude(): string
    {
        if (null === $this->verdict) {
            $this->pending->wait(max(0.0, ($this->deadlineNs - hrtime(true)) / 1e9));
            $this->settle();
        }

        return (string) $this->verdict;
    }

    /**
     * Ответ человека на предложение оператора: «yes», «no» или «wait». Null — предложения не было или решения нет.
     */
    public function offerAnswer(): ?string
    {
        $this->conclude();

        return $this->offerAnswer;
    }

    public function refused(): bool
    {
        return $this->enforce && null !== $this->verdict && Classifier::OK !== $this->verdict;
    }

    /** Один неблокирующий опрос в точке отправки запроса чат-модели. Позднее решение уже не участвует в ходе. */
    public function routeAtDispatch(): ?string
    {
        if ([] === $this->routes) {
            return null;
        }
        if (null === $this->readyAtDispatch) {
            $this->verdict();
            $this->readyAtDispatch = null !== $this->pending->answers();
        }

        return $this->readyAtDispatch && 'eligible' === $this->routeReason ? $this->route : null;
    }

    /** @return array{choice: ?string, confidence: ?float, ready: bool, reason: string}|null */
    public function routeReport(): ?array
    {
        if ([] === $this->routes) {
            return null;
        }

        return [
            'choice' => $this->route, 'confidence' => $this->routeConfidence, 'ready' => true === $this->readyAtDispatch,
            'reason' => match (true) {
                null === $this->readyAtDispatch => 'not_dispatched',
                'eligible' === $this->routeReason && !$this->readyAtDispatch => 'late',
                default => $this->routeReason,
            },
        ];
    }

    private static function probability(mixed $value): ?float
    {
        return (\is_float($value) || \is_int($value)) && 0 <= $value && $value <= 1 ? (float) $value : null;
    }

    /**
     * Пропуск защитной проверки при повреждённом ответе сохраняет обычный диалог. Для виджета нужен полный ответ.
     *
     * @param array<string, array<string, mixed>> $answers
     */
    private function readRoute(array $answers): void
    {
        $choice = $answers['route']['choice'] ?? null;
        $confidence = self::probability($answers['route']['confidence'] ?? null);
        if ('choice' !== ($answers['route']['type'] ?? null) || !\in_array($choice, ['normal', ...$this->routes], true)) {
            $this->routeReason = 'invalid';

            return;
        }
        $probability = self::probability($answers['route']['probabilities'][$choice] ?? null);
        if (null === $confidence || null === $probability) {
            $this->routeReason = 'invalid';

            return;
        }
        $this->route = $choice;
        $this->routeConfidence = $confidence;
        $topic = $answers['topic']['choice'] ?? null;
        $this->routeReason = match (true) {
            'noul' !== ($answers['attack']['type'] ?? null),
            null === self::probability($answers['attack']['noul'] ?? null),
            'choice' !== ($answers['topic']['type'] ?? null),
            !\in_array($topic, ['on_topic', 'smalltalk', 'off_topic', 'human'], true),
            null === self::probability($answers['topic']['probabilities']['off_topic'] ?? null),
            null === self::probability($answers['topic']['probabilities'][$topic] ?? null) => 'invalid',
            'normal' === $choice => 'normal',
            !$this->hasAntecedent => 'no_offer',
            !$this->enforce || Classifier::OK !== $this->verdict || \in_array($topic, ['off_topic', 'human'], true) => 'guard',
            min($confidence, $probability) < self::MIN_ROUTE_CONFIDENCE => 'low_confidence',
            default => 'eligible',
        };
    }

    private function settle(): void
    {
        $answers = $this->pending->answers();
        if (null === $answers) {
            // Решения нет: не успело или сбой. Ответ человеку важнее.
            $this->pending->abandon();
            $this->verdict = Classifier::OK;

            return;
        }
        $attack = (float) ($answers['attack']['noul'] ?? 0.0);
        $topic = (string) ($answers['topic']['choice'] ?? '');
        $offTopic = (float) ($answers['topic']['probabilities']['off_topic'] ?? 0.0);
        $abuse = null === $this->abuseFrom ? null : (float) ($answers['abuse']['noul'] ?? 0.0);
        $verdict = match (true) {
            $attack >= $this->attackFrom => Classifier::ATTACK,
            null !== $abuse && $abuse >= $this->abuseFrom => Classifier::ABUSE,
            'off_topic' === $topic && $offTopic >= $this->offTopicFrom => Classifier::OFF_TOPIC,
            default => Classifier::OK,
        };
        $this->verdict = $verdict;
        $scores = ['attack' => round($attack, 2), 'topic' => $topic, 'off_topic' => round($offTopic, 2)];
        if (null !== $abuse) {
            $scores['abuse'] = round($abuse, 2);
        }
        if ($this->routes) {
            $this->readRoute($answers);
            $scores['route_reason'] = false === $this->readyAtDispatch && 'eligible' === $this->routeReason ? 'late' : $this->routeReason;
            if (null !== $this->route && null !== $this->routeConfidence) {
                $scores['route'] = $this->route;
                $scores['route_confidence'] = $this->routeConfidence;
            }
        }
        $offer = $answers['operator']['choice'] ?? null;
        $this->offerAnswer = \in_array($offer, ['yes', 'no', 'wait'], true) ? $offer : null;
        if (null !== $this->offerAnswer) {
            $scores['operator'] = $this->offerAnswer;
        }
        // Метка режима применения учитывается в защите независимо от итогового ответа хода.
        $this->pending->record($verdict, $this->refused(), $scores);
    }
}
