<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tool;

use Psr\Log\LoggerInterface;
use XDep\AiBundle\Guard\Masker;
use XDep\AiBundle\Skill\Skill;
use XDep\AiBundle\State\AiSwitch;
use XDep\AiBundle\Turn\Subject;

/**
 * Инструменты проекта: что из них предложить модели и как собрать виджет для человека.
 *
 * Виджет собирается одним и тем же путём в ходе диалога, при повторном показе истории и после того,
 * как человек представился: каждый раз заново, для того собеседника, которого назвал проект.
 */
final class Toolbox
{
    /** Что сказать модели о вызове, когда ход уже в истории. Данных и их количества здесь нет намеренно. */
    private const array NOTES = [
        Shown::SHOWN => 'Показано человеку.',
        Shown::SIGN_IN => 'Не показано: человеку предложено представиться.',
        Shown::UNAVAILABLE => 'Показать не удалось.',
    ];

    /** @var array<string, array{tool: WidgetTool, meta: AsAiTool}>|null */
    private ?array $byName = null;

    /**
     * @param iterable<object> $tools сервисы с атрибутом {@see AsAiTool}
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function __construct(
        private readonly iterable $tools,
        private readonly AiSwitch $switch,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public static function scope(string $name): string
    {
        return 'tool:'.$name;
    }

    /** @internal служебный член модуля, проекту не нужен */
    public static function note(string $outcome): string
    {
        return self::NOTES[$outcome] ?? self::NOTES[Shown::SHOWN];
    }

    /** @internal служебный член модуля, проекту не нужен */
    public function has(string $name): bool
    {
        return isset($this->all()[$name]);
    }

    /**
     * Инструменты навыка для страницы настроек: все перечисленные в конфигурации, с положением выключателя.
     *
     * @return array<string, array{meta: AsAiTool|null, enabled: bool}> meta null — инструмент назван в конфигурации, но в проекте его нет
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function of(Skill $skill): array
    {
        $tools = [];
        foreach ($skill->tools as $name) {
            $tools[$name] = ['meta' => $this->all()[$name]['meta'] ?? null, 'enabled' => $this->switch->isEnabled(self::scope($name))];
        }

        return $tools;
    }

    /**
     * Инструменты, которые сейчас можно предложить модели от имени навыка.
     *
     * @param array<string, array{meta: AsAiTool|null, enabled: bool}>|null $tools состояние, уже полученное через of()
     *
     * @return array<string, AsAiTool>
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function offered(Skill $skill, ?array $tools = null): array
    {
        $offered = [];
        foreach ($tools ?? $this->of($skill) as $name => $tool) {
            // Инструмент, которого в проекте нет, останавливает сборку контейнера; сюда такой может попасть только в обход неё.
            if (null !== $tool['meta'] && $tool['enabled']) {
                $offered[$name] = $tool['meta'];
            }
        }

        return $offered;
    }

    /**
     * Описания инструментов в том виде, в каком их получает модель.
     *
     * @param array<string, AsAiTool> $offered
     *
     * @return list<array<string, mixed>>
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public static function definitions(array $offered, ?Subject $subject = null, bool $grounded = false): array
    {
        $definitions = [];
        foreach ($offered as $meta) {
            $description = $meta->description;
            if ($meta->guests && $meta->parameters->hasFields() && null !== $subject) {
                $hint = $subject->publicToolHint($meta->name);
                if ('' !== $hint) {
                    // Подсказку пишет проект, но форматные данные в ней до модели не доходят.
                    $description .= "\n".Masker::mask($hint);
                }
            }
            $definitions[] = ['type' => 'function', 'function' => [
                'name' => $meta->name,
                'description' => $description,
                'parameters' => $meta->parameters->definition($grounded && !$meta->guests),
            ]];
        }

        return $definitions;
    }

    /**
     * Представление карточки для потока, истории и явного выбора в интерфейсе.
     *
     * @return array<string, mixed>
     */
    public function payload(string $name, Widget $widget): array
    {
        $payload = ['tool' => $name, 'type' => $widget->type, 'data' => $widget->data, 'fallback' => $widget->fallback];
        if (null !== $widget->caption) {
            $payload['caption'] = $widget->caption;
        }
        if (null !== $widget->choices) {
            $payload['choices'] = $widget->choices;
        }
        if (null !== $this->selectable($name)) {
            $payload['keepPrevious'] = true;
        }

        return $payload;
    }

    /** Ключ состояния, под которым хост хранит рядом с ответом выбранные варианты личных карточек: имя инструмента → id. */
    public const string CHOICES_KEY = 'fact_choices';

