<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tool;

/**
 * Делает сервис проекта инструментом, который модель может вызвать. Сервис без атрибута модели недоступен.
 *
 * Инструменты с публичными данными могут объявить схему параметров для модели.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class AsAiTool
{
    /** Имя параметра, которым модель выбирает факт личной карточки. */
    public const string FACT = 'fact';
    /** Значение «ничего говорить не нужно»: показать только карточку. */
    public const string NO_FACT = 'none';

    public ToolParameters $parameters;

    /**
     * @param array<string, mixed> $parameters  публичные параметры модельного вызова
     * @param string               $name        имя для модели: латинские буквы, цифры и подчёркивание
     * @param string               $title       название для человека и для настроек: «Мои заказы»
     * @param string               $description когда вызывать — это читает модель. Стоит перечислить вопросы, на которые отвечает виджет
     * @param string               $stage       что видит человек, пока виджет собирается: «Смотрю ваши заказы»
     * @param bool                 $guests      показывать ли тому, кто себя не назвал. Данные о человеке — всегда false
     */
    public function __construct(
        public string $name,
        public string $title,
        public string $description,
        public string $stage,
        public bool $guests = false,
        array $parameters = [],
        /** Ключ публичного источника знаний, который обслуживает этот инструмент в диалоге. */
        public ?string $knowledgeSource = null,
        /** @var array<string, string> Готовые вопросы клиенту для уточнения объявленных полей. */
        public array $questions = [],
        /**
         * @var array<string, string> Уточнения других инструментов («инструмент.поле»), на которые карточка уже ответила,
         *                            если показана в предыдущем ходе: вместо вопроса она показывается снова с этой фразой.
         */
        public array $answers = [],
        /**
         * @var array<string, string> Факты личной карточки: ключ и описание для модели («total_due» — «сколько всего осталось заплатить»).
         *                            Модель выбирает ключ, проект готовит фразу над карточкой. Единственный параметр, который принимает личный инструмент.
         */
        public array $facts = [],
    ) {
        if (!$guests && (new ToolParameters($parameters))->hasFields()) {
            throw new \InvalidArgumentException('Личные инструменты определяют владельца только из сессии и не принимают параметры модели.');
        }
        foreach ($facts as $key => $description) {
            if (!self::isFactKey($key) || !self::isPhrase($description)) {
                throw new \InvalidArgumentException(\sprintf('Факт карточки задаётся как ключ из латиницы (не «%s») и непустое описание.', self::NO_FACT));
            }
        }
        if ([] !== $facts) {
            if ($guests) {
                throw new \InvalidArgumentException('Факты относятся к личным карточкам.');
            }
            $parameters = ['properties' => [self::FACT => [
                'type' => 'string',
                'enum' => [...array_keys($facts), self::NO_FACT],
                'description' => self::factDescription($facts),
            ]]];
        }
        $this->parameters = new ToolParameters($parameters);
        foreach ($questions as $field => $question) {
            if (!$this->declares($field) || !self::isPhrase($question)) {
                throw new \InvalidArgumentException('Уточняющий вопрос должен относиться к объявленному полю инструмента.');
            }
        }
        foreach ($answers as $input => $text) {
            if (1 !== preg_match('/^[a-z][a-z0-9_]{0,63}\.[a-zA-Z][a-zA-Z0-9_]{0,63}$/D', (string) $input) || !self::isPhrase($text)) {
                throw new \InvalidArgumentException('Ответ карточки на уточнение задаётся как «инструмент.поле» и непустая фраза.');
            }
        }
        if (1 !== preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name)) {
            throw new \InvalidArgumentException(\sprintf('Имя инструмента «%s» не годится: нужны латинские буквы, цифры и подчёркивание, не длиннее 64 знаков.', $name));
        }
        if ('' === trim($title) || '' === trim($description) || '' === trim($stage)) {
            throw new \InvalidArgumentException(\sprintf('У инструмента «%s» должны быть название, описание и подпись шага.', $name));
        }
    }

    /**
     * Атрибут пишет проект, а PHP не проверяет типы элементов массива. Поэтому эта и две следующие проверки принимают
     * любое значение: так неверная настройка останавливает сборку контейнера и у проекта без статического анализа.
     */
    private static function isFactKey(mixed $key): bool
    {
        return \is_string($key) && 1 === preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $key) && self::NO_FACT !== $key;
    }

    private static function isPhrase(mixed $text): bool
    {
        return \is_string($text) && '' !== trim($text);
    }

    private function declares(mixed $field): bool
    {
        return \is_string($field) && $this->parameters->hasField($field);
    }

    /** @param array<string, string> $facts */
    private static function factDescription(array $facts): string
    {
        $lines = [];
        foreach ($facts as $key => $description) {
            $lines[] = \sprintf('%s — %s', $key, trim($description));
        }

        return 'Какое значение из данных человека назвать над карточкой, если он спросил именно о нём. '
            .implode('; ', $lines).'. none — человек просто просит показать карточку или спрашивает о другом.';
    }
}
