<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use XDep\AiBundle\Skill\SkillSettingsStore;
use XDep\AiBundle\Tests\Support\GatewayFactory;
use XDep\AiBundle\Tests\Support\MemoryLogger;
use XDep\AiBundle\Tests\Support\PublicPickupPointsTool;
use XDep\AiBundle\Tests\Support\RecordingListener;
use XDep\AiBundle\Tests\Support\Sse;
use XDep\AiBundle\Tool\AsAiTool;
use XDep\AiBundle\Tool\Toolbox;
use XDep\AiBundle\Tool\Widget;
use XDep\AiBundle\Tool\WidgetTool;
use XDep\AiBundle\Turn\History;
use XDep\AiBundle\Turn\Subject;
use XDep\AiBundle\Turn\TurnFinished;
use XDep\AiBundle\Turn\TurnRunner;

/**
 * «Канарейки»: уникальные метки, которых Masker не заменяет, лежат там, где им быть нельзя. Если хоть одна найдётся
 * в запросе к провайдеру, журнале вызовов, логе или событии хода, тест падает. Для мест, куда текст идёт по контракту
 * (реплика человека, метка собеседника, подсказка инструмента, текст сотрудника), приманки форматные: телефон и почта,
 * и проверяется, что к провайдеру они уходят замаскированными.
 */
final class CanaryTest extends TestCase
{
    public const string CARD = 'КАНАРЕЙКА-7f3a-карта';
    public const string OWNER = 'КАНАРЕЙКА-7f3a-владелец';
    public const string CAPTION = 'КАНАРЕЙКА-7f3a-подпись';
    public const string ERROR = 'КАНАРЕЙКА-7f3a-ошибка';
    /** Форматные приманки: Masker их заменяет, а сырыми они нигде оказаться не должны. */
    private const array FORMAT = ['555-01-20', '555-01-21', '555-01-22', '555-01-23', 'canary7f3a@example.org'];

    /** @var list<array<string, mixed>> */
    private array $sent = [];
    /** @var list<TurnFinished> */
    private array $events = [];

    public function testP11CanariesNeverReachProviderJournalLogOrEvent(): void
    {
        $logger = new MemoryLogger();
        $f = new GatewayFactory(['tools' => ['show_card', 'show_broken', 'find_pickup_point']], $logger);
        $f->events->addListener(TurnFinished::class, function (TurnFinished $event): void {
            $this->events[] = $event;
        });
        $card = new #[AsAiTool(name: 'show_card', title: 'Карта', description: 'Показать карту человека.', stage: 'Смотрю карту')] class implements WidgetTool {
            public function show(Subject $subject): Widget
            {
                return new Widget('card', ['owner' => $subject->id, 'number' => CanaryTest::CARD], 'Карта в личном кабинете.', caption: CanaryTest::CAPTION);
            }
        };
        $broken = new #[AsAiTool(name: 'show_broken', title: 'Сломанный', description: 'Показать то, что не показывается.', stage: 'Пробую показать')] class implements WidgetTool {
            public function show(Subject $subject): Widget
            {
                throw new \RuntimeException('Не найден клиент '.CanaryTest::ERROR.' '.CanaryTest::OWNER);
            }
        };
        $toolbox = new Toolbox([$card, $broken, new PublicPickupPointsTool()], $f->switch, $logger);
        $gateway = $f->gateway(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->sent[] = json_decode((string) $options['body'], true);
            $stream = 1 === \count($this->sent)
                ? Sse::of('', tools: ['show_card', 'show_broken', ['name' => 'find_pickup_point', 'arguments' => '{"mode":"nearest"}']])
                : Sse::of("TALK\nПожалуйста!");

            return new MockResponse(GatewayFactory::inPieces($stream), ['http_code' => 200, 'response_headers' => ['content-type' => 'text/event-stream', 'x-request-id' => 'canary-1']]);
        }));
        $runner = new TurnRunner($f->skills, new SkillSettingsStore($f->db, $f->models, $f->changes, $f->clock), $gateway, [], $f->events, $logger, $toolbox);

        $subject = Subject::person(self::OWNER, 'клиент +7 (900) 555-01-20')
            ->withPublicToolHint('find_pickup_point', 'Звоните +7 (900) 555-01-21, пишите canary7f3a@example.org');
        $said = 'Покажите карту и пункты выдачи, мой телефон +7 (900) 555-01-22';
        $listener = new RecordingListener();
        $first = $runner->run('consultant', [], $said, $subject, $listener);

        // Проверка не пустая: данные у человека есть, а инструмент и правда упал.
        self::assertSame(['card' => ['owner' => self::OWNER, 'number' => self::CARD], 'caption' => self::CAPTION], [
            'card' => $listener->widgets[0][1]->data, 'caption' => $listener->widgets[0][1]->caption,
        ]);
        self::assertSame(['show_card', 'show_broken', 'find_pickup_point'], array_column($listener->widgets, 0));

        // Следующий ход: история собрана History, в ней реплика сотрудника с телефоном.
        $history = [
            History::user($said),
            History::assistant($first),
            History::staff('Позвоните ещё раз: +7 (900) 555-01-23'),
        ];
        $runner->run('consultant', $history, 'Спасибо', $subject, new RecordingListener());

        self::assertCount(2, $this->sent);
        $request = json_encode($this->sent, \JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('[телефон]', $this->sent[0]['user'], 'Метка собеседника маскируется');
        self::assertStringContainsString('Ответ Сотрудник: Позвоните ещё раз: [телефон]', json_encode($this->sent[1]['messages'], \JSON_UNESCAPED_UNICODE), 'Текст сотрудника маскируется');
        self::assertStringContainsString('[почта]', json_encode($this->sent[0]['tools'], \JSON_UNESCAPED_UNICODE), 'Подсказка инструмента маскируется');
        self::assertStringContainsString('мой телефон [телефон]', json_encode($this->sent[0]['messages'], \JSON_UNESCAPED_UNICODE), 'Реплика человека маскируется');

        $journal = [];
        foreach (['xdep_ai_call', 'xdep_ai_day', 'xdep_ai_change'] as $table) {
            $journal[] = $f->db->fetchAllAssociative('SELECT * FROM '.$table);
        }
        self::assertNotSame([], $journal[0]);
        self::assertNotSame([], $logger->records, 'Лог не пуст: упавший инструмент записан');
        self::assertCount(2, $this->events);

        $outside = [
            'запрос к провайдеру' => $request,
            'журнал вызовов' => json_encode($journal, \JSON_UNESCAPED_UNICODE),
            'лог' => $logger->dump(),
            'событие хода' => print_r($this->events, true),
        ];
        foreach ($outside as $where => $haystack) {
            foreach ([self::CARD, self::OWNER, self::CAPTION, self::ERROR, ...self::FORMAT] as $canary) {
                self::assertStringNotContainsString($canary, $haystack, \sprintf('Принцип 11: приманка «%s» попала в %s.', $canary, $where));
            }
        }
    }
}
