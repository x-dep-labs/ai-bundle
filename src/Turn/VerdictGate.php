<?php

declare(strict_types=1);

namespace XDep\AiBundle\Turn;

use XDep\AiBundle\Gateway\CallListener;
use XDep\AiBundle\Grounding\AnswerRules;

/**
 * Читает служебную первую строку ответа модели и решает, что из ответа увидит человек.
 *
 * Ответ по сведениям идёт человеку по мере появления. Реплика без сведений придерживается до конца:
 * она короткая, и показать её можно только целиком проверенной. Всё остальное человек не видит вовсе.
 */
final class VerdictGate implements CallListener
{
    /** Первая строка не служебная: модель нарушила правила ответа. */
    public const string BAD = 'BAD';
    /**
     * Сколько знаков может занять реплика без сведений. Длиннее — это уже ответ по существу.
     * Столько же скрытого от человека текста модуль готов оплатить в ожидании вызова инструмента.
     */
    public const int TALK_LIMIT = 300;
    /** Сколько знаков ждать конца первой строки. */
    private const int HEAD_LIMIT = 160;
    private const array WORDS = [AnswerRules::SOURCES, AnswerRules::HANDOFF, AnswerRules::TALK];

    private string $head = '';
    private ?string $verdict = null;
    /** @var list<int> */
    private array $numbers = [];
    /** @var array{name: string, field: string}|null */
    private ?array $clarification = null;
    private string $reason = 'no_answer';
    private string $body = '';
    private bool $stopped = false;

    /**
     * @param int  $evidenceCount  сколько сведений получила модель: на номера вне этого числа ссылаться нельзя
     * @param bool $toolsMayFollow модели предложены инструменты. Вызов приходит после текста, поэтому короткий негодный
     *                             текст ответ не обрывает: человеку он не пойдёт, а вызова надо дождаться
     */
    public function __construct(
        private readonly int $evidenceCount,
        private readonly ?TurnListener $listener = null,
        private readonly bool $toolsMayFollow = false,
    ) {
    }

    public function text(string $chunk): void
    {
        if (null !== $this->verdict) {
            $this->append($chunk);

            return;
        }
        $this->head .= $chunk;
        $this->readHead(false);
    }

    public function keepGoing(): bool
    {
        // Текст, который человеку не пойдёт, дочитывать незачем — деньги на него не тратим. Если модели предложены
        // инструменты, такой текст терпим, пока он короткий: вызов приходит после него. Длинный обрываем и тогда.
        $long = mb_strlen($this->body) > self::TALK_LIMIT;
        $pointless = match ($this->verdict) {
            self::BAD => !$this->toolsMayFollow || $long,
            // После «передать специалисту» модель должна молчать.
            AnswerRules::HANDOFF => $this->toolsMayFollow ? $long : '' !== trim($this->body),
            AnswerRules::TALK => $long,
            default => false,
        };
        if ($pointless) {
            $this->stopped = true;

            return false;
        }

        return $this->listener?->keepGoing() ?? true;
    }

    /**
     * Ответ закончился. Первая строка могла прийти без перевода строки — тогда она разбирается здесь.
     */
    public function finish(): void
    {
        if (null === $this->verdict) {
            $this->readHead(true);
        }
    }

    public function verdict(): ?string
    {
        return $this->verdict;
    }

    /**
     * Номера сведений, на которые сослалась модель; только те, что ей действительно давали.
     *
     * @return list<int>
     */
    public function numbers(): array
    {
        return $this->numbers;
    }

    /** @return array{name: string, field: string}|null */
    public function clarification(): ?array
    {
        return $this->clarification;
    }

    public function reason(): string
    {
        return $this->reason;
    }

    /**
     * Текст ответа без служебной строки.
     */
    public function body(): string
    {
        return trim($this->body);
    }

    /**
     * То, что человек уже видел: по мере появления идёт только ответ по сведениям.
     */
    public function shown(): string
    {
        return AnswerRules::SOURCES === $this->verdict ? $this->body() : '';
    }

    /**
     * Реплика без сведений годится к показу: короткая и без цифр, то есть без условий и сумм.
     */
    public function talkIsHarmless(): bool
    {
        $body = $this->body();

        return '' !== $body && mb_strlen($body) <= self::TALK_LIMIT && 1 !== preg_match('/\d/', $body);
    }

    /**
     * Вызов остановил сам шлюз служебной строки, а не человек.
     */
    public function stoppedByGate(): bool
    {
        return $this->stopped;
    }

    private function readHead(bool $final): void
    {
        $end = strpos($this->head, "\n");
        if (false === $end && !$final && \strlen($this->head) < self::HEAD_LIMIT && self::mayBecomeVerdict($this->head)) {
            return;
        }
        $line = false === $end ? $this->head : substr($this->head, 0, $end);
        $rest = false === $end ? '' : substr($this->head, $end + 1);

        // Модель иногда украшает строку разметкой или пишет слово строчными — это не повод терять ответ.
        if (1 !== preg_match('/^[\s*_`#>-]*(SOURCES|HANDOFF|TALK)\b[\s*_`]*:?[\s*_`]*(.*)$/isu', $line, $m)) {
            $this->verdict = self::BAD;

            return;
        }
        $verdict = strtoupper($m[1]);
        $tail = trim($m[2]);

        if (AnswerRules::SOURCES === $verdict) {
            preg_match('/^((?:\d+[\s,;]*)*)(.*)$/su', $tail, $parts);
            preg_match_all('/\d+/', $parts[1] ?? '', $found);
            $numbers = array_values(array_unique(array_filter(
                array_map('intval', $found[0]),
                fn (int $n): bool => $n >= 1 && $n <= $this->evidenceCount,
            )));
            if ([] === $numbers) {
                // Ссылка на то, чего модели не давали, — это ответ без опоры.
                $this->verdict = self::BAD;

                return;
            }
            $this->numbers = $numbers;
            $tail = trim($parts[2] ?? '');
        } elseif (AnswerRules::TALK === $verdict && preg_match('/^ASK ([a-z][a-z0-9_]{0,63}) ([a-zA-Z][a-zA-Z0-9_]{0,63})$/D', $tail, $parts)) {
            $this->clarification = ['name' => $parts[1], 'field' => $parts[2]];
            $tail = '';
        } elseif (AnswerRules::HANDOFF === $verdict) {
            if (1 === preg_match('/^([a-z_]+)(.*)$/isu', $tail, $parts)) {
                $reason = strtolower($parts[1]);
                $this->reason = \in_array($reason, AnswerRules::HANDOFF_REASONS, true) ? $reason : 'no_answer';
                $tail = trim($parts[2]);
            }
        }

        $this->verdict = $verdict;
        $this->append($tail.('' !== $tail && '' !== $rest ? "\n" : '').$rest);
    }

    private function append(string $chunk): void
    {
        if ('' === $this->body) {
            $chunk = ltrim($chunk);
        }
        if ('' === $chunk) {
            return;
        }
        $this->body .= $chunk;
        if (AnswerRules::SOURCES === $this->verdict) {
            $this->listener?->text($chunk);
        }
    }

    /**
     * Может ли начало ответа ещё оказаться служебной строкой. Если нет, ждать конца строки незачем.
     */
    private static function mayBecomeVerdict(string $head): bool
    {
        $start = strtoupper(ltrim($head, " \t\r*_`#>-"));
        foreach (self::WORDS as $word) {
            if ('' === $start || str_starts_with($word, $start) || str_starts_with($start, $word)) {
                return true;
            }
        }

        return false;
    }
}
