<?php

declare(strict_types=1);

namespace XDep\AiBundle\Conversation;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;
use XDep\AiBundle\Image\Image;
use XDep\AiBundle\Skill\SkillRegistry;
use XDep\AiBundle\Skill\SkillSettingsStore;
use XDep\AiBundle\Tool\Toolbox;
use XDep\AiBundle\Turn\Subject;
use XDep\AiBundle\Turn\TurnListener;
use XDep\AiBundle\Turn\TurnResult;
use XDep\AiBundle\Turn\TurnRunner;

/**
 * Ход диалога вместе с хранением переписки: история читается из {@see ConversationStore}, ход идёт через
 * {@see TurnRunner}, реплика человека и ответ дописываются обратно. Хранилище выбирает проект
 * (настройка conversation_store); без него этого сервиса нет, а TurnRunner::run() принимает историю напрямую.
 *
 * Что попадает в историю для модели: реплики человека и ответы помощника всех ходов, кроме failed, interrupted
 * и cancelled — такие сообщения записываются для людей, но модели не показываются. При waiting ответа ещё нет,
 * записывается только реплика человека.
 *
 * Параллельные ходы одного диалога фасад не упорядочивает: если человек может отправить два сообщения сразу,
 * проект сам ставит их в очередь (например, блокировкой по id диалога).
 */
final class Conversation
{
    /** Сколько сообщений читать, если лимиты навыка не прочитались. */
    private const int DEFAULT_LOAD = 200;

    /** Ходы, после которых сообщения не идут в историю для модели. */
    private const array FORGOTTEN = [TurnResult::FAILED, TurnResult::INTERRUPTED, TurnResult::CANCELLED];

    /** @internal служебный член модуля, проекту не нужен */
    public function __construct(
        private readonly TurnRunner $runner,
        private readonly ConversationStore $store,
        private readonly SkillRegistry $skills,
        private readonly SkillSettingsStore $settings,
        private readonly ClockInterface $clock,
        private readonly ?Toolbox $toolbox = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Ответ на реплику человека с записью обеих реплик в хранилище.
     *
     * Хранилище не отдало историю — человек получает шаблонный ответ навыка, ход не идёт (status failed,
     * reason store_unavailable). Хранилище не приняло запись — ответ всё равно возвращается, Reply::$persisted = false.
     *
     * Фото ($images) модуль не хранит: в переписку пишутся только их вердикты (Message::images()). Байты хранит проект.
     *
     * @param list<Image> $images
     */
    public function reply(string $conversationId, string $skillKey, string $userText, ?Subject $subject = null, ?TurnListener $listener = null, ?string $requestedTool = null, array $images = []): Reply
    {
        try {
            $messages = $this->store->load($conversationId, $this->loadLimit($skillKey));
        } catch (\Throwable $error) {
            $this->failed('Хранилище переписки не отдало историю', $error);
            $result = new TurnResult(Uuid::v7()->toRfc4122(), $skillKey, TurnResult::FAILED, $this->skills->get($skillKey)->fallback, 0, 'store_unavailable', true);

            return new Reply($result, [], false);
        }

        $history = array_values(array_map(
            static fn (Message $m): array => $m->toHistory(),
            array_filter($messages, static fn (Message $m): bool => $m->inHistory()),
        ));
        $result = $this->runner->run($skillKey, $history, $userText, $subject, $listener, $requestedTool, static fn (): array => self::widgets($messages), $images);

        $now = $this->clock->now();
        $remembered = !\in_array($result->status, self::FORGOTTEN, true);
        $written = [Message::user($userText, $now, $result->refusal(), $remembered, $result->turnId, $result->images)];
        if (TurnResult::WAITING !== $result->status) {
            $widgets = null === $this->toolbox ? [] : $this->toolbox->selectionMetadata(...$result->shown);
            $written[] = Message::assistant($result, $now, $widgets, $remembered);
        }

        return new Reply($result, $written, $this->append($conversationId, $written));
    }

    /**
     * Реплика сотрудника в диалоге (оператор ответил вместо помощника). Модель увидит её в следующем ходе.
     *
     * @return bool записалось ли сообщение
     */
    public function staffSaid(string $conversationId, string $text, string $who = 'Сотрудник'): bool
    {
        return $this->append($conversationId, [Message::staff($text, $who, $this->clock->now())]);
    }

    /** @param list<Message> $messages */
    private function append(string $conversationId, array $messages): bool
    {
        try {
            $this->store->append($conversationId, ...$messages);

            return true;
        } catch (\Throwable $error) {
            $this->failed('Хранилище переписки не приняло сообщения', $error);

            return false;
        }
    }

    /**
     * Сколько сообщений нужно ходу: окно истории модели и счётчик реплик человека в диалоге (лимит dialog_turns).
     * Ноль в лимите — без ограничения, тогда читается весь диалог.
     */
    private function loadLimit(string $skillKey): ?int
    {
        try {
            $limits = $this->settings->current($this->skills->get($skillKey))->limits;
        } catch (\Throwable) {
            return self::DEFAULT_LOAD;
        }
        if (0 === $limits->historyMessages || 0 === $limits->dialogTurns) {
            return null;
        }

        // Между репликами человека — ответы, реплики сотрудников и несостоявшиеся ходы: запас вчетверо.
        return max($limits->historyMessages, $limits->dialogTurns * 4);
    }

    /**
     * Состояние виджетов для продолжения выбора: выбор на карте — из последнего ответа с виджетами, выбранные
     * варианты карточек — из всех прежних ответов (поздний перекрывает ранний).
     *
     * @param list<Message> $messages
     *
     * @return array<string, mixed>
     */
    private static function widgets(array $messages): array
    {
        $last = [];
        $choices = [];
        foreach ($messages as $message) {
            $widgets = $message->meta['widgets'] ?? null;
            if (Message::ASSISTANT !== $message->role || !\is_array($widgets) || [] === $widgets) {
                continue;
            }
            $last = $widgets;
            if (\is_array($widgets[Toolbox::CHOICES_KEY] ?? null)) {
                $choices = $widgets[Toolbox::CHOICES_KEY] + $choices;
            }
        }
        if ([] !== $choices) {
            $last[Toolbox::CHOICES_KEY] = $choices;
        }

        return $last;
    }

    private function failed(string $what, \Throwable $error): void
    {
        $this->logger?->error($what.': {class} в {file}:{line}.', [
            'class' => $error::class, 'file' => $error->getFile(), 'line' => $error->getLine(),
        ]);
    }
}
