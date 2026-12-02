<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests\Support;

use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use XDep\AiBundle\Gateway\AiTunnelGateway;
use XDep\AiBundle\Gateway\ModelCatalog;
use XDep\AiBundle\Guard\Admission;
use XDep\AiBundle\Guard\BudgetStore;
use XDep\AiBundle\Journal\CallJournal;
use XDep\AiBundle\Skill\SkillRegistry;
use XDep\AiBundle\Skill\SkillSettingsStore;
use XDep\AiBundle\State\AiSwitch;
use XDep\AiBundle\State\ChangeLog;

/**
 * Собирает шлюз с подставным HTTP-клиентом и базой в памяти.
 */
final class GatewayFactory
{
    public const string KEY = 'sk-test-0123456789-secret'; // gitleaks:allow — выдуманный ключ теста

    public readonly Connection $db;
    public readonly MockClock $clock;
    public readonly AiSwitch $switch;
    public readonly CallJournal $journal;
    public readonly ModelCatalog $models;
    public readonly SkillRegistry $skills;
    public readonly ChangeLog $changes;
    public readonly SkillSettingsStore $settings;
    public readonly BudgetStore $budgets;
    public readonly Admission $admission;
    public readonly EventDispatcher $events;

    /**
     * @param array<string, mixed> $consultant настройки тестового консультанта поверх значений по умолчанию
     * @param bool                 $withBudget задать просторный бюджет: без заданного бюджета вызовы отклоняются, и тесты, которые проверяют не бюджет, без него не дошли бы до провайдера
     * @param Connection|null      $db         база с таблицами модуля; по умолчанию SQLite в памяти
     */
    public function __construct(array $consultant = [], ?\Psr\Log\LoggerInterface $logger = null, bool $withBudget = true, ?Connection $db = null)
    {
        $this->db = $db ?? TestDatabase::create();
        $this->clock = new MockClock('2026-11-16 12:00:00');
        $this->changes = new ChangeLog($this->db, $this->clock);
        $this->switch = new AiSwitch($this->db, $this->changes, $this->clock);
        $this->journal = new CallJournal($this->db, $this->clock);
        // Цены круглые, чтобы резерв в тестах считался в уме: знак запроса — 10, токен ответа — 100 миллионных рубля, картинка — 1000 токенов.
        $this->models = new ModelCatalog(['test-model' => ['title' => 'Тестовая', 'roles' => ['chat'], 'reasoning' => 'none', 'input_price' => 10, 'output_price' => 100, 'image_tokens' => 1000],
            'test-judge' => ['title' => 'Модель решений', 'roles' => ['classifier'], 'reasoning' => null, 'input_price' => 10, 'output_price' => 0],
            'test-vision' => ['title' => 'Осмотр фото', 'roles' => ['image'], 'reasoning' => 'none', 'input_price' => 10, 'output_price' => 100, 'image_tokens' => 1000],
        ]);
        $this->settings = new SkillSettingsStore($this->db, $this->models, $this->changes, $this->clock);
        $this->budgets = new BudgetStore($this->db, $this->changes, $this->clock);
        if ($withBudget) {
            // Просторный бюджет, чтобы он не мешал. Запись сразу в таблицу: журнал изменений остаётся чистым.
            $this->db->insert('xdep_ai_budget', [
                'id' => 1, 'day_micro_rub' => 1_000_000_000, 'week_micro_rub' => 5_000_000_000, 'month_micro_rub' => 20_000_000_000,
                'warn_percent' => 80, 'shares' => '{}', 'marks' => '{}', 'updated_at' => '2026-11-01 00:00:00', 'updated_by' => 'тест',
            ]);
        }
        $this->events = new EventDispatcher();
        $this->admission = new Admission($this->db, $this->journal, $this->budgets, $this->changes, $this->clock, $this->events, $logger);
        $this->skills = new SkillRegistry([
            'consultant' => [
                'title' => 'Консультант', 'description' => '', 'prompt' => 'Ты консультант.', 'model' => 'test-model',
                'max_tokens' => 300, 'fallback' => 'Сейчас я не могу ответить.', 'scope' => 'Услуги сервиса.',
                ...$consultant,
            ],
            // Навык, который отвечает только по найденным сведениям.
            'grounded' => [
                'title' => 'По базе знаний', 'description' => '', 'prompt' => 'Ты консультант.', 'model' => 'test-model',
                'max_tokens' => 300, 'fallback' => 'Сейчас я не могу ответить.',
                'grounding' => ['knowledge'], 'handoff' => 'Передаю специалисту.',
            ],
            // Отвечает по сведениям и показывает человеку его данные виджетами.
            'tooled' => [
                'title' => 'С инструментами', 'description' => '', 'prompt' => 'Ты консультант.', 'model' => 'test-model',
                'max_tokens' => 300, 'fallback' => 'Сейчас я не могу ответить.',
                'grounding' => ['knowledge'], 'handoff' => 'Передаю специалисту.',
                'tools' => ['show_cards', 'show_broken', 'show_news', 'show_missing'],
            ],
            // Принимает фото: осмотр «item» из tests/Support/PhotoInspector.php.
            'photos' => [
                'title' => 'С фото', 'description' => '', 'prompt' => 'Ты помощник.', 'model' => 'test-model',
                'max_tokens' => 300, 'fallback' => 'Сейчас я не могу ответить.',
                'images' => ['inspector' => 'item', 'model' => 'test-vision', 'max_per_message' => 4],
                'scope' => 'Вопросы о предметах на фото.',
            ],
            // Инструменты без правил ответа по сведениям.
            'free' => [
                'title' => 'Свободный', 'description' => '', 'prompt' => 'Ты помощник.', 'model' => 'test-model',
                'max_tokens' => 300, 'fallback' => 'Сейчас я не могу ответить.', 'tools' => ['show_cards'],
            ],
        ]);
    }

    public function gateway(MockHttpClient $http, ?string $key = self::KEY, int $maxRetries = 1, float $timeout = 30.0, ?string $baseUrl = 'https://provider.test/v1'): AiTunnelGateway
    {
        return new AiTunnelGateway(
            $http, $this->switch, $this->journal, $this->models, $this->skills, $this->settings, $this->admission, $this->clock,
            $key, $baseUrl, ['zdr' => true, 'sort' => 'price', 'require_parameters' => true], $timeout, 90.0, $maxRetries,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(): array
    {
        return $this->db->fetchAllAssociative('SELECT * FROM xdep_ai_call ORDER BY id');
    }

    public static function fixture(string $name): string
    {
        return (string) file_get_contents(\dirname(__DIR__).'/fixtures/'.$name.'.sse');
    }

    /**
     * Режет текст на куски произвольной длины: в сети границы кусков не совпадают с границами строк.
     *
     * @return list<string>
     */
    public static function inPieces(string $body, int $size = 37): array
    {
        return str_split($body, $size);
    }
}
