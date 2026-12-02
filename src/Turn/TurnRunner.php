<?php

declare(strict_types=1);

namespace XDep\AiBundle\Turn;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;
use XDep\AiBundle\Gateway\Call;
use XDep\AiBundle\Gateway\CallListener;
use XDep\AiBundle\Gateway\CallRefused;
use XDep\AiBundle\Gateway\ChatRequest;
use XDep\AiBundle\Gateway\ChatResponse;
use XDep\AiBundle\Gateway\GatewayFailed;
use XDep\AiBundle\Gateway\LocalReplyPolicy;
use XDep\AiBundle\Gateway\ModelGatewayInterface;
use XDep\AiBundle\Grounding\AnswerRules;
use XDep\AiBundle\Grounding\Evidence;
use XDep\AiBundle\Grounding\GroundingProvider;
use XDep\AiBundle\Grounding\GroundingQuery;
use XDep\AiBundle\Guard\Classifier;
use XDep\AiBundle\Guard\HeldListener;
use XDep\AiBundle\Guard\Masker;
use XDep\AiBundle\Guard\Protection;
use XDep\AiBundle\Guard\Screening;
use XDep\AiBundle\Image\Image;
use XDep\AiBundle\Image\Inspection;
use XDep\AiBundle\Image\InspectionResult;
use XDep\AiBundle\Image\SeenImage;
use XDep\AiBundle\Journal\CallJournal;
use XDep\AiBundle\Skill\EffectiveSettings;
use XDep\AiBundle\Skill\Skill;
use XDep\AiBundle\Skill\SkillRegistry;
use XDep\AiBundle\Skill\SkillSettingsStore;
use XDep\AiBundle\Tool\AsAiTool;
use XDep\AiBundle\Tool\Shown;
use XDep\AiBundle\Tool\Toolbox;
use XDep\AiBundle\Tool\Widget;

/**
 * Один ход диалога от имени навыка: найти сведения, вызвать модель, вернуть ответ, передачу специалисту или шаблон.
 *
 * Историю диалога хранит вызывающий код и передаёт её сюда. Человек всегда что-то получает:
 * если модель вызвать нельзя или она не ответила, это шаблонный ответ навыка.
 *
 * Навык со сведениями (настройка grounding) отвечает только по найденному. В обычном ходе модель вызывается один раз:
 * поиск идёт до неё, а первая строка её ответа говорит, по каким сведениям ответ составлен.
 *
 * Навык с инструментами (настройка tools) показывает человеку его данные виджетами. Модель только выбирает
 * инструмент. Виджет уходит человеку. Для уточнения параметра публичного инструмента возможен один дополнительный вызов.
 */
final class TurnRunner
{
    public const string STAGE_THINKING = 'thinking';

    /** Сколько прежних сообщений человека отдаётся поиску вместе с новым. */
    private const int PREVIOUS_FOR_SEARCH = 2;

    /** @var array<string, GroundingProvider>|null */
    private ?array $byKey = null;

