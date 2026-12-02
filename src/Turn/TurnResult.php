<?php

declare(strict_types=1);

namespace XDep\AiBundle\Turn;

use XDep\AiBundle\Gateway\ChatResponse;
use XDep\AiBundle\Grounding\Evidence;
use XDep\AiBundle\Tool\Shown;

/**
 * Итог одного хода диалога.
 */
final readonly class TurnResult
{
    /** Человек получил ответ: текст модели, виджет или и то и другое. */
    public const string ANSWERED = 'answered';
    /** Отвечать не по чему, или человек попросил специалиста. В тексте то, что навык говорит при передаче. */
    public const string HANDOFF = 'handoff';
    /** Шлюз не стал вызывать модель: ИИ или навык выключен, нет ключа и так далее. В тексте шаблонный ответ навыка. */
    public const string REFUSED = 'refused';
    /** Модель не ответила, человек ничего не увидел. В тексте шаблонный ответ навыка. */
    public const string FAILED = 'failed';
    /** Ответ оборвался на середине. В тексте то, что человек успел увидеть; в историю диалога это не идёт. */
    public const string INTERRUPTED = 'interrupted';
    /** Отвечать пока нечего: человек ещё договаривает (после предложения оператора пишет по слову). Текста нет; сообщение остаётся в истории. */
    public const string WAITING = 'waiting';
    /** Ход остановлен слушателем. В тексте то, что успело прийти; в историю диалога это не идёт. */
    public const string CANCELLED = 'cancelled';

    /**
     * @param list<Evidence> $evidence сведения, которые получила модель, в том порядке и под теми номерами
     * @param list<Evidence> $sources  сведения, по которым составлен ответ
     */
    public function __construct(
        public string $turnId,
        public string $skill,
        public string $status,
        public string $text,
        public int $settingsVersion,
        /** Код причины, когда модель не ответила или ход ушёл специалисту. */
        public ?string $reason = null,
        /** Есть ли смысл человеку повторить вопрос прямо сейчас. */
        public bool $retryable = false,
        /** Ответ шлюза вместе с тем, что ушло модели. Модуль это не хранит. */
        public ?ChatResponse $response = null,
        public array $evidence = [],
        public array $sources = [],
        /** Через сколько миллисекунд от начала хода человек увидел первое слово или виджет; null — ответ потоком не шёл. */
        public ?int $firstTextMs = null,
        /**
         * Виджеты, которые ушли человеку, в порядке показа. У ответа с виджетом текст может быть пустым.
         *
         * @var list<Shown>
         */
        public array $shown = [],
        /**
         * Вердикт классификатора («off_topic», «attack» или «abuse»), если он исполнен, чем бы ни кончился ход: отказом, передачей
         * оператору или предложением оператора. Не зависит от статуса. Null — отказа классификатора не было.
         */
        public ?string $screened = null,
        /** Человеку предложили позвать оператора и ждут его ответа. Проект помечает такой ответ ключом `offer`. */
        public bool $offered = false,
        /** @var list<array{name: string, arguments: array<string, mixed>, field: string}> Публичный инструмент попросил уточнить поле. */
        public array $requestedInputs = [],
        /**
         * Метрики быстрого выбора, без текстов диалога и данных клиента.
         *
         * @var array{mode: string, used: bool, choice: string|null, confidence: float|null, ready: bool, reason: string}|null
         */
        public ?array $routing = null,
        /**
         * Чем был ответ: «sources» — по сведениям базы знаний; «talk» — реплика без сведений (приветствие, сочувствие, уточняющий вопрос); null — всё остальное
         * (уточнение поля инструмента, карточка, передача, отказ, заготовленная реплика). Проект кладёт строку в историю как ключ `answer` ответа помощника: по нему модуль
         * не ищет по реплике, на которую ответили не по сведениям, и замечает, что чат топчется на месте (`protection.repeated_talk`).
         */
        public ?string $answer = null,
        /**
         * Что стало с фото реплики, в порядке фото. Пусто — фото не было. Проект пишет это в историю: {@see History::user()}.
         *
         * @var list<\XDep\AiBundle\Image\SeenImage>
         */
        public array $images = [],
    ) {
    }

    /**
     * @param list<\XDep\AiBundle\Image\SeenImage> $images
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function withImages(array $images): self
    {
        return new self(
            $this->turnId, $this->skill, $this->status, $this->text, $this->settingsVersion, $this->reason, $this->retryable, $this->response,
            $this->evidence, $this->sources, $this->firstTextMs, $this->shown, $this->screened, $this->offered, $this->requestedInputs, $this->routing, $this->answer, $images,
        );
    }

    /** @param array{mode: string, used: bool, choice: string|null, confidence: float|null, ready: bool, reason: string} $routing */
    public function withRouting(array $routing): self
    {
        return new self(
            $this->turnId, $this->skill, $this->status, $this->text, $this->settingsVersion, $this->reason, $this->retryable, $this->response,
            $this->evidence, $this->sources, $this->firstTextMs, $this->shown, $this->screened, $this->offered, $this->requestedInputs, $routing, $this->answer, $this->images,
        );
    }

    /**
     * Тот же итог без данных виджетов и без тела запроса к провайдеру: остаются только имена инструментов, исходы и сведения об ответе.
     * В таком виде итог уходит подписчикам — данные человека и то, что ушло модели, им не нужны.
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function withoutWidgetData(): self
    {
        return new self(
            $this->turnId, $this->skill, $this->status, $this->text, $this->settingsVersion, $this->reason, $this->retryable, $this->response?->withoutPayload(),
            $this->evidence, $this->sources, $this->firstTextMs, array_map(static fn (Shown $shown): Shown => $shown->withoutData(), $this->shown),
            $this->screened, $this->offered, routing: $this->routing, answer: $this->answer, images: $this->images,
        );
    }

    public function answered(): bool
    {
        return self::ANSWERED === $this->status;
    }

    public function handedOff(): bool
    {
        return self::HANDOFF === $this->status;
    }

    /**
     * Вердикт классификатора («off_topic», «attack» или «abuse») или null, если отказа классификатора не было. Статус хода при этом любой:
     * отказ, передача оператору или предложение оператора.
     *
     * Такой ход стоит помнить: человек может сослаться на него дальше («я буду жаловаться»). В историю проект кладёт
     * ход с этим кодом в ключе `refusal` реплики человека; текст реплики модель не получит, только пометку модуля.
     */
    public function refusal(): ?string
    {
        return $this->screened;
    }
}
