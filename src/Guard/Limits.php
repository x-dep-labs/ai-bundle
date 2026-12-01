<?php

declare(strict_types=1);

namespace XDep\AiBundle\Guard;

use XDep\AiBundle\Gateway\Call;
use XDep\AiBundle\Skill\InvalidSkillSetting;

/**
 * Лимиты навыка: сколько может написать и потратить один человек.
 *
 * Ноль значит «без ограничения»; для окна истории — «модель видит всю переписку». У гостя свои числа: он себя не назвал, и его лимит обходится новой меткой,
 * поэтому всех гостей вместе дополнительно держит дневной предел в бюджете.
 */
final readonly class Limits
{
    /**
     * Подписи полей — для страницы настроек и для сообщений об ошибке.
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public const array TITLES = [
        'message_chars' => 'Длина сообщения, знаков',
        'dialog_turns' => 'Сообщений человека в одном диалоге',
        'history_messages' => 'Сообщений истории, которые видит модель',
        'person_turns_hour' => 'Клиент: сообщений в час',
        'person_turns_day' => 'Клиент: сообщений в день',
        'person_rub_day' => 'Клиент: рублей в день',
        'guest_turns_hour' => 'Гость: сообщений в час',
        'guest_turns_day' => 'Гость: сообщений в день',
        'guest_rub_day' => 'Гость: рублей в день',
        'person_rub_turn' => 'Клиент: рублей на один ход',
        'guest_rub_turn' => 'Гость: рублей на один ход',
    ];

    /** @internal */
    public const array MAX = [
        'message_chars' => 20000, 'dialog_turns' => 1000, 'history_messages' => 2000,
        'person_turns_hour' => 10000, 'person_turns_day' => 100000, 'person_rub_day' => 100000,
        'guest_turns_hour' => 10000, 'guest_turns_day' => 100000, 'guest_rub_day' => 100000,
        'person_rub_turn' => 1000, 'guest_rub_turn' => 1000,
    ];

    /** @internal служебный член модуля, проекту не нужен */
    public function __construct(
        /** Длина сообщения человека, знаков; ноль — без ограничения. */
        public int $messageChars = 2000,
        /** @internal служебный член модуля, проекту не нужен */
        public int $dialogTurns = 60,
        /** @internal служебный член модуля, проекту не нужен */
        public int $historyMessages = 20,
        /** @internal служебный член модуля, проекту не нужен */
        public int $personTurnsHour = 60,
        /** @internal служебный член модуля, проекту не нужен */
        public int $personTurnsDay = 200,
        /** @internal служебный член модуля, проекту не нужен */
        public float $personRubDay = 10.0,
        /** @internal служебный член модуля, проекту не нужен */
        public int $guestTurnsHour = 20,
        /** @internal служебный член модуля, проекту не нужен */
        public int $guestTurnsDay = 40,
        /** @internal служебный член модуля, проекту не нужен */
        public float $guestRubDay = 2.0,
        /**
         * Сколько один ход может занять вместе со всеми вызовами (классификатор, ответ, повтор). Считается по резерву — верхней оценке стоимости, а не по факту:
         * резерв одного ответа с длинной историей и сведениями около 0,5–0,6 ₽, при фактической стоимости в сотые доли копейки. Предел ловит разросшийся ход.
         *
         * @internal служебный член модуля, проекту не нужен
         */
        public float $personRubTurn = 2.0,
        /** @internal служебный член модуля, проекту не нужен */
        public float $guestRubTurn = 1.0,
    ) {
    }

    /**
     * @param array<string, mixed> $values         ключи как в {@see TITLES}; чего нет, берётся из $base
     * @param bool                 $rejectRounding отклонять значения формы, которые пришлось бы округлить
     *
     * @throws \InvalidArgumentException значение не число или вне границ; текст можно показать человеку
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public static function fromArray(array $values, ?self $base = null, bool $rejectRounding = false): self
    {
        $result = ($base ?? new self())->toArray();
        foreach (self::TITLES as $key => $title) {
            if (!\array_key_exists($key, $values) || null === $values[$key] || '' === $values[$key]) {
                continue;
            }
            $value = \is_string($values[$key]) ? str_replace(',', '.', trim($values[$key])) : $values[$key];
            if (!is_numeric($value) || !is_finite((float) $value) || $value < 0 || $value > self::MAX[$key]) {
                throw new InvalidSkillSetting('limit_'.$key, \sprintf('«%s» — число от 0 до %d.', $title, self::MAX[$key]));
            }
            $money = str_contains($key, '_rub_');
            $number = (float) $value;
            $rounded = $money ? round($number, 2) : floor($number);
            if ($rejectRounding && $number !== $rounded) {
                throw new InvalidSkillSetting('limit_'.$key, \sprintf('«%s». %s', $title, $money ? 'Введите сумму с точностью до копейки.' : 'Введите целое число.'));
            }
            $result[$key] = $money ? $rounded : (int) $rounded;
        }

        // Счётчики целые, суммы в рублях дробные: так их записывает цикл выше.
        return new self(
            messageChars: (int) $result['message_chars'],
            dialogTurns: (int) $result['dialog_turns'],
            historyMessages: (int) $result['history_messages'],
            personTurnsHour: (int) $result['person_turns_hour'],
            personTurnsDay: (int) $result['person_turns_day'],
            personRubDay: (float) $result['person_rub_day'],
            guestTurnsHour: (int) $result['guest_turns_hour'],
            guestTurnsDay: (int) $result['guest_turns_day'],
            guestRubDay: (float) $result['guest_rub_day'],
            personRubTurn: (float) $result['person_rub_turn'],
            guestRubTurn: (float) $result['guest_rub_turn'],
        );
    }

    /**
     * @return array{message_chars: int, dialog_turns: int, history_messages: int, person_turns_hour: int, person_turns_day: int, person_rub_day: float, guest_turns_hour: int, guest_turns_day: int, guest_rub_day: float, person_rub_turn: float, guest_rub_turn: float}
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function toArray(): array
    {
        return [
            'message_chars' => $this->messageChars,
            'dialog_turns' => $this->dialogTurns,
            'history_messages' => $this->historyMessages,
            'person_turns_hour' => $this->personTurnsHour,
            'person_turns_day' => $this->personTurnsDay,
            'person_rub_day' => $this->personRubDay,
            'guest_turns_hour' => $this->guestTurnsHour,
            'guest_turns_day' => $this->guestTurnsDay,
            'guest_rub_day' => $this->guestRubDay,
            'person_rub_turn' => $this->personRubTurn,
            'guest_rub_turn' => $this->guestRubTurn,
        ];
    }

    /** @internal служебный член модуля, проекту не нужен */
    public function turnsHour(string $caller): int
    {
        return Call::GUEST === $caller ? $this->guestTurnsHour : $this->personTurnsHour;
    }

    /** @internal служебный член модуля, проекту не нужен */
    public function turnsDay(string $caller): int
    {
        return Call::GUEST === $caller ? $this->guestTurnsDay : $this->personTurnsDay;
    }

    /** @internal служебный член модуля, проекту не нужен */
    public function microRubDay(string $caller): int
    {
        return (int) round((Call::GUEST === $caller ? $this->guestRubDay : $this->personRubDay) * 1_000_000);
    }

    /** @internal служебный член модуля, проекту не нужен */
    public function microRubTurn(string $caller): int
    {
        return (int) round((Call::GUEST === $caller ? $this->guestRubTurn : $this->personRubTurn) * 1_000_000);
    }

    /**
     * Что из переписки видят модель, поиск и классификатор: последние сообщения, окно начинается с реплики человека.
     * Проект отдаёт модулю всю историю диалога, а сколько из неё показывать, решает эта настройка навыка.
     *
     * @template T of array<string, mixed>
     *
     * @param list<T> $history от раннего сообщения к позднему
     *
     * @return list<T>
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function window(array $history): array
    {
        if ($this->historyMessages > 0 && \count($history) > $this->historyMessages) {
            $history = \array_slice($history, -$this->historyMessages);
        }
        // Ответ помощника без своего вопроса в начале окна модели ничего не говорит, а провайдер на такое может ответить ошибкой.
        while ([] !== $history && 'user' !== $history[0]['role']) {
            array_shift($history);
        }

        return $history;
    }
}