    /**
     * @param iterable<GroundingProvider> $providers
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function __construct(
        private readonly SkillRegistry $skills,
        private readonly SkillSettingsStore $settings,
        private readonly ModelGatewayInterface $gateway,
        private readonly iterable $providers = [],
        private readonly ?EventDispatcherInterface $events = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?Toolbox $toolbox = null,
        private readonly ?CallJournal $journal = null,
        private readonly ?ClockInterface $clock = null,
        private readonly ?Classifier $classifier = null,
        /** @var array<string, array{tool: string, arguments: array<string, mixed>, when: string, hint_as: ?string}> быстрые действия из настройки quick_actions */
        private readonly array $quickActions = [],
        private readonly ?Inspection $inspection = null,
    ) {
    }

    /**
     * @param list<array<string, mixed>>                              $history
     *                                                                                 прежние реплики в виде записей {@see History}: только роли user и assistant. У ответа с виджетами в «tools» —
     *                                                                                 имена инструментов и исходы, как их отдал {@see Shown}; текст такого ответа может быть пустым
     * @param array<string, mixed>|(\Closure(): array<string, mixed>) $previousWidgets метаданные последнего ответа с историей или открытого вручную виджета
     * @param string|null                                             $requestedTool   зарегистрированный инструмент, явно выбранный приложением для этой реплики
     * @param Subject|null                                            $subject         кто пишет. От него зависит, чьи данные покажут инструменты; null — человек себя не назвал
     * @param list<Image>                                             $images          фото, приложенные к реплике; навык должен принимать фото (настройка images)
     */
    public function run(string $skillKey, array $history, string $userText, ?Subject $subject = null, ?TurnListener $listener = null, ?string $requestedTool = null, array|\Closure $previousWidgets = [], array $images = []): TurnResult
    {
        $subject ??= Subject::guest();
        [$history, $userText] = self::masked($history, $userText);
        $result = $this->screened($skillKey, $history, $userText, $subject, new TimedListener($listener), $subject->known() ? Call::PERSON : Call::GUEST, $requestedTool, $previousWidgets, images: $images);

        // Человек уже получил ответ. Что бы ни случилось у подписчиков, ход от этого не меняется.
        try {
            $this->events?->dispatch(new TurnFinished($result->withoutWidgetData(), $userText, '' === $subject->label ? null : $subject->label));
        } catch (\Throwable $error) {
            $this->logger?->error('Подписчик на окончание хода упал: {class} в {file}:{line}.', [
                'class' => $error::class, 'file' => $error->getFile(), 'line' => $error->getLine(),
            ]);
        }

        return $result;
    }

    /**
     * Осмотр фото без хода диалога: например, чтобы заполнить форму по снимку. Чат-модель не вызывается,
     * переписки нет, подписчики о нём не узнают. Проверки те же, что у фото в ходе: число фото навыка, лимиты
     * расхода, документ или карта в кадре, решение {@see \XDep\AiBundle\Image\ImageInspector} проекта.
     *
     * Все фото приняты — статус answered с пустым текстом. Иначе — отказ или сбой с текстом для человека, как у хода.
     * Вердикты и наблюдения по каждому фото — в {@see TurnResult::$images}.
     *
     * @param list<Image> $images фото; навык должен принимать фото (настройка images)
     */
    public function inspect(string $skillKey, array $images, ?Subject $subject = null, ?TurnListener $listener = null): TurnResult
    {
        $subject ??= Subject::guest();
        $skill = $this->skills->get($skillKey);
        if (null === $skill->images || null === $this->inspection) {
            throw new \LogicException(\sprintf('Навык «%s» не принимает фото: задайте ему настройку images.', $skill->key));
        }
        if ([] === $images) {
            throw new \InvalidArgumentException('Для осмотра нужно хотя бы одно фото.');
        }
        $settings = $this->settings->current($skill);
        $turnId = Uuid::v7()->toRfc4122();
        $seen = SeenImage::unchecked($images);
        $label = '' === $subject->label ? null : $subject->label;
        $refused = $this->inspected($skill, $settings, $turnId, $images, $subject, $label, $subject->known() ? Call::PERSON : Call::GUEST, new TimedListener($listener), $seen);

        return ($refused ?? new TurnResult($turnId, $skill->key, TurnResult::ANSWERED, '', $settings->version, 'images_inspected'))->withImages($seen);
    }

    /**
     * Прогон реплики без человека: для эталонного набора. Идёт тем же путём, что настоящий ход, и стоит тех же денег,
     * но подписчики о нём не узнают, в отчёты он не попадает, а личные лимиты на него не действуют.
     *
     * Допуск пропускает такой ход только внутри {@see \XDep\AiBundle\Guard\Admission::withEvalBudget()} и только под меткой этого прогона:
     * из живого потока вызов отклоняется с причиной `eval_outside_run`.
     *
     * @param list<array<string, mixed>> $history         записи {@see History}, как у {@see run()}
     * @param array<string, mixed>       $previousWidgets
     * @param list<Image>                $images          фото, как у {@see run()}
     */
    public function rehearse(string $skillKey, array $history, string $userText, ?Subject $subject = null, array $previousWidgets = [], ?string $routingMode = null, array $images = []): TurnResult
    {
        [$history, $userText] = self::masked($history, $userText);

        return $this->screened($skillKey, $history, $userText, $subject ?? Subject::guest('eval'), new TimedListener(null), Call::EVAL, previousWidgets: $previousWidgets, routingMode: $routingMode, images: $images);
    }

    /**
     * Форматные данные прячутся здесь, один раз: дальше — к модели, в поиск, в журнал и подписчикам — идёт текст с метками.
     *
     * @param list<array<string, mixed>> $history
     *
     * @return array{list<array<string, mixed>>, string}
     */
    private static function masked(array $history, string $userText): array
    {
        foreach ($history as $i => $message) {
            // Только реплики человека: в ответах помощника — телефоны из базы знаний, их прятать нельзя.
            if ('user' === ($message['role'] ?? null) && \is_string($message['content'] ?? null)) {
                $history[$i]['content'] = Masker::mask($message['content']);
            }
        }

        return [$history, Masker::mask($userText)];
    }

    /**
     * Ход вместе с проверкой классификатором: чем бы ход ни кончился, проверка доводится до конца и её строка
     * журнала закрывается.
     *
     * @param list<array<string, mixed>>                              $history
     * @param array<string, mixed>|(\Closure(): array<string, mixed>) $previousWidgets
     * @param list<Image>                                             $images
     */
    private function screened(string $skillKey, array $history, string $userText, Subject $subject, TimedListener $listener, string $caller, ?string $requestedTool = null, array|\Closure $previousWidgets = [], ?string $routingMode = null, array $images = []): TurnResult
    {
        $routingMode ??= $this->skills->get($skillKey)->quickRouting;
        if (!\in_array($routingMode, ['off', 'shadow', 'active'], true)) {
            throw new \InvalidArgumentException('Неизвестный режим быстрого выбора.');
        }
        $screening = null;
        $routeRequested = false;
        $verdicts = [];
        try {
            $result = $this->turn($skillKey, $history, $userText, $subject, $listener, $caller, $screening, $requestedTool, $previousWidgets, $routingMode, $routeRequested, $images, $verdicts);
        } finally {
            $screening?->conclude();
        }
        if ([] !== $verdicts) {
            $result = $result->withImages($verdicts);
        }
        if (!$routeRequested) {
            return $result;
        }
        $report = $screening?->routeReport() ?? ['choice' => null, 'confidence' => null, 'ready' => false, 'reason' => 'unavailable'];

        return $result->withRouting([
            'mode' => $routingMode, 'used' => 'quick_action' === $result->reason,
        ] + $report);
    }

    /**
     * @param list<array<string, mixed>>                              $history
     * @param Screening|null                                          $screening       сюда кладётся проверка классификатором, если она началась
     * @param array<string, mixed>|(\Closure(): array<string, mixed>) $previousWidgets
     * @param list<Image>                                             $images
     * @param list<SeenImage>                                         $verdicts        сюда кладутся вердикты фото, чем бы ни кончился ход
     */
    private function turn(string $skillKey, array $history, string $userText, Subject $subject, TimedListener $listener, string $caller, ?Screening &$screening, ?string $requestedTool, array|\Closure $previousWidgets, string $routingMode, bool &$routeRequested, array $images, array &$verdicts): TurnResult
    {
        $skill = $this->skills->get($skillKey);
        if ([] !== $images) {
            if (null === $skill->images || null === $this->inspection) {
                throw new \LogicException(\sprintf('Навык «%s» не принимает фото: задайте ему настройку images или не давайте прикреплять фото.', $skill->key));
            }
            $verdicts = SeenImage::unchecked($images);
        }
        $settings = $this->settings->current($skill);
        $turnId = Uuid::v7()->toRfc4122();
        $grounded = [] !== $skill->grounding;
        $label = '' === $subject->label ? null : $subject->label;

        $history = array_values(array_filter(
            $history,
            static fn (array $m): bool => \in_array($m['role'] ?? null, ['user', 'assistant'], true) && \is_string($m['content'] ?? null),
        ));

        // Слишком длинное сообщение и слишком длинный диалог до модели не доходят: их цена растёт с каждым знаком.
        $limits = $settings->limits;
        $tooMuch = match (true) {
            $limits->messageChars > 0 && mb_strlen($userText) > $limits->messageChars => ['message_too_long', $skill->text('too_long', ['limit' => $limits->messageChars])],
            $limits->dialogTurns > 0 && \count(array_filter($history, static fn (array $m): bool => 'user' === $m['role'] && !Classifier::refused($m))) >= $limits->dialogTurns => ['dialog_too_long', $skill->text('dialog_full')],
            default => null,
        };
        if (null !== $tooMuch) {
            $this->journal?->refused(
                new ChatRequest($skill->key, $settings->model, [], $settings->maxTokens, $turnId, $settings->version, subject: $label, caller: $caller),
                1, $tooMuch[0],
            );

            return new TurnResult($turnId, $skill->key, TurnResult::REFUSED, $tooMuch[1], $settings->version, $tooMuch[0]);
        }

        $modelText = $userText;
        if ([] !== $images) {
            $inspected = $this->inspected($skill, $settings, $turnId, $images, $subject, $label, $caller, $listener, $verdicts);
            if (null !== $inspected) {
                return $inspected;
            }
            $modelText = self::withNotes($userText, $verdicts);
        }

        // Длину диалога считали по всей истории; дальше все, кто читает переписку, видят только окно из настроек навыка.
        $offer = Classifier::offer($history);
        if (null === $requestedTool && $skill->smallTalkCache && !$offer['open'] && [] === $images) {
            $local = $this->localReply($skill, $settings, $turnId, $history, $userText, $label, $caller, $listener);
            if (null !== $local) {
                return $local;
            }
        }
        $history = $limits->window($history);
        $offered = $this->toolbox?->offered($skill) ?? [];

        if ([] !== $previousWidgets && [] !== $offered) {
            $subject = $this->toolbox->resumeSelections($subject, $offered, $previousWidgets);
        }

        // Классификатор стартует первым и работает, пока идут поиск и чат-модель.
        // Доводим уже предложенное действие до конца, даже если после предложения настройки изменились.
        $offerOpen = $offer['open'];
        $routes = [];
        if ('off' !== $routingMode && null === $requestedTool && !$offerOpen && [] === $images) {
            // Из быстрого выбора принимаем только ключ готового действия. Инструмент и аргументы задаёт настройка проекта.
            foreach ($this->quickActions as $key => $action) {
                $meta = $offered[$action['tool']] ?? null;
                if (null !== $meta && $meta->parameters->accepts($action['arguments'])) {
                    $routes[] = $key;
                }
            }
        }
        $routeRequested = [] !== $routes;
        $hints = [];
        foreach ($routes as $key) {
            if (null !== $this->quickActions[$key]['hint_as']) {
                $hints[$this->quickActions[$key]['hint_as']] = $subject->publicToolHint($this->quickActions[$key]['tool']);
            }
        }
        // Фото без текста классификатор не смотрит: он читает только текст.
        $screening = [] !== $images && '' === $userText ? null : $this->classifier?->start($skill, $settings->version, $turnId, $history, $userText, $label, $caller,
            $offerOpen, $routes ?: null, $hints);
        if ($offerOpen && null !== $screening) {
            // Ответ на предложение оператора меняет ход целиком, поэтому его ждут до чат-модели (полсекунды на такое сообщение).
            $answer = $screening->offerAnswer();
            if ('yes' === $answer) {
                return new TurnResult($turnId, $skill->key, TurnResult::HANDOFF, $skill->handoff, $settings->version, 'operator_requested');
            }
            if ('wait' === $answer && $offer['waited'] < $settings->protection->waitMessages) {
                return new TurnResult($turnId, $skill->key, TurnResult::WAITING, '', $settings->version, 'operator_wait');
            }
        }
        // Единая точка решения: вердикт классификатора и настроенное действие превращаются в итог хода.
        $refusedByScreening = static function (?ChatResponse $response = null) use ($turnId, $skill, $settings, $offer, &$screening): TurnResult {
            $verdict = (string) $screening?->conclude();
            $action = $settings->protection->action($verdict);
            if (Protection::OPERATOR === $action) {
                return new TurnResult($turnId, $skill->key, TurnResult::HANDOFF, $skill->texts['operator_transfer'] ?? $skill->handoff, $settings->version, $verdict, response: $response, screened: $verdict);
            }
            // Предложение делается один раз за диалог: человек, отказавшийся от оператора, не получает его снова и снова.
            if (Protection::ASK === $action && !$offer['made']) {
                return new TurnResult($turnId, $skill->key, TurnResult::REFUSED, $skill->text('operator_offer'), $settings->version, 'operator_offer', response: $response, screened: $verdict, offered: true);
            }

            return new TurnResult($turnId, $skill->key, TurnResult::REFUSED, $skill->text($verdict), $settings->version, $verdict, response: $response, screened: $verdict);
        };

        // Явный выбор приложения: проверка допуска и решение классификатора предшествуют любому показу данных.
        if (null !== $requestedTool && isset($offered[$requestedTool])
            && $this->allowsLocalReply($settings, $turnId, $history, $userText, $label, $caller)) {
            if (true === $screening?->enforce) {
                $screening->conclude();
                if ($screening->refused()) {
                    return $refusedByScreening();
                }
            }
            if (!$listener->keepGoing()) {
                return new TurnResult($turnId, $skillKey, TurnResult::CANCELLED, '', $settings->version, 'cancelled', true);
            }
            $shown = $this->show($skill, [$requestedTool => null], $offered, $subject, $listener);
            if ([] !== $shown) {
                return new TurnResult($turnId, $skillKey, TurnResult::ANSWERED, '', $settings->version, 'requested_widget', firstTextMs: $listener->firstTextMs(), shown: $shown);
            }
        }

        $evidence = [];
        if ($grounded) {
            try {
                $evidence = $this->ground($skill, $history, $userText, $subject, $listener, $offered);
            } catch (\Throwable $error) {
                // Без сведений отвечать нельзя, а молчать тоже: вопрос уходит специалисту.
                $this->logger?->error('Поиск сведений для навыка «{skill}» не сработал: {class} в {file}:{line}.', [
                    'skill' => $skill->key, 'class' => $error::class, 'file' => $error->getFile(), 'line' => $error->getLine(),
                ]);

                return new TurnResult($turnId, $skill->key, TurnResult::HANDOFF, $skill->handoff, $settings->version, 'grounding_failed');
            }
        }

        $messages = [['role' => 'system', 'content' => $settings->prompt.($grounded ? "\n\n".AnswerRules::rules([] !== $offered) : '')]];
        array_push($messages, ...self::remembered($history, $offered));
        $messages[] = ['role' => 'user', 'content' => $grounded ? AnswerRules::message($evidence, $userText, [] !== $offered) : $modelText];
        $messages = self::joined($messages);

        $request = new ChatRequest(
            skill: $skill->key,
            model: $settings->model,
            messages: $messages,
            maxTokens: $settings->maxTokens,
            turnId: $turnId,
            settingsVersion: $settings->version,
            tools: Toolbox::definitions($offered, $subject, $grounded),
            subject: $label,
            // Решение по сведениям должно как можно реже меняться на одном и том же вопросе. Замер на модели:
            // при нулевом разбросе оно меняется от прогона к прогону реже, чем при разбросе поставщика.
            temperature: $grounded ? 0.0 : null,
            caller: $caller,
        );
        // Одна проверка готовности непосредственно перед отправкой запроса. Позднее решение уже только наблюдаем.
        $fast = [] === $routes ? null : $screening?->routeAtDispatch();
        if ('active' === $routingMode && null !== $fast && \in_array($fast, $routes, true)
            && $this->allowsLocalReply($settings, $turnId, $history, $userText, $label, $caller)) {
            if (!$listener->keepGoing()) {
                return new TurnResult($turnId, $skillKey, TurnResult::CANCELLED, '', $settings->version, 'cancelled', true);
            }
            $action = $this->quickActions[$fast];
            $shown = $this->show($skill, [$action['tool'] => $action['arguments']], $offered, $subject, $listener);
            if ([] !== $shown) {
                return new TurnResult($turnId, $skillKey, TurnResult::ANSWERED, '', $settings->version, 'quick_action',
                    firstTextMs: $listener->firstTextMs(), shown: $shown);
            }
        }
        $gate = $grounded ? new VerdictGate(\count($evidence), $listener, [] !== $offered) : null;

        // Подпись говорит, чем модель занята на самом деле: читает найденное или отвечает без него.
        $listener->stage(self::STAGE_THINKING, [] === $evidence ? 'Думаю над ответом' : 'Читаю найденное и готовлю ответ');

        $inner = $gate ?? self::forGateway($listener);
        // Придерживать ответ нужно, только когда отказ классификатора исполняется. В режиме наблюдения человек не ждёт.
        $hold = true === $screening?->enforce ? new HeldListener($screening, $inner) : null;

        try {
            $response = $this->gateway->complete($request, $hold ?? $inner);
        } catch (CallRefused $refused) {
            [$status, $text] = $this->refusal($refused, $skill, $subject);

            return new TurnResult($turnId, $skill->key, $status, $text, $settings->version, $refused->reason, evidence: $evidence);
        } catch (GatewayFailed $failed) {
            if (null !== $hold) {
                $screening->conclude();
                if ($screening->refused()) {
                    return $refusedByScreening();
                }
                $hold->release();
            }
            $gate?->finish();
            // Человек видел только то, что прошло шлюз служебной строки.
            $seen = null === $gate ? $failed->partialText : $gate->shown();
            if ('' !== $seen) {
                return new TurnResult(
                    $turnId, $skill->key, TurnResult::INTERRUPTED, $seen, $settings->version, $failed->kind, true,
                    evidence: $evidence, firstTextMs: $listener->firstTextMs(),
                );
            }

            return new TurnResult(
                $turnId, $skill->key, TurnResult::FAILED, $skill->fallback, $settings->version, $failed->kind, $failed->worthAnotherTry(), evidence: $evidence,
            );
        }

        if (null !== $hold) {
            $screening->conclude();
            if ($screening->refused()) {
                return $refusedByScreening($response);
            }
            $hold->release();
        }

        // Инструмент исполняется, только если ответ модели дошёл до конца: оборванный вызов мог прийти не целиком.
        $called = [];
        $publicAnswer = null;
        if (\in_array($response->finishReason, ['tool_calls', 'stop'], true)) {
            foreach ($response->toolCalls as $call) {
                $name = $call['name'];
                if (isset($called[$name]) || !isset($offered[$name])) {
                    continue;
                }
                $answer = null;
                $arguments = $offered[$name]->parameters->decode($call['arguments'], $grounded && !$offered[$name]->guests, $answer);
                if (null !== $arguments) {
                    $called[$name] = $arguments;
                    if (null === $publicAnswer && '' !== trim((string) $answer)) {
                        $publicAnswer = $answer;
                    }
                }
            }
        }

        // Некоторые модели возвращают или content, или tool_calls. Для составной просьбы
        // служебная строка из функции проходит ту же проверку ссылок. Второго вызова модели нет.
        if (null !== $gate && null !== $publicAnswer && '' === trim((string) $response->text)) {
            $gate->text($publicAnswer);
            $gate->finish();
            if (AnswerRules::HANDOFF !== $gate->verdict() && (AnswerRules::SOURCES !== $gate->verdict() || '' === $gate->body())) {
                $gate = new VerdictGate(0);
                $gate->text('HANDOFF: no_answer');
            }
        }
        $gate?->finish();
        $requestedInputs = [];
        $shown = $this->show($skill, $called, $offered, $subject, $listener, $requestedInputs, $history, $modelText);
        $previous = [] === $history ? [] : $history[array_key_last($history)];
        $direct = $gate?->clarification();
        $questionText = null;
        if ([] === $called && 'stop' === $response->finishReason && null !== $direct && isset($offered[$direct['name']])
            && $offered[$direct['name']]->guests && $offered[$direct['name']]->parameters->hasField($direct['field'])) {
            $questionText = $offered[$direct['name']]->questions[$direct['field']] ?? ($gate->talkIsHarmless() ? $gate->body() : null);
            if (null !== $questionText) {
                $requestedInputs[] = $direct + ['arguments' => []];
            }
        } elseif ([] !== $requestedInputs) {
            $first = $requestedInputs[0];
            $questionText = $offered[$first['name']]->questions[$first['field']] ?? null;
            if (null !== $questionText) {
                // За ход спрашиваем одно поле. История должна отражать только озвученный вопрос.
                $requestedInputs = [$first];
            }
        }
        if ([] !== $requestedInputs) {
            $card = self::cardAnswering($requestedInputs[0], $offered, $previous);
            if (null !== $card) {
                return $this->repeatCard($skill, $request, $response, $listener, $subject, $evidence, $shown, $offered, $card, $requestedInputs[0]);
            }
            $alreadyAsked = 'assistant' === ($previous['role'] ?? '') ? ($previous['clarifications'] ?? []) : [];
            foreach ($requestedInputs as $input) {
                if (($previous['manual_selection'] ?? null) === $input['name']) {
                    return $this->manualSelection($skill, $request, $response, $gate, $listener, $subject, $evidence, $shown, '');
                }
                if (\in_array(['name' => $input['name'], 'field' => $input['field']], $alreadyAsked, true)) {
                    return $this->manualSelection($skill, $request, $response, $gate, $listener, $subject, $evidence, $shown, $input['name']);
                }
            }

            return $this->clarifyToolInput($skill, $request, $response, $gate, $listener, $subject, $evidence, $shown, $requestedInputs, $questionText);
        }
        // Старые диалоги и обычные TALK могут не содержать имени поля.
        if ([] === $called && 'stop' === $response->finishReason && 'assistant' === ($previous['role'] ?? '') && $gate?->talkIsHarmless()
            && AnswerRules::TALK === $gate->verdict() && str_ends_with($gate->body(), '?')
            && mb_strtolower(trim($previous['content'])) === mb_strtolower($gate->body())) {
            $name = $previous['clarifications'][0]['name'] ?? '';

            return $this->manualSelection($skill, $request, $response, $gate, $listener, $subject, $evidence, $shown, $name);
        }
        if (null !== $gate) {
            // Чат топчется на месте: подряд идут пустые реплики без вопроса, а предложение оператора ещё не делалось. Ответ на предложение разбирает классификатор.
            $stuck = null !== $screening && $settings->protection->repeatedTalk > 0 && !$offer['made']
                ? static fn (): bool => self::trailingTalks($history) + 1 >= $settings->protection->repeatedTalk
                : null;

            return $this->judge($gate, $response, $skill, $settings, $turnId, $evidence, $listener, $shown, $stuck);
        }

        $text = trim((string) $response->text);
        if ($response->cancelled()) {
            return new TurnResult($turnId, $skill->key, TurnResult::CANCELLED, $text, $settings->version, 'cancelled', true, $response, firstTextMs: $listener->firstTextMs());
        }
        if ('' === $text && [] === $shown) {
            return new TurnResult($turnId, $skill->key, TurnResult::FAILED, $skill->fallback, $settings->version, 'empty_reply', true, $response);
        }

        return new TurnResult(
            $turnId, $skill->key, TurnResult::ANSWERED, $text, $settings->version, null, false, $response, firstTextMs: $listener->firstTextMs(), shown: $shown,
        );
    }

    /**
     * Сколько последних ответов помощника подряд были пустыми репликами (ключ истории `answer` = «talk»). Реплики человека между ними не считаются.
     *
     * @param list<array<string, mixed>> $history
     */
    private static function trailingTalks(array $history): int
    {
        $count = 0;
        foreach (array_reverse($history) as $message) {
            if ('assistant' !== ($message['role'] ?? null)) {
                continue;
            }
            if ('talk' !== ($message['answer'] ?? null)) {
                break;
            }
            ++$count;
        }

        return $count;
    }

    /** @param list<array<string, mixed>> $history */
    private function localReply(
        Skill $skill, EffectiveSettings $settings, string $turnId, array $history,
        string $text, ?string $label, string $caller, TimedListener $listener,
    ): ?TurnResult {
        $match = SmallTalkCache::match($text);
        if (null === $match || !SmallTalkCache::canReplyIn($history, $skill)) {
            return null;
        }

        if (!$this->allowsLocalReply($settings, $turnId, $settings->limits->window($history), $text, $label, $caller)) {
            return null;
        }

        if (!$listener->keepGoing()) {
            return new TurnResult($turnId, $skill->key, TurnResult::CANCELLED, '', $settings->version, 'cancelled', true);
        }
        $reply = SmallTalkCache::REPLIES[$match];
        $listener->text($reply);

        return new TurnResult($turnId, $skill->key, TurnResult::ANSWERED, $reply, $settings->version, $match, firstTextMs: $listener->firstTextMs());
    }

    /** @param list<array<string, mixed>> $history окно из настроек навыка */
    private function allowsLocalReply(EffectiveSettings $settings, string $turnId, array $history, string $text, ?string $label, string $caller): bool
    {
        if (!$this->gateway instanceof LocalReplyPolicy) {
            return false;
        }
        // Для проверки бюджета известны системный текст, история и реплика. Поиск и инструменты не запускаются.
        $messages = [['role' => 'system', 'content' => $settings->prompt]];
        array_push($messages, ...self::remembered($history, []));
        $messages[] = ['role' => 'user', 'content' => $text];
        $request = new ChatRequest($settings->skill, $settings->model, $messages, $settings->maxTokens, $turnId, $settings->version, subject: $label, caller: $caller);

        try {
            return $this->gateway->allowsLocalReply($request, $settings);
        } catch (\Throwable $error) {
            $this->logger?->warning('Не удалось проверить допуск локального ответа для «{skill}»: {class} в {file}:{line}.', [
                'skill' => $settings->skill, 'class' => $error::class, 'file' => $error->getFile(), 'line' => $error->getLine(),
            ]);

            return false;
        }
    }

    /**
     * Что получит человек, которому шлюз отказал.
     *
     * Лимит человека — его личное дело: ему говорят, когда писать снова. Известного клиента, исчерпавшего
     * дневной лимит, не оставляют без ответа: вопрос уходит специалисту. Остальные отказы — «ИИ сейчас не работает».
     *
     * @return array{string, string} исход хода и текст
     */
    private function refusal(CallRefused $refused, Skill $skill, Subject $subject): array
    {
        // Время без даты, пока оно сегодня: «после 14:05». Иначе с датой.
        $today = ($this->clock?->now() ?? new \DateTimeImmutable())->format('Y-m-d');
        $until = $refused->until;
        // Показываем первую целую минуту после окончания ограничения.
        if (\in_array($refused->reason, [CallRefused::LIMIT_HOUR, CallRefused::BLOCKED], true) && null !== $until && '00' !== $until->format('s')) {
            $until = $until->modify('+1 minute');
        }
        $time = null === $until ? '' : $until->format($until->format('Y-m-d') === $today ? 'H:i' : 'd.m H:i');

        return match ($refused->reason) {
            CallRefused::LIMIT_HOUR => [TurnResult::REFUSED, $skill->text('limit_hour', ['time' => $time])],
            CallRefused::BLOCKED => [TurnResult::REFUSED, $skill->text('blocked', ['time' => $time])],
            CallRefused::LIMIT_DAY, CallRefused::LIMIT_SPEND => $subject->known()
                ? [TurnResult::HANDOFF, $skill->text('limit_day_handoff')]
                : [TurnResult::REFUSED, $skill->text('limit_day')],
            default => [TurnResult::REFUSED, $skill->fallback],
        };
    }

    /**
     * Прежние реплики в том виде, в каком их получает модель.
     *
     * Ответ с виджетом записан как вызов инструмента и его исход — так модель сама видела бы свой вызов.
     * Данных в исходе нет: модуль пишет его сам, по одному из трёх готовых текстов.
     *
     * @param list<array<string, mixed>> $history
     * @param array<string, AsAiTool>    $offered
     *
     * @return list<array<string, mixed>>
     */
    private static function remembered(array $history, array $offered): array
    {
        $messages = [];
        foreach ($history as $index => $message) {
            $content = Classifier::refused($message) ? Classifier::NOTES[$message['refusal']] : (string) $message['content'];
            if ('user' === $message['role'] && \is_array($message['images'] ?? null) && [] !== $message['images']) {
                $content = self::imageNotes($content, $message['images']);
            }
            $tools = 'assistant' === $message['role'] && \is_array($message['tools'] ?? null) ? $message['tools'] : [];
            // Инструмент могли убрать или выключить: вызов того, чего модели сейчас не предлагают, провайдер не примет.
            foreach ($message['clarifications'] ?? [] as $input) {
                $meta = $offered[$input['name'] ?? ''] ?? null;
                if ('assistant' === $message['role'] && $meta?->guests && \is_string($input['field'] ?? null) && $meta->parameters->hasField($input['field'])) {
                    $content .= \sprintf("\n[Уже запрошено поле %s для %s. Учти ответ клиента или предложи ручной выбор.]", $input['field'], $meta->name);
                }
            }
            if (isset($message['manual_selection']) && ($offered[$message['manual_selection']]->guests ?? false)) {
                $content .= "\n[Открыт ручной выбор. Если он не помог, предложи поддержку.]";
            }
            $known = [];
            foreach ($tools as $tool) {
                $meta = \is_array($tool) && \is_string($tool['name'] ?? null) ? ($offered[$tool['name']] ?? null) : null;
                if (null === $meta) {
                    continue;
                }
                // Личные карточки содержат только исход показа. Публичные параметры проекта должны
                // соответствовать текущей схеме, в том числе у переписок, созданных до её изменения.
                $arguments = $meta->parameters->hasFields() ? ($tool['arguments'] ?? []) : [];
                if (!\is_array($arguments) || !$meta->parameters->accepts($arguments)) {
                    continue;
                }
                $tool['arguments'] = json_encode((object) $arguments, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
                $known[] = $tool;
            }

            if ([] === $known) {
                if ('' === $content && [] !== $tools) {
                    $content = 'Человеку показана карточка с его данными.';
                }
                if ('' !== $content) {
                    $messages[] = ['role' => $message['role'], 'content' => $content];
                }
                continue;
            }

            $calls = [];
            $outcomes = [];
            foreach ($known as $number => $tool) {
                $id = \sprintf('call_%d_%d', $index, $number);
                $calls[] = ['id' => $id, 'type' => 'function', 'function' => ['name' => $tool['name'], 'arguments' => $tool['arguments']]];
                $outcomes[] = ['role' => 'tool', 'tool_call_id' => $id, 'content' => Toolbox::note((string) ($tool['outcome'] ?? ''))];
            }
            $messages[] = ['role' => 'assistant', 'content' => '' === $content ? null : $content, 'tool_calls' => $calls];
            array_push($messages, ...$outcomes);
        }

        return self::joined($messages);
    }

    /**
     * Реплики человека, написанные подряд (после ожидания без ответа), идут одной репликой: не каждый провайдер принимает
     * две реплики одной роли подряд.
     *
     * @param list<array<string, mixed>> $messages
     *
     * @return list<array<string, mixed>>
     */
    private static function joined(array $messages): array
    {
        $result = [];
        foreach ($messages as $message) {
            $last = \count($result) - 1;
            if ($last >= 0 && 'user' === $message['role'] && 'user' === $result[$last]['role']) {
                $result[$last]['content'] .= "\n".$message['content'];
                continue;
            }
            $result[] = $message;
        }

        return $result;
    }

    /**
     * Исполнить вызванные инструменты: виджеты уходят человеку, модели не возвращается ничего.
     *
     * @param array<string, array<string, mixed>|null>                                  $called
     * @param array<string, AsAiTool>                                                   $offered
     * @param list<array{name: string, arguments: array<string, mixed>, field: string}> $requestedInputs сюда добавляются поля, которые надо уточнить
     * @param list<array<string, mixed>>                                                $history
     *
     * @param-out list<array{name: string, arguments: array<string, mixed>, field: string}> $requestedInputs
     *
     * @return list<Shown>
     */
    private function show(
        Skill $skill, array $called, array $offered, Subject $subject, TurnListener $listener,
        array &$requestedInputs = [], array $history = [], string $current = '',
    ): array {
        $shown = [];
        $publicContext = null;
        $previous = [] === $history ? [] : $history[array_key_last($history)];
        foreach ($called as $name => $arguments) {
            $listener->stage('tool:'.$name, $offered[$name]->stage);
            $viewer = $subject;
            if (null !== $arguments && $offered[$name]->guests && $offered[$name]->parameters->hasFields()) {
                // Те же маскированные реплики и окно, по которым модель выбрала аргументы. Тексты
                // помощника, результаты поиска и отвергнутые реплики не подтверждают выбор клиента.
                $publicContext ??= $subject->withUserMessages([...array_column(array_filter(
                    $history, static fn (array $m): bool => 'user' === $m['role'] && !Classifier::refused($m),
                ), 'content'), $current]);
                $viewer = $publicContext;
                foreach ($previous['tools'] ?? [] as $tool) {
                    if ($name === ($tool['name'] ?? '') && ($tool['arguments'] ?? null) == $arguments) {
                        $viewer = $viewer->withToolContext($name, ['sameRequest' => true] + $viewer->toolContext($name));
                        break;
                    }
                }
            }
            if (null !== $arguments && !$offered[$name]->guests && [] !== $offered[$name]->facts && '' !== $current) {
                // Проект решает по словам этой реплики, о каком заказе речь; реплика маскирована, как и всё, что видит модель.
                $viewer = $subject->withUserMessages([$current]);
            }
            $widget = $this->toolbox?->show($skill, $name, $viewer, $arguments);
            if (null === $widget) {
                continue;
            }
            if (Widget::NEEDS_INPUT === $widget->type) {
                $field = $widget->data['field'] ?? null;
                if (null !== $arguments && $offered[$name]->guests && \is_string($field) && $offered[$name]->parameters->hasField($field)) {
                    $requestedInputs[] = ['name' => $name, 'arguments' => $arguments, 'field' => $field];
                    continue;
                }
                $widget = new Widget(Widget::UNAVAILABLE, ['title' => $offered[$name]->title], 'Инструмент сейчас недоступен.');
            }
            $listener->widget($name, $widget);
            $shown[] = new Shown($name, $widget, Widget::UNAVAILABLE === $widget->type ? [] : ($arguments ?? []));
        }

        return $shown;
    }

    /**
     * @param list<array<string, mixed>> $history
     * @param array<string, AsAiTool>    $offered
     *
     * @return list<Evidence>
     */
    private function ground(Skill $skill, array $history, string $userText, Subject $subject, TurnListener $listener, array $offered): array
    {
        // Если проект сообщает, чем был каждый ответ (ключ `answer`), по прежней реплике ищут только тогда, когда на неё ответили по сведениям:
        // грубая реплика вроде «ваш сервис ужасен» не подмешивает в поиск статью, найденную к вопросу до него. Без ключа прежнее поведение.
        $knowsAnswers = [] !== array_filter($history, static fn (array $m): bool => 'assistant' === ($m['role'] ?? null) && \array_key_exists('answer', $m));
        $previous = [];
        foreach (array_reverse(array_keys($history)) as $index) {
            $message = $history[$index];
            if ('user' !== $message['role'] || Classifier::refused($message) || \count($previous) >= self::PREVIOUS_FOR_SEARCH) {
                continue;
            }
            $reply = $history[$index + 1] ?? null;
            if ($knowsAnswers && 'sources' !== ($reply['answer'] ?? null)) {
                continue;
            }
            $previous[] = Masker::strip($message['content']);
        }
        // Поиску метки не нужны: «[телефон]» нашёл бы записи о телефонах из базы знаний.
        $toolSources = [];
        foreach ($offered as $tool) {
            if (null !== $tool->knowledgeSource) {
                $toolSources[] = $tool->knowledgeSource;
            }
        }
        $query = new GroundingQuery($skill->key, Masker::strip($userText), $previous, '' === $subject->label ? null : $subject->label, $toolSources);

        $this->byKey ??= (function (): array {
            $byKey = [];
            foreach ($this->providers as $provider) {
                $byKey[$provider->key()] = $provider;
            }

            return $byKey;
        })();

        $evidence = [];
        foreach ($skill->grounding as $key) {
            $provider = $this->byKey[$key] ?? throw new \LogicException(\sprintf('Поставщик сведений «%s» не подключён.', $key));
            $listener->stage('grounding:'.$key, $provider->stage());
            array_push($evidence, ...$provider->find($query));
        }

        return $evidence;
    }

    /**
     * Что получит человек по служебной строке ответа и результатам инструментов.
     *
     * @param list<Evidence> $evidence
     * @param list<Shown>    $shown
     */
    private function judge(
        VerdictGate $gate, ChatResponse $response, Skill $skill, EffectiveSettings $settings, string $turnId, array $evidence, TimedListener $listener, array $shown,
        ?\Closure $stuck = null,
    ): TurnResult {
        $make = static function (string $status, string $text, ?string $reason = null, bool $retryable = false, array $sources = [], array $shown = [], ?string $answer = null) use ($turnId, $skill, $settings, $response, $evidence, $listener): TurnResult {
            // Сведения и виджеты приходят списками (array_map по номерам и show()); PHPDoc у замыкания анализатор не читает.
            \assert(array_is_list($sources) && array_is_list($shown));

            return new TurnResult(
                $turnId, $skill->key, $status, $text, $settings->version, $reason, $retryable, $response, $evidence, $sources, $listener->firstTextMs(), $shown, answer: $answer,
            );
        };

        if ($response->cancelled() && !$gate->stoppedByGate()) {
            return $make(TurnResult::CANCELLED, $gate->shown(), 'cancelled', true);
        }

        // Модель вызвала инструмент: виджет идёт человеку, а из текста — только то, что прошло проверку служебной
        // строки: ответ по сведениям или безобидная реплика. Передача специалисту вызов не отменяет: человек видит
        // свои данные, а вопрос всё равно уходит специалисту — в нём могло быть то, чего карточка не покажет.
        if ([] !== $shown) {
            foreach ($shown as $card) {
                if ($card->widget->suggestHandoff) {
                    return $make(TurnResult::HANDOFF, trim($gate->shown()."\n\n".$skill->handoff), 'search_alternatives_exhausted',
                        sources: array_map(static fn (int $n): Evidence => $evidence[$n - 1], $gate->numbers()), shown: $shown);
                }
            }
            $text = '';
            $sources = [];
            if (AnswerRules::SOURCES === $gate->verdict()) {
                $text = $gate->body();
                $sources = array_map(static fn (int $number): Evidence => $evidence[$number - 1], $gate->numbers());
            } elseif (AnswerRules::TALK === $gate->verdict() && $gate->talkIsHarmless()) {
                $text = $gate->body();
                $listener->text($text);
            }
            if (AnswerRules::HANDOFF === $gate->verdict()) {
                return $make(TurnResult::HANDOFF, $skill->handoff, $gate->reason(), shown: $shown);
            }

            return $make(TurnResult::ANSWERED, $text, sources: '' === $text ? [] : $sources, shown: $shown, answer: [] !== $sources && '' !== $text ? 'sources' : null);
        }

        switch ($gate->verdict()) {
            case AnswerRules::SOURCES:
                if ('' === $gate->body()) {
                    return $make(TurnResult::FAILED, $skill->fallback, 'empty_reply', true);
                }

                return $make(
                    TurnResult::ANSWERED, $gate->body(),
                    sources: array_map(static fn (int $number): Evidence => $evidence[$number - 1], $gate->numbers()),
                    answer: 'sources',
                );

            case AnswerRules::TALK:
                if (!$gate->talkIsHarmless()) {
                    // Под видом реплики без сведений пришёл ответ по существу — показывать его нельзя.
                    return $make(TurnResult::HANDOFF, $skill->handoff, 'ungrounded');
                }
                // Реплика без сведений, инструмента и уточнения поля — не ответ по делу. Несколько таких подряд — чат топчется на месте.
                if (null !== $stuck && $stuck()) {
                    // Текст ещё не ушёл человеку: предложение оператора занимает его место.
                    return new TurnResult($turnId, $skill->key, TurnResult::REFUSED, $skill->text('operator_offer'), $settings->version, 'repeated_talk', response: $response, evidence: $evidence, firstTextMs: $listener->firstTextMs(), offered: true);
                }
                $listener->text($gate->body());

                return $make(TurnResult::ANSWERED, $gate->body(), answer: 'talk');

            case AnswerRules::HANDOFF:
                return $make(TurnResult::HANDOFF, $skill->handoff, $gate->reason());

            default:
                if ('' === trim((string) $response->text)) {
                    return $make(TurnResult::FAILED, $skill->fallback, 'empty_reply', true);
                }

                return $make(TurnResult::HANDOFF, $skill->handoff, 'bad_verdict');
        }
    }

    /**
     * Личная карточка предыдущего хода, которая уже отвечает на уточнение: например, заказы с пунктом выдачи
     * на вопрос о городе пункта. Модель её содержимого не видит, связь объявляет проект.
     *
     * @param array{name: string, field: string} $input
     * @param array<string, AsAiTool>            $offered
     * @param array<string, mixed>               $previous последняя запись истории; пусто — истории нет
     */
    private static function cardAnswering(array $input, array $offered, array $previous): ?string
    {
        if ('assistant' !== ($previous['role'] ?? '')) {
            return null;
        }
        foreach ($previous['tools'] ?? [] as $tool) {
            $name = $tool['name'] ?? '';
            $answer = $offered[$name]->answers[$input['name'].'.'.$input['field']] ?? null;
            // Один повтор: если клиент после него снова не назвал значение, поле уточняется обычным вопросом.
            if (Shown::SHOWN === ($tool['outcome'] ?? null) && null !== $answer && $answer !== ($previous['content'] ?? null)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @param list<Evidence>                     $evidence
     * @param list<Shown>                        $shown
     * @param array<string, AsAiTool>            $offered
     * @param array{name: string, field: string} $input
     */
    private function repeatCard(
        Skill $skill, ChatRequest $request, ChatResponse $response, TimedListener $listener, Subject $subject,
        array $evidence, array $shown, array $offered, string $card, array $input,
    ): TurnResult {
        if (!$listener->keepGoing()) {
            return new TurnResult($request->turnId, $skill->key, TurnResult::CANCELLED, '', $request->settingsVersion,
                'cancelled', true, $response, $evidence, firstTextMs: $listener->firstTextMs(), shown: $shown);
        }
        $shown = [...$shown, ...$this->show($skill, [$card => []], $offered, $subject, $listener)];
        $text = $offered[$card]->answers[$input['name'].'.'.$input['field']];
        $listener->text($text);

        return new TurnResult($request->turnId, $skill->key, TurnResult::ANSWERED, $text, $request->settingsVersion,
            'card_answers_input', response: $response, evidence: $evidence, firstTextMs: $listener->firstTextMs(), shown: $shown);
    }

    /**
     * Предыдущий вопрос уже прозвучал. Человеку открывается обычный ручной выбор инструмента.
     *
     * @param list<Evidence> $evidence
     * @param list<Shown>    $shown
     */
    private function manualSelection(
        Skill $skill, ChatRequest $request, ChatResponse $response, ?VerdictGate $gate, TimedListener $listener,
        Subject $subject, array $evidence, array $shown, string $name,
    ): TurnResult {
        $text = $gate?->shown() ?? '';
        $sources = array_map(static fn (int $n): Evidence => $evidence[$n - 1], $gate?->numbers() ?? []);
        if (!$listener->keepGoing()) {
            return new TurnResult($request->turnId, $skill->key, TurnResult::CANCELLED, $text, $request->settingsVersion,
                'cancelled', true, $response, $evidence, $sources, $listener->firstTextMs(), $shown);
        }
        $widget = null;
        if ('' !== $name && ($this->toolbox?->offered($skill)[$name]->guests ?? false)) {
            $widget = $this->toolbox->show($skill, $name, $subject->withToolContext($name, []));
        }
        if (null === $widget || Widget::UNAVAILABLE === $widget->type) {
            return new TurnResult($request->turnId, $skill->key, TurnResult::HANDOFF, $skill->handoff,
                $request->settingsVersion, 'clarification_alternative', response: $response, evidence: $evidence, sources: $sources, shown: $shown);
        }
        $listener->widget($name, $widget);
        $shown[] = new Shown($name, $widget);

        return new TurnResult($request->turnId, $skill->key, TurnResult::ANSWERED, $text, $request->settingsVersion,
            'manual_selection', response: $response, evidence: $evidence, sources: $sources, firstTextMs: $listener->firstTextMs(), shown: $shown);
    }

    /**
     * Один дополнительный вызов допускается только для уточнения публичных параметров. Данные собранных
     * виджетов в запрос не попадают. Шлюз повторно проверяет бюджет и записывает расход по тому же номеру хода.
     *
     * @param list<Evidence>                                                            $evidence
     * @param list<Shown>                                                               $shown
     * @param list<array{name: string, arguments: array<string, mixed>, field: string}> $requestedInputs
     */
    private function clarifyToolInput(
        Skill $skill, ChatRequest $request, ChatResponse $first, ?VerdictGate $firstGate, TimedListener $listener,
        Subject $subject, array $evidence, array $shown, array $requestedInputs, ?string $questionText,
    ): TurnResult {
        $prefix = $firstGate?->shown() ?? trim((string) $first->text);
        $sources = array_map(static fn (int $n): Evidence => $evidence[$n - 1], $firstGate?->numbers() ?? []);
        $finish = static fn (string $status, string $text, string $reason, bool $retry = false): TurnResult => new TurnResult(
            $request->turnId, $skill->key, $status, $text, $request->settingsVersion, $reason, $retry,
            $first, $evidence, $sources, $listener->firstTextMs(), $shown, requestedInputs: $requestedInputs,
        );
        if (!$listener->keepGoing()) {
            return $finish(TurnResult::CANCELLED, $prefix, 'cancelled', true);
        }
        if (null !== $questionText) {
            $addition = ('' === $prefix ? '' : "\n\n").$questionText;
            $listener->text($addition);

            return $finish(TurnResult::ANSWERED, $prefix.$addition, 'tool_clarification');
        }

        $messages = $request->messages;
        $messages[0]['content'] .= "\nПубличный инструмент может сообщить, что поле отсутствует или не распознано. Тогда задай клиенту один короткий уточняющий вопрос по этому полю. Проверь реплику человека: если он уже явно назвал это поле, сообщи, что для указанного значения нет подтверждённого результата, и предложи проверить другое значение. Если он назвал только другое поле, спроси недостающее. Ответь в формате TALK на первой строке и вопрос на второй. Без догадок и вызовов инструментов.";
        $calls = [];
        $feedback = [];
        foreach ($requestedInputs as $i => $input) {
            $id = 'call_clarify_'.$i;
            $calls[] = ['id' => $id, 'type' => 'function', 'function' => [
                'name' => $input['name'], 'arguments' => json_encode((object) $input['arguments'], \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR),
            ]];
            $feedback[] = ['role' => 'tool', 'tool_call_id' => $id, 'content' => 'Поле '.$input['field'].' отсутствует или не найдено в справочнике. Уточни у клиента.'];
        }
        $messages[] = ['role' => 'assistant', 'content' => null, 'tool_calls' => $calls];
        array_push($messages, ...$feedback);
        $followup = new ChatRequest(
            $request->skill, $request->model, $messages, min(120, $request->maxTokens), $request->turnId, $request->settingsVersion,
            tools: $request->tools, subject: $request->subject, temperature: $request->temperature, caller: $request->caller, textOnly: true,
        );
        $listener->stage(self::STAGE_THINKING, 'Уточняю запрос');
        $question = new VerdictGate(0, $listener);
        try {
            $reply = $this->gateway->complete($followup, $question);
        } catch (CallRefused $refused) {
            [$status, $text] = $this->refusal($refused, $skill, $subject);

            return $finish($status, $text, $refused->reason);
        } catch (GatewayFailed $failed) {
            return $finish(TurnResult::FAILED, $skill->fallback, $failed->kind, $failed->worthAnotherTry());
        }
        $question->finish();
        if ($reply->cancelled() && !$question->stoppedByGate()) {
            return $finish(TurnResult::CANCELLED, $prefix, 'cancelled', true);
        }
        if ('stop' !== $reply->finishReason || AnswerRules::TALK !== $question->verdict() || !$question->talkIsHarmless() || [] !== $reply->toolCalls) {
            return $finish(TurnResult::HANDOFF, $skill->handoff, 'bad_clarification');
        }
        $addition = ('' === $prefix ? '' : "\n\n").$question->body();
        $listener->text($addition);

        return $finish(TurnResult::ANSWERED, $prefix.$addition, 'tool_clarification');
    }

    /**
     * Осмотр фото и его итог для человека. null — все фото приняты, ход идёт дальше.
     *
     * @param list<Image>     $images
     * @param list<SeenImage> $seen
     */
    private function inspected(Skill $skill, EffectiveSettings $settings, string $turnId, array $images, Subject $subject, ?string $label, string $caller, TimedListener $listener, array &$seen): ?TurnResult
    {
        \assert(null !== $skill->images && null !== $this->inspection);
        $limit = $skill->images['max_per_message'];
        if (\count($images) > $limit) {
            $this->journal?->refused(
                new ChatRequest($skill->key, $settings->model, [], $settings->maxTokens, $turnId, $settings->version, subject: $label, caller: $caller),
                1, 'too_many_images',
            );

            return new TurnResult($turnId, $skill->key, TurnResult::REFUSED, $skill->text('too_many_images', ['limit' => $limit]), $settings->version, 'too_many_images');
        }

        $r = $this->inspection->inspect($skill, $settings, $turnId, $images, $label, $caller, $listener);
        $seen = $r->seen;

        return match ($r->outcome) {
            InspectionResult::OK => null,
            InspectionResult::BLOCKED => CallRefused::LIMIT_TURN === $r->refused?->reason
                ? new TurnResult($turnId, $skill->key, TurnResult::REFUSED, $skill->text('images_budget'), $settings->version, 'images_budget')
                : (function () use ($r, $skill, $subject, $turnId, $settings): TurnResult {
                    \assert(null !== $r->refused);
                    [$status, $text] = $this->refusal($r->refused, $skill, $subject);

                    return new TurnResult($turnId, $skill->key, $status, $text, $settings->version, $r->refused->reason);
                })(),
            InspectionResult::CANCELLED => new TurnResult($turnId, $skill->key, TurnResult::CANCELLED, '', $settings->version, 'cancelled', true),
            InspectionResult::REFUSED => new TurnResult($turnId, $skill->key, TurnResult::REFUSED, $r->text, $settings->version, $r->reason, response: $r->response),
            default => new TurnResult($turnId, $skill->key, TurnResult::FAILED, $skill->fallback, $settings->version, $r->reason, true, $r->response),
        };
    }

    /**
     * Реплика для чат-модели: текст человека и пометки проекта к принятым фото. Самих фото чат-модель не получает.
     *
     * @param list<SeenImage> $seen
     */
    private static function withNotes(string $text, array $seen): string
    {
        $lines = ['' === trim($text) ? '[Человек прислал фото без текста.]' : $text];
        foreach ($seen as $i => $image) {
            $lines[] = \sprintf('[Фото %d: %s]', $i + 1, (string) $image->note);
        }

        return implode("\n", $lines);
    }

    /**
     * Реплика из истории с пометками её фото.
     *
     * @param array<mixed> $images записи {@see SeenImage::toArray()}
     */
    private static function imageNotes(string $content, array $images): string
    {
        $lines = '' === trim($content) ? [] : [$content];
        $number = 0;
        foreach ($images as $data) {
            ++$number;
            $image = SeenImage::fromArray($data);
            if (null === $image) {
                continue;
            }
            $lines[] = match ($image->verdict) {
                SeenImage::ACCEPTED => \sprintf('[Фото %d: %s]', $number, (string) $image->note),
                SeenImage::REJECTED, SeenImage::SENSITIVE => \sprintf('[Фото %d не подошло.]', $number),
                default => \sprintf('[Фото %d не использовано.]', $number),
            };
        }

        return implode("\n", $lines);
    }

    private static function forGateway(TurnListener $listener): CallListener
    {
        return new class($listener) implements CallListener {
            public function __construct(private readonly TurnListener $listener)
            {
            }

            public function text(string $chunk): void
            {
                $this->listener->text($chunk);
            }

            public function keepGoing(): bool
            {
                return $this->listener->keepGoing();
            }
        };
    }
}
