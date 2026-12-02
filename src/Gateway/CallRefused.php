<?php

declare(strict_types=1);

namespace XDep\AiBundle\Gateway;

/**
 * Вызов не сделан: шлюз отказал до обращения к провайдеру. Деньги не потрачены.
 */
final class CallRefused extends \RuntimeException
{
    public const string AI_OFF = 'ai_off';
    public const string SKILL_OFF = 'skill_off';
    public const string NO_KEY = 'no_key';
    public const string MODEL_NOT_VERIFIED = 'model_not_verified';
    public const string UNKNOWN_SKILL = 'unknown_skill';
    /** В вызове больше картинок, чем {@see \XDep\AiBundle\Image\Image::MAX_PER_CALL}. */
    public const string IMAGES_PER_CALL = 'images_per_call';

    /** Человек написал больше сообщений за час, чем разрешено навыком. */
    public const string LIMIT_HOUR = 'limit_hour';
    public const string LIMIT_DAY = 'limit_day';
    /** Человек за день потратил больше, чем разрешено навыком. */
    public const string LIMIT_SPEND = 'limit_spend';
    /** Ход вместе с этим вызовом стоил бы больше предела рублей на один ход. */
    public const string LIMIT_TURN = 'limit_turn';
    /** Вызов с признаком прогона эталонного набора пришёл не из прогона: личные лимиты на него не действуют, поэтому он не допускается. */
    public const string EVAL_OUTSIDE_RUN = 'eval_outside_run';
    /** Несколько отказов классификатора подряд: человек временно не получает ответов модели. */
    public const string BLOCKED = 'blocked';
    /** Вызов не поместился в остаток бюджета. Дальше в причине — область и период: budget_day, budget_skill_week, budget_guests. */
    public const string BUDGET = 'budget';

    /** Бюджет не задан: ни одного предела на день, неделю или месяц. Бюджет закрыт по умолчанию, пока его не зададут в настройках или в конфигурации. */
    public const string BUDGET_NOT_SET = 'budget_not_set';

    /** База не ответила при допуске: лимиты и бюджет проверить нельзя, поэтому вызов не делается (закрыто по умолчанию), а человек получает заготовленный текст. */
    public const string ADMISSION_UNAVAILABLE = 'admission_unavailable';

    /** Причины, которые относятся к одному человеку: остальные собеседники продолжают получать ответы. */
    public const array PERSONAL = [self::LIMIT_HOUR, self::LIMIT_DAY, self::LIMIT_SPEND, self::LIMIT_TURN, self::BLOCKED];

    /**
     * @param \DateTimeImmutable|null $until когда отказ перестанет действовать, если это известно
     */
    public function __construct(public readonly string $reason, string $detail = '', public readonly ?\DateTimeImmutable $until = null)
    {
        parent::__construct('' === $detail ? 'Вызов модели отклонён: '.$reason : $detail);
    }

    public function byBudget(): bool
    {
        return str_starts_with($this->reason, self::BUDGET);
    }
}
