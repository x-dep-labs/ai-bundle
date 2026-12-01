<?php

declare(strict_types=1);

namespace XDep\AiBundle\Admin;

use XDep\AiBundle\Entity\CallRecord;
use XDep\AiBundle\Gateway\Call;

/**
 * Параметры журнала вызовов из адресной строки. Всё, что не прошло проверку, отбрасывается с пояснением:
 * в запрос попадают только проверенные значения, и те — параметрами.
 *
 * @internal
 */
final readonly class JournalFilter
{
    public const int MAX_PAGE = 100_000;
    public const string ATTEMPTED = 'attempted';
    public const string CALLER_USERS = 'users';
    public const array BILLING = ['open' => 'Открытый вызов', 'pending' => 'Ожидает сверки', 'recorded' => 'Стоимость учтена'];

    /**
     * @param list<string> $errors что из присланного отброшено, текст можно показать человеку
     */
    public function __construct(
        public string $skill = '',
        public string $outcome = '',
        public string $subject = '',
        public ?\DateTimeImmutable $from = null,
        public ?\DateTimeImmutable $to = null,
        public int $page = 1,
        public array $errors = [],
        public string $caller = '',
        public string $model = '',
        public string $reason = '',
        public string $role = '',
        public ?int $settingsVersion = null,
        public string $billing = '',
        public ?int $throughId = null,
    ) {
    }

    /**
     * @param array<string, mixed> $query    параметры адреса
     * @param list<string>         $outcomes допустимые исходы
     */
    public static function fromQuery(array $query, array $outcomes): self
    {
        $errors = [];
        $text = static fn (string $name): string => \is_string($query[$name] ?? null) ? trim($query[$name], ' ') : '';

        $skill = $text('skill');
        if ('' !== $skill && 1 !== preg_match('#\A[\p{L}\p{M}\p{N}_./-]{1,64}\z#u', $skill)) {
            $errors[] = 'Навык в фильтре указан неверно, фильтр по навыку не применён.';
            $skill = '';
        }
        $outcome = $text('outcome');
        if ('' !== $outcome && !\in_array($outcome, $outcomes, true)) {
            $errors[] = 'Такого исхода нет, фильтр по исходу не применён.';
            $outcome = '';
        }
        $subject = $text('subject');
        if ('' !== $subject && 1 !== preg_match('/^[^\x00-\x1F\x7F]{1,64}$/u', $subject)) {
            $errors[] = 'Метка собеседника — до 64 знаков без управляющих символов, фильтр по метке не применён.';
            $subject = '';
        }
        $caller = $text('caller');
        if ('' !== $caller && !\in_array($caller, [Call::PERSON, Call::GUEST, Call::EVAL, self::CALLER_USERS], true)) {
            $errors[] = 'Группа собеседников указана неверно, фильтр по группе не применён.';
            $caller = '';
        }
        $model = $text('model');
        if ('' !== $model && 1 !== preg_match('/\A[^\x00-\x1F\x7F]{1,128}\z/u', $model)) {
            $errors[] = 'Идентификатор модели — до 128 знаков без управляющих символов, фильтр по модели не применён.';
            $model = '';
        }
        $role = $text('role');
        if ('' !== $role && !\in_array($role, ['chat', 'classifier', 'image'], true)) {
            $errors[] = 'Роль модели указана неверно, фильтр по роли не применён.';
            $role = '';
        }
        $settingsVersion = null;
        $rawVersion = $text('settings_version');
        if ('' !== $rawVersion) {
            if (1 === preg_match('/\A[0-9]{1,10}\z/', $rawVersion) && (int) $rawVersion <= 2147483647) {
                $settingsVersion = (int) $rawVersion;
            } else {
                $errors[] = 'Версия настроек указана неверно, фильтр по версии не применён.';
            }
        }
        $reason = $text('reason');
        if ('' !== $reason && 1 !== preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $reason)) {
            $errors[] = 'Код причины указан неверно, фильтр по причине не применён.';
            $reason = '';
        }
        if ('' !== $reason) {
            if ('' === $outcome) {
                $outcome = CallRecord::REFUSED;
            } elseif (!\in_array($outcome, [CallRecord::REFUSED, CallRecord::FAILED, CallRecord::CANCELLED], true)) {
                $errors[] = 'Код причины применяется к отказам шлюза, сбоям и остановленным вызовам.';
                $reason = '';
            }
        }
        $from = self::date($text('from'), 'С даты', $errors);
        $to = self::date($text('to'), 'По дату', $errors);
        if (null !== $from && null !== $to && $from > $to) {
            $errors[] = 'Начальная дата позже конечной, фильтр по датам не применён.';
            $from = $to = null;
        }
        $rawPage = $text('page');
        $page = 1;
        if ('' !== $rawPage) {
            if (1 === preg_match('/^[0-9]{1,6}$/', $rawPage) && (int) $rawPage >= 1) {
                $page = min(self::MAX_PAGE, (int) $rawPage);
            } else {
                $errors[] = 'Номер страницы указан неверно, показана первая.';
            }
        }

        $billing = $text('billing');
        if ('' !== $billing && !isset(self::BILLING[$billing])) {
            $errors[] = 'Состояние стоимости указано неверно, фильтр по нему не применён.';
            $billing = '';
        }
        $through = filter_var($text('through'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return new self($skill, $outcome, $subject, $from, $to, $page, $errors, $caller, $model, $reason, $role, $settingsVersion, $billing, false === $through ? null : $through);
    }

    /**
     * Параметры адреса для ссылок: только заданные фильтры.
     *
     * @return array<string, string|int>
     */
    public function toQuery(?int $page = null, bool $includeThrough = true): array
    {
        $query = array_filter([
            'skill' => $this->skill, 'outcome' => $this->outcome, 'subject' => $this->subject,
            'from' => $this->from?->format('Y-m-d') ?? '', 'to' => $this->to?->format('Y-m-d') ?? '',
            'caller' => $this->caller, 'model' => $this->model, 'reason' => $this->reason, 'role' => $this->role, 'billing' => $this->billing,
        ], static fn (string $value): bool => '' !== $value);
        if (null !== $this->settingsVersion) {
            $query['settings_version'] = $this->settingsVersion;
        }
        $page ??= $this->page;
        if ($page > 1) {
            $query['page'] = $page;
        }
        if ($includeThrough && null !== $this->throughId) {
            $query['through'] = $this->throughId;
        }

        return $query;
    }

    /**
     * @param list<string> $errors
     */
    private static function date(string $value, string $title, array &$errors): ?\DateTimeImmutable
    {
        if ('' === $value) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $problems = \DateTimeImmutable::getLastErrors();
        if (false === $date || (false !== $problems && ($problems['warning_count'] > 0 || $problems['error_count'] > 0)) || $date->format('Y-m-d') !== $value) {
            $errors[] = \sprintf('«%s»: дата должна быть в виде ГГГГ-ММ-ДД, фильтр по ней не применён.', $title);

            return null;
        }

        return $date;
    }
}
