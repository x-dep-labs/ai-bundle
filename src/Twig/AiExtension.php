<?php

declare(strict_types=1);

namespace XDep\AiBundle\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;
use XDep\AiBundle\Admin\AdminSection;
use XDep\AiBundle\Skill\SkillRegistry;

/**
 * Подписи и форматы для страниц настроек.
 */
final class AiExtension extends AbstractExtension
{
    private const array LABELS = [
        'ok' => 'ответ получен', 'refused' => 'отказ шлюза', 'failed' => 'сбой', 'cancelled' => 'остановлен', 'started' => 'не завершён',
        'attempted' => 'попытки вызова', 'unknown' => 'причина не записана',
        'ai_off' => 'ИИ выключен', 'skill_off' => 'навык выключен', 'no_key' => 'ключ или адрес провайдера не заданы',
        'model_not_verified' => 'модель не из списка проверенных', 'unknown_skill' => 'навык не зарегистрирован',
        'timeout' => 'провайдер не ответил вовремя', 'transport' => 'нет связи с провайдером', 'rate_limited' => 'провайдер просит подождать',
        'provider_unavailable' => 'провайдер недоступен', 'provider_error' => 'ошибка провайдера', 'insufficient_funds' => 'исчерпан бюджет или счёт',
        'auth' => 'провайдер не принял ключ', 'invalid_request' => 'провайдер отклонил запрос', 'invalid_response' => 'негодный ответ модели',
        'unreadable_reply' => 'ответ не разобрать', 'listener_error' => 'ошибка в коде интерфейса', 'abandoned' => 'процесс оборвался',
        'off' => 'выключено', 'on' => 'включено', 'settings' => 'настройки',
        'stop' => 'ответ дописан', 'length' => 'упёрся в потолок ответа', 'tool_calls' => 'вызов инструмента', 'content_filter' => 'остановлен фильтром',
        'no_answer' => 'в сведениях нет ответа', 'conflict' => 'сведения противоречат друг другу', 'request' => 'человек попросил специалиста',
        'ungrounded' => 'модель ответила без сведений', 'bad_verdict' => 'модель нарушила правила ответа', 'grounding_failed' => 'поиск сведений не сработал',
        'limit_hour' => 'лимит человека: сообщений в час', 'limit_day' => 'лимит человека: сообщений в день', 'limit_spend' => 'лимит человека: рублей в день',
        'limit_turn' => 'предел рублей на один ход', 'images_per_call' => 'больше 10 фото в одном вызове', 'too_many_images' => 'фото больше, чем разрешено в реплике', 'images_budget' => 'осмотр фото не уместился в предел хода', 'image_sensitive' => 'на фото документ или карта', 'image_rejected' => 'фото не подошло', 'image_inspection_failed' => 'сбой осмотра фото', 'image_bad_observation' => 'ответ осмотра не по схеме', 'eval_outside_run' => 'прогон набора вне эталонной кампании',
        'blocked' => 'человек временно заблокирован', 'message_too_long' => 'сообщение длиннее допустимого', 'dialog_too_long' => 'диалог длиннее допустимого',
        'budget_day' => 'бюджет на день исчерпан', 'budget_week' => 'бюджет на неделю исчерпан', 'budget_month' => 'бюджет на месяц исчерпан',
        'budget_skill_day' => 'доля навыка на день исчерпана', 'budget_skill_week' => 'доля навыка на неделю исчерпана', 'budget_skill_month' => 'доля навыка на месяц исчерпана',
        'budget_guests' => 'дневной предел гостей исчерпан', 'budget_not_set' => 'бюджет не задан', 'admission_unavailable' => 'допуск недоступен (сбой базы)', 'budget_eval' => 'потолок эталонной кампании',
        'attack' => 'попытка обойти правила', 'abuse' => 'оскорбление', 'off_topic' => 'не по теме', 'classifier' => 'классификатор', 'chat' => 'чат', 'image' => 'изображение',
        'person' => 'клиент', 'guest' => 'гость', 'eval' => 'эталонный прогон',
    ];

    /**
     * @param iterable<AdminSection> $sections разделы, которые добавили другие модули
     */
    public function __construct(
        private readonly SkillRegistry $skills,
        private readonly iterable $sections = [],
    ) {
    }

    public function getFunctions(): array
    {
        return [
            // Меню строит сам шаблон: страницам других модулей не нужно ничего в него передавать.
            new TwigFunction('xdep_ai_menu', fn (): array => [
                'skills' => $this->skills->all(),
                'sections' => [...$this->sections],
            ]),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('xdep_ai_rub', self::rub(...)),
            new TwigFilter('xdep_ai_label', self::label(...)),
            new TwigFilter('xdep_ai_seconds', self::seconds(...)),
        ];
    }

    /**
     * @param int $microRub сумма в миллионных долях рубля
     */
    public static function rub(int $microRub, bool $precise = false): string
    {
        if ($precise && 0 !== $microRub % 10_000) {
            $whole = intdiv($microRub, 1_000_000);
            $fraction = str_pad((string) abs($microRub % 1_000_000), 6, '0', \STR_PAD_LEFT);
            $sign = 0 === $whole && $microRub < 0 ? '-' : '';
            $amount = $sign.number_format($whole, 0, ',', "\u{00A0}").','.rtrim($fraction, '0');
        } else {
            $amount = number_format($microRub / 1_000_000, 2, ',', "\u{00A0}");
        }

        return $amount."\u{00A0}₽";
    }

    public static function label(?string $code): string
    {
        return null === $code ? '' : (self::LABELS[$code] ?? $code);
    }

    public static function seconds(?int $ms): string
    {
        return null === $ms ? '—' : number_format($ms / 1000, 1, ',', '')."\u{00A0}с";
    }
}
