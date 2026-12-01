<?php

declare(strict_types=1);

namespace XDep\AiBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Строка журнала: одна попытка обращения к провайдеру моделей.
 *
 * Тел запросов и ответов здесь нет и быть не должно. Пишет строки только CallJournal,
 * этот класс нужен для описания таблицы и для чтения в настройках.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'xdep_ai_call')]
#[ORM\Index(name: 'xdep_ai_call_skill_time', columns: ['skill', 'created_at'])]
#[ORM\Index(name: 'xdep_ai_call_turn', columns: ['turn_id'])]
#[ORM\Index(name: 'xdep_ai_call_time', columns: ['created_at'])]
#[ORM\Index(name: 'xdep_ai_call_subject_time', columns: ['subject', 'created_at'])]
class CallRecord
{
    /** Строка открыта перед обращением и ещё не закрыта: вызов идёт или процесс оборвался. */
    public const string STARTED = 'started';
    public const string OK = 'ok';
    /** Шлюз отказал до обращения к провайдеру. */
    public const string REFUSED = 'refused';
    public const string FAILED = 'failed';
    /** Вызов остановлен по просьбе вызывающего кода: человек нажал «Стоп» или ушёл со страницы. */
    public const string CANCELLED = 'cancelled';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::BIGINT)]
    public ?int $id = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'turn_id', length: 36)]
    public string $turnId;

    #[ORM\Column(length: 64)]
    public string $skill;

    /** Роль модели в ходе: chat, classifier, image. */
    #[ORM\Column(length: 32)]
    public string $role;

    #[ORM\Column(length: 128)]
    public string $model;

    /** Модель, которую назвал провайдер в ответе. */
    #[ORM\Column(name: 'model_used', length: 128, nullable: true)]
    public ?string $modelUsed = null;

    #[ORM\Column(type: Types::SMALLINT)]
    public int $attempt;

    #[ORM\Column(length: 16)]
    public string $outcome;

    /** Причина отказа или вид сбоя. */
    #[ORM\Column(length: 64, nullable: true)]
    public ?string $reason = null;

    #[ORM\Column(name: 'http_status', type: Types::SMALLINT, nullable: true)]
    public ?int $httpStatus = null;

    #[ORM\Column(name: 'error_type', length: 64, nullable: true)]
    public ?string $errorType = null;

    /** Номер запроса у провайдера: по нему запрос находится в его журнале. */
    #[ORM\Column(name: 'request_id', length: 64, nullable: true)]
    public ?string $requestId = null;

    #[ORM\Column(name: 'finish_reason', length: 32, nullable: true)]
    public ?string $finishReason = null;

    #[ORM\Column(name: 'prompt_tokens', type: Types::INTEGER)]
    public int $promptTokens = 0;

    #[ORM\Column(name: 'completion_tokens', type: Types::INTEGER)]
    public int $completionTokens = 0;

    #[ORM\Column(name: 'cached_tokens', type: Types::INTEGER)]
    public int $cachedTokens = 0;

    #[ORM\Column(name: 'reasoning_tokens', type: Types::INTEGER)]
    public int $reasoningTokens = 0;

    /** Списано за вызов, миллионные доли рубля. Целое число, чтобы суммы сходились без округлений. */
    #[ORM\Column(name: 'cost_micro_rub', type: Types::BIGINT)]
    public int $costMicroRub = 0;

    /**
     * Стоимость ещё не известна: провайдер начал работу, но итог расхода в ответе не пришёл
     * (остановка, обрыв, таймаут). Её дописывает сверка с журналом провайдера.
     */
    #[ORM\Column(name: 'cost_pending', type: Types::BOOLEAN)]
    public bool $costPending = false;

    /** Когда фоновая сверка последний раз попыталась узнать цену этого вызова. */
    #[ORM\Column(name: 'reconcile_attempted_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $reconcileAttemptedAt = null;

    /** Отпечаток адреса провайдера и ключа, которым отправлен вызов. */
    #[ORM\Column(name: 'provider_context', length: 64, nullable: true)]
    public ?string $providerContext = null;

    #[ORM\Column(name: 'duration_ms', type: Types::INTEGER)]
    public int $durationMs = 0;

    /** Сколько прошло до первого слова ответа. Пусто, если текста не было. */
    #[ORM\Column(name: 'first_token_ms', type: Types::INTEGER, nullable: true)]
    public ?int $firstTokenMs = null;

    /** Кто из поставщиков обслужил запрос. Известно только из журнала провайдера, заполняется сверкой. */
    #[ORM\Column(length: 64, nullable: true)]
    public ?string $provider = null;

    #[ORM\Column(name: 'max_tokens', type: Types::INTEGER)]
    public int $maxTokens;

    #[ORM\Column(name: 'tools_count', type: Types::SMALLINT)]
    public int $toolsCount = 0;

    /** Версия настроек навыка, с которой сделан вызов. Ноль — настройки из конфигурации. */
    #[ORM\Column(name: 'settings_version', type: Types::INTEGER)]
    public int $settingsVersion = 0;

    /** Постоянная обезличенная метка собеседника. Не имя, не телефон, не адрес. По ней считаются его лимиты. */
    #[ORM\Column(length: 64, nullable: true)]
    public ?string $subject = null;

    /**
     * Сколько отложено под вызов до его начала: верхняя граница стоимости. Пока вызов идёт или его стоимость
     * неизвестна, в расход идёт большее из резерва и стоимости. После закрытия значение остаётся для сверки:
     * вызов дороже резерва — повод поднять цену модели в каталоге.
     */
    #[ORM\Column(name: 'reserved_micro_rub', type: Types::BIGINT, options: ['default' => 0])]
    public int $reservedMicroRub = 0;

    /** Кто вызывает: person, guest или eval — см. {@see \XDep\AiBundle\Gateway\Call}. */
    #[ORM\Column(length: 8, options: ['default' => 'person'])]
    public string $caller = 'person';

    /** Решение классификатора о сообщении: ok, attack, off_topic, human. Только у вызовов классификатора. */
    #[ORM\Column(length: 16, nullable: true)]
    public ?string $verdict = null;

    /** Защитный вердикт получен в режиме применения правил. Итог хода хранит приложение отдельно. */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $enforced = false;

    /** Вероятности, по которым принято решение: по ним пороги подбираются без новых вызовов. */
    #[ORM\Column(length: 160, nullable: true)]
    public ?string $scores = null;

    public function costRub(): float
    {
        return $this->costMicroRub / 1_000_000;
    }
}
