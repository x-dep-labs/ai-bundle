<?php

declare(strict_types=1);

namespace XDep\AiBundle\Turn;

use XDep\AiBundle\Guard\Masker;

/**
 * Собеседник: кто пишет в этом диалоге.
 *
 * Его называет проект — по своей сессии. Модель на него повлиять не может: ни метка, ни идентификатор
 * не приходят от неё и не зависят от текста сообщения.
 */
final readonly class Subject
{
    private function __construct(
        /** Обезличенная метка: уходит провайдеру и в журнал вызовов. Форматные персональные данные (телефон, почта, номер документа или карты) модуль заменяет метками сам. */
        public string $label,
        /** Кто это в проекте; null — человек себя не назвал. Модели и провайдеру не передаётся. */
        public ?string $id,
        /** @var array<string, array<string, mixed>|(\Closure(): array<string, mixed>)> Контекст инструментов хоста. В запрос к модели и в журнал не входит. */
        private array $toolContexts = [],
        /** @var array<string, string> Подсказки, явно разрешённые хостом для описаний публичных инструментов. */
        private array $publicToolHints = [],
        /** @var list<string> Маскированные слова клиента из окна текущего хода. Только для проверки параметров инструмента. */
        private array $userMessages = [],
    ) {
    }

    /**
     * Человек себя не назвал.
     */
    public static function guest(string $label = ''): self
    {
        return new self(Masker::mask($label), null);
    }

    /**
     * Человек, которого проект узнал.
     */
    public static function person(string $id, string $label = ''): self
    {
        if ('' === $id) {
            throw new \InvalidArgumentException('У известного собеседника должен быть идентификатор.');
        }

        return new self(Masker::mask($label), $id);
    }

    /**
     * Отложенный выбор данных вычисляется, только когда инструменту действительно нужен контекст.
     *
     * @param array<string, mixed>|(\Closure(): array<string, mixed>) $context
     */
    public function withToolContext(string $tool, array|\Closure $context): self
    {
        $contexts = $this->toolContexts;
        $contexts[$tool] = $context;

        return new self($this->label, $this->id, $contexts, $this->publicToolHints, $this->userMessages);
    }

    /** @return array<string, mixed> */
    public function toolContext(string $tool): array
    {
        $context = $this->toolContexts[$tool] ?? [];

        return $context instanceof \Closure ? $context() : $context;
    }

    public function withPublicToolHint(string $tool, string $hint): self
    {
        $hints = $this->publicToolHints;
        $hints[$tool] = $hint;

        return new self($this->label, $this->id, $this->toolContexts, $hints, $this->userMessages);
    }

    public function publicToolHint(string $tool): string
    {
        return $this->publicToolHints[$tool] ?? '';
    }

    /** @param list<string> $messages */
    public function withUserMessages(array $messages): self
    {
        return new self($this->label, $this->id, $this->toolContexts, $this->publicToolHints, $messages);
    }

    /** @return list<string> Последней идёт текущая реплика клиента. */
    public function userMessages(): array
    {
        return $this->userMessages;
    }

    public function known(): bool
    {
        return null !== $this->id;
    }
}