    /**
     * Состояние виджетов, которое хост сохраняет рядом с ответом: выбор на публичной карте и выбранный вариант факта личной карточки.
     *
     * @return array<string, mixed>
     */
    public function selectionMetadata(Shown ...$shown): array
    {
        $metadata = [];
        foreach ($shown as $card) {
            $chosen = $card->widget->choices['chosen'] ?? null;
            if (\is_string($chosen) && Shown::SHOWN === $card->outcome()) {
                $metadata[self::CHOICES_KEY][$card->tool] = $chosen;
            }
            $tool = $this->selectable($card->tool);
            $selection = $card->widget->data['selection'] ?? null;
            if (null !== $tool && Shown::SHOWN === $card->outcome() && \is_array($selection)) {
                $metadata[$tool->selectionKey()] = $selection;
            }
        }

        return $metadata;
    }

    /**
     * Модель получает только подсказку публичного инструмента. Метаданные читаем один раз,
     * только если навык действительно предлагает виджет с сохранённым выбором.
     *
     * @param array<string, AsAiTool>                                 $offered
     * @param array<string, mixed>|(\Closure(): array<string, mixed>) $previous метаданные последнего содержательного ответа этого диалога
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function resumeSelections(Subject $subject, array $offered, array|\Closure $previous): Subject
    {
        foreach (array_keys($offered) as $name) {
            $tool = $this->selectable($name);
            if (null === $tool) {
                if ([] !== $offered[$name]->facts && !$offered[$name]->guests) {
                    // Выбранный в прежнем ответе заказ: проект продолжит по нему, если новая реплика ничего не называет.
                    if ($previous instanceof \Closure) {
                        $previous = $previous();
                    }
                    $earlier = $previous[self::CHOICES_KEY][$name] ?? null;
                    if (\is_string($earlier) && '' !== $earlier) {
                        $subject = $subject->withToolContext($name, ['earlier' => $earlier] + $subject->toolContext($name));
                    }
                }
                continue;
            }
            if ($previous instanceof \Closure) {
                $previous = $previous();
            }
            $selection = $previous[$tool->selectionKey()] ?? null;
            if (\is_array($selection)) {
                $subject = $subject->withToolContext($name, $selection);
                try {
                    $subject = $subject->withPublicToolHint($name, $tool->publicHint($selection));
                } catch (\Throwable $error) {
                    $this->logger?->warning('Не удалось восстановить подсказку инструмента «{tool}» ({class}).', ['tool' => $name, 'class' => $error::class]);
                }
            }
        }

        return $subject;
    }

    /**
     * Публичная карточка сохраняет свой выбор, личная карточка показывает свежие данные один раз в ленте.
     *
     * @param array<string, mixed>      $metadata  состояние виджетов из {@see selectionMetadata()}
     * @param array<string, mixed>|null $arguments сохранённые параметры вызова
     */
    public function replay(Skill $skill, string $name, Subject $subject, array $metadata, bool $alreadyShown, ?array $arguments = null): ?Widget
    {
        $entry = $this->all()[$name] ?? null;
        // У личной карточки из аргументов вызова сохраняется только ключ факта: по нему фраза собирается заново, по свежим данным.
        $arguments = null !== $entry && !$entry['meta']->guests && null !== $arguments && $entry['meta']->parameters->accepts($arguments) ? $arguments : null;
        $tool = $this->selectable($name);
        $choice = $metadata[self::CHOICES_KEY][$name] ?? null;
        if (null !== $tool) {
            $selection = $metadata[$tool->selectionKey()] ?? [];
            $subject = $subject->withToolContext($name, \is_array($selection) ? $selection : []);
        } elseif (\is_string($choice) && null !== $arguments) {
            // Выбор по словам реплики или по клику сохранён: без него после перезагрузки реплики уже нет, и вместо фразы были бы кнопки.
            $subject = $subject->withToolContext($name, ['choice' => $choice]);
        }
        if (null === $tool && $alreadyShown) {
            [$caption, $choices] = $this->earlierOverlay($skill, $name, $subject, $arguments);

            return new Widget('earlier', ['title' => $entry['meta']->title ?? ''], caption: $caption, choices: $choices);
        }

        return $this->show($skill, $name, $subject, $arguments);
    }

    /**
     * Фраза и выбор прежней карточки остаются в ленте, даже когда сама карточка уже показана ниже.
     *
     * @param array<string, mixed>|null $arguments
     *
     * @return array{0: string|null, 1: array{fact: string, prompt: string, items: list<array{id: string, label: string}>, chosen: string|null}|null}
     */
    private function earlierOverlay(Skill $skill, string $name, Subject $subject, ?array $arguments): array
    {
        $entry = $this->all()[$name] ?? null;
        if (null === $arguments || null === $entry || !$entry['tool'] instanceof PersonalCardTool || !$subject->known() || !\in_array($name, $skill->tools, true)
            || null !== $this->switch->refusalFor($skill->key) || !$this->switch->isEnabled(self::scope($name))) {
            return [null, null];
        }

        return $entry['tool']->overlay($subject, $arguments);
    }

