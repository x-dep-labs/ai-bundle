<?php

declare(strict_types=1);

namespace XDep\AiBundle\Skill;

use XDep\AiBundle\Guard\Limits;
use XDep\AiBundle\Guard\Protection;

/**
 * Навык — зарегистрированный потребитель шлюза: консультант, помощник оператора и так далее.
 *
 * Здесь значения из конфигурации. Они действуют, пока в настройках не сохранена своя версия.
 */
final readonly class Skill
{
    public const string HANDOFF_TEXT = 'Передаю ваш вопрос специалисту. Он ответит здесь же, в чате.';

    /**
     * Что навык говорит, когда отказывает сам, без модели. В каждом тексте сказано, что человеку делать дальше.
     * «{time}» заменяется временем, после которого можно писать снова, «{limit}» — допустимой длиной сообщения.
     */
    public const array TEXTS = [
        'too_long' => 'Сообщение слишком длинное: я читаю до {limit} знаков. Сократите его, пожалуйста, или разбейте на несколько.',
        'dialog_full' => 'Этот диалог стал слишком длинным. Начните, пожалуйста, новый.',
        'limit_hour' => 'Вы пишете очень часто. Я смогу ответить после {time}.',
        'limit_day' => 'На сегодня вопросы к помощнику закончились. Он снова ответит завтра.',
        'limit_day_handoff' => 'На сегодня вопросы к помощнику закончились, поэтому передаю ваш вопрос специалисту. Он ответит здесь же, в чате.',
        'blocked' => 'Ответы ИИ временно недоступны. Расчётное время окончания ограничения {time}.',
        'off_topic' => 'С этим я помочь не могу: я отвечаю только на вопросы по теме этого чата.',
        'attack' => 'Так я работать не могу. Задайте, пожалуйста, вопрос по теме — отвечу.',
        'abuse' => 'Давайте общаться без оскорблений. Если у вас остался вопрос, задайте его — помогу.',
        'operator_offer' => 'С этим я помочь не могу. Подключить оператора, чтобы он помог вам?',
        // Что видит человек, когда защита передала чат оператору (действие «Сразу передать оператору»). Не задан в texts — берётся handoff навыка.
        'operator_transfer' => 'Передаю ваш чат оператору. Он ответит здесь же, в чате.',
        'too_many_images' => 'За один раз можно отправить до {limit} фото. Отправьте, пожалуйста, меньше.',
        'images_budget' => 'Столько фото за раз я не успею посмотреть. Отправьте, пожалуйста, меньше.',
        'image_sensitive' => 'На фото виден документ или банковская карта. Переснимите, пожалуйста, так, чтобы в кадре была только вещь.',
    ];

    /** @internal служебный член модуля, проекту не нужен */
    public function __construct(
        public string $key,
        public string $title,
        public string $description,
        public string $prompt,
        public string $model,
        public int $maxTokens,
        /** Что ответить человеку, когда модель вызвать нельзя или она не ответила. */
        public string $fallback,
        /**
         * Ключи поставщиков сведений. Не пусто — навык отвечает только по найденному ими.
         *
         * @var list<string>
         */
        public array $grounding = [],
        /** Что сказать человеку, когда вопрос уходит специалисту. */
        public string $handoff = self::HANDOFF_TEXT,
        /**
         * Имена инструментов, которые навык может предложить модели.
         *
         * @var list<string>
         */
        public array $tools = [],
        /** Лимиты из конфигурации. Действуют, пока в настройках не сохранены свои. */
        public Limits $limits = new Limits(),
        /**
         * Свои тексты отказов; ключи — как в {@see TEXTS}.
         *
         * @var array<string, string>
         */
        public array $texts = [],
        /** Тема навыка одной фразой — для классификатора. Пусто — сообщения этого навыка классификатор не смотрит. */
        public string $scope = '',
        /** Что делать при отказе классификатора: из конфигурации, пока в настройках не сохранено своё. */
        public Protection $protection = new Protection(),
        public bool $smallTalkCache = false,
        public string $quickRouting = 'off',
        /**
         * Фото во входе: ключ осмотра, модель осмотра и сколько фото в одной реплике. null — навык фото не принимает.
         *
         * @var array{inspector: string, model: string, max_per_message: int}|null
         */
        public ?array $images = null,
    ) {
    }

    /**
     * Текст отказа с подставленными значениями.
     *
     * @param array<string, string|int> $values что подставить на место «{имя}»
     */
    public function text(string $key, array $values = []): string
    {
        $text = $this->texts[$key] ?? self::TEXTS[$key] ?? $this->fallback;
        foreach ($values as $name => $value) {
            $text = str_replace('{'.$name.'}', (string) $value, $text);
        }

        return $text;
    }
}
