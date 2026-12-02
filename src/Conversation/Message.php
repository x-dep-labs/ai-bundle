<?php

declare(strict_types=1);

namespace XDep\AiBundle\Conversation;

use Symfony\Component\Uid\Uuid;
use XDep\AiBundle\Image\SeenImage;
use XDep\AiBundle\Turn\History;
use XDep\AiBundle\Turn\TurnResult;

/**
 * Сообщение диалога в том виде, в котором его хранит проект: CRM, своя таблица или {@see DoctrineConversationStore}.
 *
 * Текст хранится как есть, без маскирования: оригинал нужен людям, которые читают переписку. Маскирование
 * делает ход перед моделью, журналом и логом. Служебные поля хода лежат в $meta; сообщение без $meta тоже читается —
 * например, реплика оператора, записанная в CRM мимо модуля.
 */
final readonly class Message
{
    public const string USER = 'user';
    public const string ASSISTANT = 'assistant';
    public const string STAFF = 'staff';

    /** Версия формата {@see toArray()}. */
    public const int FORMAT = 1;

    /** Поля ответа помощника, которые ход читает из истории. */
    private const array ASSISTANT_FIELDS = ['status', 'answer', 'offer', 'tools', 'clarifications'];

    /**
     * @param string               $id   id сообщения, уникальный в пределах диалога, — ключ идемпотентной записи (UUID v7 у сообщений модуля)
     * @param array<string, mixed> $meta служебные поля: статус и инструменты ответа, отказ, состояние виджетов, видимость модели
     */
    public function __construct(
        public string $id,
        public string $role,
        public string $text,
        public \DateTimeImmutable $createdAt,
        public array $meta = [],
    ) {
        if (!\in_array($role, [self::USER, self::ASSISTANT, self::STAFF], true)) {
            throw new \InvalidArgumentException(\sprintf('Неизвестная роль сообщения «%s».', $role));
        }
        if ('' === $id) {
            throw new \InvalidArgumentException('У сообщения нет id.');
        }
    }

    /**
     * Реплика человека. $refusal — код отказа из TurnResult::refusal(): модель такую реплику не увидит.
     * $history = false — реплика остаётся в переписке, но в историю для модели не идёт (ход не удался).
     * $images — вердикты фото реплики из TurnResult::$images: без байтов, только id, вердикт и наблюдение.
     *
     * @param list<SeenImage> $images
     */
    public static function user(string $text, \DateTimeImmutable $at, ?string $refusal = null, bool $history = true, ?string $turnId = null, array $images = []): self
    {
        return new self(self::newId(), self::USER, $text, $at, array_filter([
            'refusal' => $refusal, 'turn_id' => $turnId, 'history' => $history ? null : false,
            'images' => [] === $images ? null : array_map(static fn (SeenImage $image): array => $image->toArray(), $images),
        ], static fn (mixed $v): bool => null !== $v));
    }

    /**
     * Вердикты фото реплики человека; повреждённые записи пропускаются.
     *
     * @return list<SeenImage>
     */
    public function images(): array
    {
        $images = [];
        foreach (\is_array($this->meta['images'] ?? null) ? $this->meta['images'] : [] as $data) {
            $image = SeenImage::fromArray($data);
            if (null !== $image) {
                $images[] = $image;
            }
        }

        return $images;
    }

    /**
     * Ответ помощника. $widgets — состояние виджетов (Toolbox::selectionMetadata()), по нему следующий ход
     * продолжает выбор на карте или в карточке.
     *
     * @param array<string, mixed> $widgets
     */
    public static function assistant(TurnResult $result, \DateTimeImmutable $at, array $widgets = [], bool $history = true): self
    {
        $record = History::assistant($result);
        unset($record['role'], $record['content']);
        $meta = $record + ['turn_id' => $result->turnId];
        if (null !== $result->reason) {
            $meta['reason'] = $result->reason;
        }
        if ([] !== $widgets) {
            $meta['widgets'] = $widgets;
        }
        if (!$history) {
            $meta['history'] = false;
        }

        return new self(self::newId(), self::ASSISTANT, $result->text, $at, $meta);
    }

    /** Реплика сотрудника. Модель увидит её как ответ помощника с подписью и с маскированными данными. */
    public static function staff(string $text, string $who, \DateTimeImmutable $at): self
    {
        return new self(self::newId(), self::STAFF, $text, $at, ['who' => $who]);
    }

    /** Видит ли модель это сообщение в истории. */
    public function inHistory(): bool
    {
        return false !== ($this->meta['history'] ?? true);
    }

    /**
     * Запись истории для TurnRunner::run().
     *
     * @return array<string, mixed>
     */
    public function toHistory(): array
    {
        return match ($this->role) {
            self::USER => History::user($this->text, \is_string($this->meta['refusal'] ?? null) ? $this->meta['refusal'] : null, $this->images()),
            self::STAFF => History::staff($this->text, \is_string($this->meta['who'] ?? null) && '' !== $this->meta['who'] ? $this->meta['who'] : 'Сотрудник'),
            default => ['role' => 'assistant', 'content' => $this->text] + array_intersect_key($this->meta, array_flip(self::ASSISTANT_FIELDS)),
        };
    }

    /**
     * Плоский вид для хранения: JSON, поля CRM.
     *
     * @return array{v: int, id: string, role: string, text: string, created_at: string, meta: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'v' => self::FORMAT, 'id' => $this->id, 'role' => $this->role, 'text' => $this->text,
            'created_at' => $this->createdAt->format(\DATE_ATOM), 'meta' => $this->meta,
        ];
    }

    /**
     * @param array<string, mixed> $data результат toArray(); поля v и meta необязательны
     */
    public static function fromArray(array $data): self
    {
        $version = $data['v'] ?? self::FORMAT;
        if (!\is_int($version) || $version > self::FORMAT) {
            throw new \InvalidArgumentException(\sprintf('Формат сообщения %s новее, чем знает модуль (%d).', var_export($version, true), self::FORMAT));
        }
        foreach (['id', 'role', 'text', 'created_at'] as $key) {
            if (!\is_string($data[$key] ?? null)) {
                throw new \InvalidArgumentException(\sprintf('В сообщении нет поля «%s».', $key));
            }
        }
        $meta = $data['meta'] ?? [];

        return new self($data['id'], $data['role'], $data['text'], new \DateTimeImmutable($data['created_at']), \is_array($meta) ? $meta : []);
    }

    private static function newId(): string
    {
        return Uuid::v7()->toRfc4122();
    }
}
