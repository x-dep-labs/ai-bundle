<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use XDep\AiBundle\Grounding\Evidence;
use XDep\AiBundle\Tests\Support\FixedGrounding;
use XDep\AiBundle\Tests\Support\GatewayFactory;
use XDep\AiBundle\Tests\Support\RecordingListener;
use XDep\AiBundle\Tests\Support\Sse;
use XDep\AiBundle\Tool\AsAiTool;
use XDep\AiBundle\Tool\FactAnswer;
use XDep\AiBundle\Tool\PersonalCardFacts;
use XDep\AiBundle\Tool\PersonalCardRepository;
use XDep\AiBundle\Tool\PersonalCardTool;
use XDep\AiBundle\Tool\Shown;
use XDep\AiBundle\Tool\Toolbox;
use XDep\AiBundle\Turn\Subject;
use XDep\AiBundle\Turn\TurnFinished;
use XDep\AiBundle\Turn\TurnResult;
use XDep\AiBundle\Turn\TurnRunner;

/**
 * Факты личной карточки: модель выбирает ключ, значение в фразу над карточкой подставляет проект, и видит её только человек.
 */
final class PersonalFactsTest extends TestCase
{
    public const string AMOUNT = '48 317 ₽ МЕТКА-5521';

    private GatewayFactory $f;
    /** @var list<array<string, mixed>> */
    private array $sent = [];
    /** @var list<string> */
    private array $logged = [];
    /** @var list<TurnFinished> */
    private array $events = [];
    private bool $readerFails = false;
    /** @var list<array{string, string, string, string, string|null, string|null}> */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->f = new GatewayFactory(['grounding' => ['knowledge'], 'handoff' => 'Передаю специалисту.', 'tools' => ['show_orders']]);
    }

    public function testModelSeesOnlyFactKeysAndPersonGetsPhraseOverTheCard(): void
    {
        $listener = new RecordingListener();
        $result = $this->runner(Sse::of('', tools: [['name' => 'show_orders', 'arguments' => '{"fact":"order_total","public_answer":""}']]))
            ->run('consultant', [], 'сколько стоит мой заказ?', Subject::person('17', 'client-17'), $listener);

        self::assertSame(TurnResult::ANSWERED, $result->status);
        self::assertSame('', $result->text, 'Значения в тексте ответа нет: он уходит в историю и к модели');
        self::assertSame('Сумма заказа '.self::AMOUNT, $result->shown[0]->widget->caption);
        self::assertSame(['fact' => 'order_total'], $result->shown[0]->arguments);
        self::assertSame([['orders', 'order_total', '17', 'сколько стоит мой заказ?', null, null]], $this->asked, 'Проект получает слова текущей реплики');
        self::assertSame('Сумма заказа '.self::AMOUNT, $listener->widgets[0][1]->caption);

        $schema = $this->sent[0]['tools'][0]['function']['parameters'];
        self::assertSame(['order_total', 'eta', 'pickup_point', 'none'], $schema['properties']['fact']['enum']);
        self::assertStringContainsString('order_total — сколько стоит заказ', $schema['properties']['fact']['description']);
        self::assertNotContains('fact', $schema['required'], 'Без ключа факта карточка показывается как раньше');
    }

    public function testNoneOrUnknownFactLeavesCardWithoutPhrase(): void
    {
        $runner = $this->runner(Sse::of('', tools: [['name' => 'show_orders', 'arguments' => '{"fact":"none","public_answer":""}']]));
        $none = $runner->run('consultant', [], 'покажи заказы', Subject::person('17'), new RecordingListener());
        self::assertNull($none->shown[0]->widget->caption);

        $bad = $this->runner(Sse::of('', tools: [['name' => 'show_orders', 'arguments' => '{"fact":"balance_of_world","public_answer":""}']]))
            ->run('consultant', [], 'что-то', Subject::person('17'), new RecordingListener());
        self::assertSame([], $this->asked, 'Ключ вне списка проект не получает');
        self::assertSame([], $bad->shown, 'Негодные аргументы вызова отбрасываются схемой');
    }

    public function testSubscribersHistoryAndLogNeverGetThePhrase(): void
    {
        $client = Subject::person('17', 'client-17');
        $first = $this->runner(Sse::of('', tools: [['name' => 'show_orders', 'arguments' => '{"fact":"order_total","public_answer":""}']]))
            ->run('consultant', [], 'сколько стоит мой заказ?', $client, new RecordingListener());
        $history = [
            ['role' => 'user', 'content' => 'сколько стоит мой заказ?'],
            ['role' => 'assistant', 'content' => $first->text, 'tools' => [['name' => 'show_orders', 'outcome' => 'shown', 'arguments' => $first->shown[0]->arguments]]],
        ];
        $this->readerFails = true;
        $this->runner(Sse::of("TALK\nПожалуйста!"))->run('consultant', $history, 'спасибо', $client, new RecordingListener());

        $outside = [
            'запросы к модели' => json_encode($this->sent, \JSON_UNESCAPED_UNICODE),
            'журнал вызовов' => json_encode($this->f->rows(), \JSON_UNESCAPED_UNICODE),
            'лог' => implode("\n", $this->logged),
            'событие хода' => serialize(array_map(static fn (TurnFinished $e): array => [$e->result->text, $e->result->shown], $this->events)),
        ];
        foreach ($outside as $where => $haystack) {
            self::assertStringNotContainsString('МЕТКА-5521', (string) $haystack, \sprintf('Принцип 11: значение попало в %s.', $where));
        }
        self::assertStringContainsString('{\"fact\":\"order_total\"}', (string) $outside['запросы к модели'], 'Модель помнит, какой факт была вызвана назвать, а не значение');
        self::assertNull($this->events[0]->result->shown[0]->widget->caption);
    }

    public function testFailingReaderKeepsCardAndWritesToLogWithoutItsMessage(): void
    {
        $this->readerFails = true;
        $result = $this->runner(Sse::of('', tools: [['name' => 'show_orders', 'arguments' => '{"fact":"order_total","public_answer":""}']]))
            ->run('consultant', [], 'сколько стоит мой заказ?', Subject::person('17'), new RecordingListener());

        self::assertSame('orders', $result->shown[0]->widget->type, 'Карточка показана, хотя фраза не получилась');
        self::assertNull($result->shown[0]->widget->caption);
        self::assertStringContainsString('Факт «order_total» карточки «show_orders» не получен', implode("\n", $this->logged));
    }

    public function testReplayRebuildsPhraseAlsoOverEarlierCard(): void
    {
        $toolbox = $this->toolbox();
        $skill = $this->f->skills->get('consultant');
        $client = Subject::person('17');
        $args = ['fact' => 'eta'];

        $live = $toolbox->replay($skill, 'show_orders', $client, [], false, $args);
        self::assertSame('Заказ приедет через 3 дня', $live?->caption);
        self::assertSame('Заказ приедет через 3 дня', $toolbox->payload('show_orders', $live)['caption']);

        $earlier = $toolbox->replay($skill, 'show_orders', $client, [], true, $args);
        self::assertSame('earlier', $earlier?->type);
        self::assertSame('Заказ приедет через 3 дня', $earlier->caption, 'Ответ прежнего вопроса остаётся в ленте');

        self::assertNull($toolbox->replay($skill, 'show_orders', $client, [], false, ['fact' => 'balance_of_world'])?->caption, 'Чужие аргументы из старой истории отбрасываются');
        self::assertNull($toolbox->replay($skill, 'show_orders', Subject::guest('g'), [], true, $args)?->caption, 'Гостю фраза не собирается');
    }

    public function testUnclearOrderGivesChoiceAndNamedOrderGivesPhraseAtOnce(): void
    {
        $client = Subject::person('17', 'client-17');
        $point = '{"fact":"pickup_point","public_answer":""}';

        $unclear = $this->runner(Sse::of('', tools: [['name' => 'show_orders', 'arguments' => $point]]))->run('consultant', [], 'где мой заказ', $client, new RecordingListener());
        $widget = $unclear->shown[0]->widget;
        self::assertSame('Наушники — Северный; Ноутбук — Заречный', $widget->caption, 'Клиент без выбора видит итог');
        self::assertSame(['pickup_point', 'По какому заказу?', ['O1', 'O2'], null], [$widget->choices['fact'], $widget->choices['prompt'], array_column($widget->choices['items'], 'id'), $widget->choices['chosen']]);
        self::assertSame([], $this->toolbox()->selectionMetadata($unclear->shown[0]), 'Выбора нет, сохранять нечего');

        $named = $this->runner(Sse::of('', tools: [['name' => 'show_orders', 'arguments' => $point]]))->run('consultant', [], 'где забрать ноутбук?', $client, new RecordingListener());
        self::assertSame(['Ноутбук — Заречный', 'O2'], [$named->shown[0]->widget->caption, $named->shown[0]->widget->choices['chosen']], 'Слова реплики указали на один заказ');
        self::assertSame(['fact_choices' => ['show_orders' => 'O2']], $this->toolbox()->selectionMetadata($named->shown[0]));
    }

    public function testClickChoosesWithoutModelAndReplayKeepsTheChoice(): void
    {
        $toolbox = $this->toolbox();
        $skill = $this->f->skills->get('consultant');
        $client = Subject::person('17');

        $clicked = $toolbox->choose($skill, 'show_orders', $client, 'pickup_point', 'O1');
        self::assertSame(['Наушники — Северный', 'O1'], [$clicked?->caption, $clicked?->choices['chosen']]);
        self::assertSame([], $this->sent, 'Клик обходится без модели');
        self::assertSame([['orders', 'pickup_point', '17', '', 'O1', null]], $this->asked);

        self::assertNull($toolbox->choose($skill, 'show_orders', $client, 'none', 'O1'));
        self::assertNull($toolbox->choose($skill, 'show_orders', $client, 'balance_of_world', 'O1'));
        self::assertNull($toolbox->choose($skill, 'show_missing', $client, 'pickup_point', 'O1'));

        $metadata = $toolbox->selectionMetadata(new Shown('show_orders', $clicked));
        $replayed = $toolbox->replay($skill, 'show_orders', $client, $metadata, false, ['fact' => 'pickup_point']);
        self::assertSame(['Наушники — Северный', 'O1'], [$replayed?->caption, $replayed?->choices['chosen']], 'После перезагрузки выбор тот же, реплики уже нет');
        $withoutChoice = $toolbox->replay($skill, 'show_orders', $client, [], false, ['fact' => 'pickup_point']);
        self::assertNull($withoutChoice?->choices['chosen'], 'Без сохранённого выбора — снова итог и варианты');

        self::assertNull($toolbox->choose($skill, 'show_orders', Subject::guest('g'), 'pickup_point', 'O1')?->caption, 'Гостю данные не показываются');

        // Прежняя карточка в ленте остаётся с фразой и вариантами: выбор работает в любом сообщении диалога.
        $earlier = $toolbox->replay($skill, 'show_orders', $client, $metadata, true, ['fact' => 'pickup_point']);
        self::assertSame(['earlier', 'Наушники — Северный', 'O1'], [$earlier?->type, $earlier?->caption, $earlier?->choices['chosen']]);
        self::assertSame(['O1', 'O2'], array_column($earlier->choices['items'], 'id'));
    }

    public function testEarlierChoiceOfTheDialogContinuesUntilTheWordsNameAnother(): void
    {
        $client = Subject::person('17', 'client-17');
        $point = '{"fact":"pickup_point","public_answer":""}';
        $previous = ['fact_choices' => ['show_orders' => 'O2']];
        $ask = function (string $said, array $previous) use ($client, $point): Shown {
            return $this->runner(Sse::of('', tools: [['name' => 'show_orders', 'arguments' => $point]]))
                ->run('consultant', [], $said, $client, new RecordingListener(), previousWidgets: $previous)->shown[0];
        };

        $follow = $ask('а где он лежит?', $previous);
        self::assertSame(['Ноутбук — Заречный', 'O2'], [$follow->widget->caption, $follow->widget->choices['chosen']], 'Реплика ничего не называет: продолжаем по прежнему выбору');
        self::assertSame(['orders', 'pickup_point', '17', 'а где он лежит?', null, 'O2'], $this->asked[array_key_last($this->asked)]);
        self::assertSame(['fact_choices' => ['show_orders' => 'O2']], $this->toolbox()->selectionMetadata($follow), 'Выбор переходит дальше по диалогу');

        $other = $ask('а наушники где?', $previous);
        self::assertSame(['Наушники — Северный', 'O1'], [$other->widget->caption, $other->widget->choices['chosen']], 'Слова реплики важнее прежнего выбора');

        $fresh = $ask('где мой заказ', []);
        self::assertNull($fresh->widget->choices['chosen'], 'В новом диалоге выбора нет: итог и варианты');

        $outside = json_encode([$this->sent, $this->f->rows(), $this->logged], \JSON_UNESCAPED_UNICODE);
        foreach (['O2', 'Заречный', 'fact_choices'] as $secret) {
            self::assertStringNotContainsString($secret, $outside, \sprintf('Принцип 11: «%s» ушло за пределы виджета.', $secret));
        }

        // Публичные карты и карточки без фактов прежний выбор не читают.
        $skill = $this->f->skills->get('consultant');
        $before = \count($this->asked);
        $this->toolbox()->replay($skill, 'show_orders', $client, [], false, ['fact' => 'pickup_point']);
        self::assertNull($this->asked[$before][5], 'Повторный показ не берёт прежний выбор диалога');
    }

    public function testChoiceLabelsAndIdsNeverLeaveTheWidget(): void
    {
        $client = Subject::person('17', 'client-17');
        $first = $this->runner(Sse::of('', tools: [['name' => 'show_orders', 'arguments' => '{"fact":"pickup_point","public_answer":""}']]))->run('consultant', [], 'где мой заказ', $client, new RecordingListener());
        $history = [
            ['role' => 'user', 'content' => 'где мой заказ'],
            ['role' => 'assistant', 'content' => '', 'tools' => [['name' => 'show_orders', 'outcome' => 'shown', 'arguments' => $first->shown[0]->arguments]]],
        ];
        $this->runner(Sse::of("TALK\nПожалуйста!"))->run('consultant', $history, 'спасибо', $client, new RecordingListener());
        $outside = json_encode([$this->sent, $this->f->rows(), $this->logged, array_map(static fn (TurnFinished $e): string => serialize($e->result->shown), $this->events)], \JSON_UNESCAPED_UNICODE);
        foreach (['Ноутбук · A-2', 'A-1', 'По какому заказу', '"O2"', 'Северный'] as $secret) {
            self::assertStringNotContainsString($secret, $outside, \sprintf('Принцип 11: «%s» попало за пределы виджета.', $secret));
        }
    }

    public function testDeclarationIsChecked(): void
    {
        foreach ([['none' => 'нельзя'], ['Total' => 'ключ латиницей в нижнем регистре'], ['order_total' => ' ']] as $facts) {
            try {
                new AsAiTool('show_orders', 'Заказы', 'Показать.', 'Смотрю', facts: $facts);
                self::fail('Негодное объявление факта принято: '.json_encode($facts, \JSON_UNESCAPED_UNICODE));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        new AsAiTool('show_pickup_points', 'Пункты выдачи', 'Показать.', 'Смотрю', guests: true, facts: ['order_total' => 'сколько платить']);
    }

    private function tool(): PersonalCardTool
    {
        $repository = new class implements PersonalCardRepository {
            public function read(string $card, string $owner): array
            {
                return ['orders' => [['number' => 'A-1', 'to_pay' => 48317]]];
            }
        };
        $facts = new class($this->asked, $this->readerFails) implements PersonalCardFacts {
            /** @param list<array{string, string, string, string, string|null, string|null}> $asked */
            public function __construct(private array &$asked, private bool &$fails)
            {
            }

            public function fact(string $card, string $fact, string $owner, string $said = '', ?string $choice = null, ?string $earlier = null): ?FactAnswer
            {
                $this->asked[] = [$card, $fact, $owner, $said, $choice, $earlier];
                if ($this->fails) {
                    throw new \RuntimeException('Нет клиента '.PersonalFactsTest::AMOUNT);
                }
                if ('pickup_point' === $fact) {
                    $all = [['id' => 'O1', 'label' => 'Наушники · A-1'], ['id' => 'O2', 'label' => 'Ноутбук · A-2']];
                    $chosen = $choice ?? match (true) {
                        str_contains(mb_strtolower($said), 'ноутбук') => 'O2',
                        str_contains(mb_strtolower($said), 'наушники') => 'O1',
                        default => $earlier,
                    };

                    return null === $chosen
                        ? new FactAnswer('Наушники — Северный; Ноутбук — Заречный', 'По какому заказу?', $all)
                        : new FactAnswer('O2' === $chosen ? 'Ноутбук — Заречный' : 'Наушники — Северный', 'По какому заказу?', $all, $chosen);
                }

                return match ($fact) {
                    'order_total' => new FactAnswer('Сумма заказа '.PersonalFactsTest::AMOUNT),
                    'eta' => new FactAnswer('Заказ приедет через 3 дня'),
                    default => null,
                };
            }
        };
        $logger = new class($this->logged) extends AbstractLogger {
            /** @param list<string> $lines */
            public function __construct(private array &$lines)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = strtr((string) $message, array_map(
                    static fn (mixed $v): string => \is_scalar($v) ? (string) $v : get_debug_type($v),
                    array_combine(array_map(static fn (string $k): string => '{'.$k.'}', array_keys($context)), $context),
                ));
            }
        };

        return new PersonalCardTool(
            new AsAiTool('show_orders', 'Мои заказы', 'Показать заказы.', 'Смотрю ваши заказы', facts: [
                'order_total' => 'сколько стоит заказ', 'eta' => 'когда привезут заказ', 'pickup_point' => 'в каком пункте выдачи заказ',
            ]),
            $repository, 'orders', 'orders', 'Заказы — в личном кабинете.', $facts, $logger,
        );
    }

    private function toolbox(): Toolbox
    {
        return new Toolbox([$this->tool()], $this->f->switch);
    }

    private function runner(string $stream): TurnRunner
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($stream): MockResponse {
            $this->sent[] = json_decode((string) $options['body'], true);

            return new MockResponse(GatewayFactory::inPieces($stream), ['http_code' => 200, 'response_headers' => ['content-type' => 'text/event-stream']]);
        });
        $events = new EventDispatcher();
        $events->addListener(TurnFinished::class, function (TurnFinished $event): void {
            $this->events[] = $event;
        });
        $knowledge = new FixedGrounding([new Evidence('articles:1#0', 'Как отследить заказ?', 'Отследить заказ можно в личном кабинете.')]);

        return new TurnRunner($this->f->skills, $this->f->settings, $this->f->gateway($http), [$knowledge], $events, null, $this->toolbox());
    }
}
