<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tool;

use Psr\Log\LoggerInterface;
use XDep\AiBundle\Turn\Subject;

/** Личный инструмент, объявленный в настройках модуля. */
final readonly class PersonalCardTool implements ArgumentWidgetTool
{
    public function __construct(
        public AsAiTool $metadata,
        private PersonalCardRepository $repository,
        private string $card,
        private string $widgetType,
        private string $fallback,
        private ?PersonalCardFacts $facts = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function show(Subject $subject): Widget
    {
        $owner = $subject->id ?? throw new \LogicException('Для личной карточки нужен установленный сервером владелец.');

        return new Widget($this->widgetType, $this->repository->read($this->card, $owner), $this->fallback);
    }

    /** Единственный параметр модели у личной карточки — ключ факта; по нему над карточкой появляется фраза проекта. */
    public function call(Subject $subject, array $arguments): Widget
    {
        $widget = $this->show($subject);

        [$caption, $choices] = $this->overlay($subject, $arguments);

        return new Widget($widget->type, $widget->data, $widget->fallback, caption: $caption, choices: $choices);
    }

    /**
     * Фраза и выбор над карточкой без чтения самой карточки.
     *
     * @param array<string, mixed> $arguments проверенные параметры вызова
     *
     * @return array{0: string|null, 1: array{fact: string, prompt: string, items: list<array{id: string, label: string}>, chosen: string|null}|null}
     */
    public function overlay(Subject $subject, array $arguments): array
    {
        $answer = $this->answer($subject, $arguments);
        $fact = $arguments[AsAiTool::FACT] ?? '';
        $choices = null === $answer || [] === $answer->choices || !\is_string($fact) ? null
            : ['fact' => $fact, 'prompt' => $answer->prompt, 'items' => $answer->choices, 'chosen' => $answer->chosen];

        return [$answer?->caption, $choices];
    }

    /**
     * Фраза над карточкой без вариантов выбора.
     *
     * @param array<string, mixed> $arguments проверенные параметры вызова
     */
    public function caption(Subject $subject, array $arguments): ?string
    {
        return $this->answer($subject, $arguments)?->caption;
    }

    /**
     * Ответ проекта на факт или null. Сбой проекта не прячет карточку: она показывается без фразы.
     * Реплика человека берётся из того же окна, по которому модель выбрала факт; выбор — из контекста вызова (клик или сохранённый), прежний выбор диалога — из того же контекста.
     *
     * @param array<string, mixed> $arguments проверенные параметры вызова
     */
    public function answer(Subject $subject, array $arguments): ?FactAnswer
    {
        $fact = $arguments[AsAiTool::FACT] ?? AsAiTool::NO_FACT;
        if (null === $this->facts || null === $subject->id || !\is_string($fact) || !isset($this->metadata->facts[$fact])) {
            return null;
        }
        try {
            $said = $subject->userMessages();
            $context = $subject->toolContext($this->metadata->name);
            $choice = $context['choice'] ?? null;
            $earlier = $context['earlier'] ?? null;
            $answer = $this->facts->fact($this->card, $fact, $subject->id, [] === $said ? '' : (string) end($said), \is_string($choice) ? $choice : null, \is_string($earlier) ? $earlier : null);
        } catch (\Throwable $error) {
            // Текст ошибки в журнал не идёт: в нём могут оказаться данные человека.
            $this->logger?->error('Факт «{fact}» карточки «{tool}» не получен: {class} в {file}:{line}.', [
                'fact' => $fact, 'tool' => $this->metadata->name, 'class' => $error::class, 'file' => $error->getFile(), 'line' => $error->getLine(),
            ]);

            return null;
        }

        if (null === $answer) {
            return null;
        }
        $caption = null === $answer->caption || '' === trim($answer->caption) ? null : trim($answer->caption);

        return $caption === $answer->caption ? $answer : new FactAnswer($caption, $answer->prompt, $answer->choices, $answer->chosen);
    }
}