    /**
     * Человек выбрал вариант над карточкой: проект собирает фразу по нему без обращения к модели.
     *
     * @param string $fact   ключ факта из виджета; проверяется по схеме инструмента
     * @param string $choice id варианта из виджета; неизвестный проект не принимает
     *
     * @return Widget|null null — инструмента или факта нет
     */
    public function choose(Skill $skill, string $name, Subject $subject, string $fact, string $choice): ?Widget
    {
        $entry = $this->all()[$name] ?? null;
        $arguments = [AsAiTool::FACT => $fact];
        if (null === $entry || !$entry['tool'] instanceof PersonalCardTool || AsAiTool::NO_FACT === $fact || !$entry['meta']->parameters->accepts($arguments)) {
            return null;
        }

        return $this->show($skill, $name, $subject->withToolContext($name, ['choice' => $choice]), $arguments);
    }

    private function selectable(string $name): ?SelectableWidgetTool
    {
        $entry = $this->all()[$name] ?? null;

        return null !== $entry && $entry['meta']->guests && $entry['tool'] instanceof SelectableWidgetTool
            ? $entry['tool'] : null;
    }

    /**
     * Собрать виджет для собеседника.
     *
     * @param array<string, mixed>|null $arguments      параметры вызова модели
     * @param array<string, mixed>|null $selectionInput поля формы публичного виджета с выбором
     *
     * @return Widget|null null — такого инструмента у навыка нет. Во всех остальных случаях человек что-то получает:
     *                     данные, форму «представьтесь» или сообщение, что данные сейчас недоступны
     */
    public function show(Skill $skill, string $name, Subject $subject, ?array $arguments = null, ?array $selectionInput = null): ?Widget
    {
        $entry = $this->all()[$name] ?? null;
        if (null === $entry || !\in_array($name, $skill->tools, true)) {
            return null;
        }
        $meta = $entry['meta'];
        if (null !== $arguments && !$meta->parameters->accepts($arguments)) {
            return null;
        }

        // Те же выключатели, что и у вызова модели: выключенный ИИ не показывает данные и при повторном чтении истории.
        if (null !== $this->switch->refusalFor($skill->key) || !$this->switch->isEnabled(self::scope($name))) {
            return new Widget(Widget::UNAVAILABLE, ['title' => $meta->title], 'Сейчас эти данные в чате недоступны.');
        }
        if (!$subject->known() && !$meta->guests) {
            return new Widget(Widget::SIGN_IN, ['tool' => $name, 'title' => $meta->title], 'Чтобы увидеть эти данные, представьтесь.');
        }

        try {
            $tool = $entry['tool'];
            if (null !== $selectionInput) {
                if (!$meta->guests || !$tool instanceof SelectableWidgetTool) {
                    return null;
                }
                $subject = $subject->withToolContext($name, $tool->select($selectionInput));
            }
            if (null !== $arguments && $tool instanceof ArgumentWidgetTool) {
                return $tool->call($subject, $arguments);
            }

            return $tool->show($subject);
        } catch (\Throwable $error) {
            if (null !== $selectionInput && $error instanceof \DomainException) {
                throw $error;
            }
            // Текст ошибки в журнал не идёт: в нём могут оказаться данные человека.
            $this->logger?->error('Инструмент «{tool}» не сработал: {class} в {file}:{line}.', [
                'tool' => $name, 'class' => $error::class, 'file' => $error->getFile(), 'line' => $error->getLine(),
            ]);

            return new Widget(Widget::UNAVAILABLE, ['title' => $meta->title], 'Не получилось показать эти данные. Попробуйте чуть позже.');
        }
    }

    /**
     * @return array<string, array{tool: WidgetTool, meta: AsAiTool}>
     */
    private function all(): array
    {
        if (null !== $this->byName) {
            return $this->byName;
        }
        $byName = [];
        foreach ($this->tools as $tool) {
            if ($tool instanceof PersonalCardTool) {
                $meta = $tool->metadata;
            } else {
                $attributes = (new \ReflectionClass($tool))->getAttributes(AsAiTool::class);
                if (!$tool instanceof WidgetTool || [] === $attributes) {
                    throw new \LogicException(\sprintf('Инструмент %s должен реализовать %s и иметь атрибут %s.', $tool::class, WidgetTool::class, AsAiTool::class));
                }
                $meta = $attributes[0]->newInstance();
            }
            if ($meta->parameters->hasFields() && !$tool instanceof ArgumentWidgetTool) {
                throw new \LogicException(\sprintf('Инструмент «%s» объявляет параметры, но не реализует %s.', $meta->name, ArgumentWidgetTool::class));
            }
            if (isset($byName[$meta->name])) {
                throw new \LogicException(\sprintf('Имя инструмента «%s» занято дважды: %s и %s.', $meta->name, $byName[$meta->name]['tool']::class, $tool::class));
            }
            $byName[$meta->name] = ['tool' => $tool, 'meta' => $meta];
        }

        return $this->byName = $byName;
    }
}
