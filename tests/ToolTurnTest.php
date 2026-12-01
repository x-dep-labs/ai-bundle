<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use XDep\AiBundle\Grounding\AnswerRules;
use XDep\AiBundle\Grounding\Evidence;
use XDep\AiBundle\Guard\Classifier;
use XDep\AiBundle\Guard\Masker;
use XDep\AiBundle\Skill\SkillSettingsStore;
use XDep\AiBundle\State\AiSwitch;
use XDep\AiBundle\Tests\Support\BrokenTool;
use XDep\AiBundle\Tests\Support\CardsTool;
use XDep\AiBundle\Tests\Support\FixedGrounding;
use XDep\AiBundle\Tests\Support\GatewayFactory;
use XDep\AiBundle\Tests\Support\NewsTool;
use XDep\AiBundle\Tests\Support\OrderLookupTool;
use XDep\AiBundle\Tests\Support\PublicPickupPointsTool;
use XDep\AiBundle\Tests\Support\RecordingListener;
use XDep\AiBundle\Tests\Support\Sse;
use XDep\AiBundle\Tool\Shown;
use XDep\AiBundle\Tool\Toolbox;
use XDep\AiBundle\Tool\Widget;
use XDep\AiBundle\Turn\Subject;
use XDep\AiBundle\Turn\TurnFinished;
use XDep\AiBundle\Turn\TurnResult;
use XDep\AiBundle\Turn\TurnRunner;

/**
 * Ход с инструментом: модель выбирает, что показать, виджет уходит человеку, а модель из него не получает ничего.
 */
final class ToolTurnTest extends TestCase
{
    private GatewayFactory $f;
    private CardsTool $cards;
    private PublicPickupPointsTool $points;
    private OrderLookupTool $orders;
    /** @var list<array<string, mixed>> */
    private array $sent = [];
    /** @var list<string> */
    private array $logged = [];
    /** @var list<TurnFinished> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->f = new GatewayFactory();
        $this->cards = new CardsTool();
        $this->points = new PublicPickupPointsTool();
        $this->orders = new OrderLookupTool();
    }

    public function testModelPicksToolAndPersonGetsWidgetWhileModelGetsNothing(): void
    {
        $listener = new RecordingListener();
        $client = Subject::person('17', 'client-17');

        $result = $this->runner(Sse::of('', tools: ['show_cards']))->run('tooled', [], 'Покажите мои карты', $client, $listener);

        self::assertSame(TurnResult::ANSWERED, $result->status);
        self::assertSame('', $result->text, 'Текста нет: человек получил виджет');
        self::assertCount(1, $result->shown);
        self::assertSame(['show_cards', Shown::SHOWN], [$result->shown[0]->tool, $result->shown[0]->outcome()]);
        self::assertSame(['owner' => '17', 'number' => CardsTool::CANARY], $result->shown[0]->widget->data);
        self::assertSame([$client], $this->cards->askedBy, 'Чьи данные показать, инструмент узнал от проекта, а не от модели');

        self::assertSame(
            [['grounding:knowledge', 'Ищу в базе знаний'], ['thinking', 'Читаю найденное и готовлю ответ'], ['tool:show_cards', 'Смотрю ваши карты']],
            $listener->stages,
            'Пока виджет собирается, человек видит подпись шага',
        );
        self::assertSame('show_cards', $listener->widgets[0][0]);
        self::assertNotNull($result->firstTextMs, 'Виджет считается первым, что увидел человек');

        self::assertCount(1, $this->sent, 'Второго вызова модели нет: пересказывать ей нечего');
        self::assertSame(['show_cards', 'show_broken', 'show_news'], array_map(static fn (array $t): string => $t['function']['name'], $this->sent[0]['tools']));
        $schema = $this->sent[0]['tools'][0]['function']['parameters'];
        self::assertSame(['object', false, ['public_answer'], ['public_answer'], 'string'],
            [$schema['type'], $schema['additionalProperties'], $schema['required'], array_keys($schema['properties']), $schema['properties']['public_answer']['type']],
            'Интерфейс модели принимает публичный ответ. Параметры владельца в схеме отсутствуют.');
        self::assertSame([], $result->shown[0]->arguments);
        self::assertStringContainsString('5. Особый случай', $this->sent[0]['messages'][0]['content']);
        self::assertSame('client-17', $this->sent[0]['user'], 'Провайдеру уходит обезличенная метка, а не идентификатор');
        self::assertSame(3, (int) $this->f->rows()[0]['tools_count'], 'В журнале видно, сколько инструментов было предложено');
    }

    public function testRequestedWidgetRunsOnlyAvailableToolAndKeepsSubjectAndStream(): void
    {
        $runner = $this->runner('HANDOFF: no_answer');
        $listener = new RecordingListener();
        $result = $runner->run('tooled', [], 'Покажите мои карты', Subject::guest('g'), $listener, requestedTool: 'show_cards');
        self::assertSame([TurnResult::ANSWERED, 'requested_widget', null, Shown::SIGN_IN], [$result->status, $result->reason, $result->response, $result->shown[0]->outcome()]);
        self::assertSame([['tool:show_cards', 'Смотрю ваши карты']], $listener->stages);
        self::assertCount(1, $listener->widgets);
        self::assertNotNull($result->firstTextMs);
        self::assertCount(1, $this->events);
        self::assertSame([], $this->f->rows());
        self::assertSame([], $this->cards->askedBy);

        $cancel = $runner->run('tooled', [], 'Карты', Subject::person('17'), new RecordingListener(0), 'show_cards');
        self::assertSame([TurnResult::CANCELLED, []], [$cancel->status, $cancel->shown]);
        self::assertSame([], $this->sent);

        $this->f->switch->set(Toolbox::scope('show_cards'), false, 'пауза', 'тест');
        $fallback = $runner->run('tooled', [], 'Карты', requestedTool: 'show_cards');
        self::assertNotNull($fallback->response);
        self::assertSame([], $fallback->shown);
        $this->f->switch->set(AiSwitch::AI, false, 'пауза', 'тест');
        $off = $runner->run('tooled', [], 'Новости', requestedTool: 'show_news');
        self::assertSame(['ai_off', []], [$off->reason, $off->shown]);
        self::assertCount(1, $this->sent);
    }

    public function testRequestedWidgetRespectsClassifierAndOnlyBillsDecision(): void
    {
        $this->f = new GatewayFactory(['tools' => ['show_news'], 'grounding' => ['absent']]);
        $attack = true;
        $http = new MockHttpClient(static function (string $method, string $url) use (&$attack): MockResponse {
            self::assertStringEndsWith('/decisions', $url);
            $answer = ['answers' => ['attack' => ['noul' => $attack ? 1 : 0], 'topic' => ['choice' => 'on_topic']], 'usage' => ['cost_rub' => 0.008]];

            return new MockResponse(json_encode($answer, \JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['x-request-id' => 'decision']]);
        });
        $gateway = $this->f->gateway($http);
        $runner = new TurnRunner($this->f->skills, $this->f->settings, $gateway, toolbox: $this->toolbox(), classifier: new Classifier($gateway, 'test-judge', true, 0.2, 0.9, 0.9));
        $refused = $runner->run('consultant', [], 'Покажите новости', requestedTool: 'show_news');
        self::assertSame([TurnResult::REFUSED, 'attack', []], [$refused->status, $refused->reason, $refused->shown]);

        $attack = false;
        $result = $runner->run('consultant', [], 'Покажите новости', requestedTool: 'show_news');
        self::assertSame(['requested_widget', 'show_news'], [$result->reason, $result->shown[0]->tool]);
        self::assertSame(['classifier', 'classifier'], array_column($this->f->rows(), 'role'));
        self::assertSame(['attack', 'ok'], array_column($this->f->rows(), 'verdict'));
        self::assertSame([8000, 8000], array_map('intval', array_column($this->f->rows(), 'cost_micro_rub')));
    }

    public function testPublicToolReceivesOnlyValidatedModelArgumentsAndHistoryReferences(): void
    {
        $this->f = new GatewayFactory(['tools' => ['find_pickup_point', 'show_cards']]);
        $args = ['mode' => 'city', 'city' => 'Северный'];
        $call = ['name' => 'find_pickup_point', 'arguments' => json_encode($args, \JSON_UNESCAPED_UNICODE)];
        $runner = $this->runner(Sse::of('', tools: [$call]));
        $result = $runner->run('consultant', [], 'Где пункты выдачи в Северном?');
        self::assertSame($args, $result->shown[0]->arguments);
        self::assertSame($args, $result->shown[0]->widget->data);
        self::assertSame([], $this->events[0]->result->shown[0]->arguments);
        self::assertSame(['mode'], $this->sent[0]['tools'][0]['function']['parameters']['required']);
        $history = [
            ['role' => 'user', 'content' => 'Покажите пункты выдачи'],
            ['role' => 'assistant', 'content' => '', 'tools' => [
                ['name' => 'find_pickup_point', 'outcome' => Shown::SHOWN, 'arguments' => $args],
                ['name' => 'show_cards', 'outcome' => Shown::SIGN_IN, 'arguments' => ['owner' => CardsTool::CANARY]],
            ]],
        ];
        $runner->run('consultant', $history, 'А на улице Конева?');
        $replay = $this->sent[1]['messages'][2]['tool_calls'];
        self::assertSame($args, json_decode($replay[0]['function']['arguments'], true));
        self::assertSame('{}', $replay[1]['function']['arguments']);
        self::assertStringNotContainsString(CardsTool::CANARY, json_encode($this->sent[1]));

        unset($history[1]['tools'][0]['arguments'], $history[1]['tools'][1]);
        $this->inEvalRun(static fn () => $runner->rehearse('consultant', $history, 'А там?'));
        self::assertArrayNotHasKey('tool_calls', $this->sent[2]['messages'][2]);
        self::assertSame('public_menu', $this->toolbox()->show($this->f->skills->get('consultant'), 'find_pickup_point', Subject::guest())->type);
    }

    public function testParameterizedPublicCallReceivesOnlyMaskedUserMessagesInsideTheModelWindow(): void
    {
        $this->f = new GatewayFactory(['tools' => ['find_pickup_point', 'show_cards'], 'limits' => ['history_messages' => 4]]);
        $runner = $this->runner(Sse::of('', tools: [
            ['name' => 'find_pickup_point', 'arguments' => '{"mode":"nearest"}'], 'show_cards',
        ]));
        $history = [
            ['role' => 'user', 'content' => 'Старый город за окном'],
            ['role' => 'assistant', 'content' => 'Хорошо.'],
            ['role' => 'user', 'content' => 'Отвергнутый город', 'refusal' => 'attack'],
            ['role' => 'assistant', 'content' => 'Отказ.'],
            ['role' => 'user', 'content' => 'Я из Северного. Почта name@example.org'],
            ['role' => 'assistant', 'content' => 'Наверное, вам нужен Северный.'],
        ];
        $subject = Subject::person('17', 'eval');
        $this->inEvalRun(static fn () => $runner->rehearse('consultant', $history, 'Есть пункт выдачи рядом?', $subject));
        self::assertCount(2, $this->points->userMessages);
        self::assertStringContainsString('Северного', $this->points->userMessages[0]);
        self::assertStringNotContainsString('name@example.org', $this->points->userMessages[0]);
        self::assertSame('Есть пункт выдачи рядом?', $this->points->userMessages[1]);
        self::assertSame([], $this->cards->askedBy[0]->userMessages());
        self::assertSame([], $subject->userMessages());
    }

    public function testPublicToolHintIsMaskedBeforeItReachesTheModel(): void
    {
        $this->f = new GatewayFactory(['tools' => ['find_pickup_point', 'show_cards']]);
        $meta = (new \ReflectionClass(PublicPickupPointsTool::class))->getAttributes(\XDep\AiBundle\Tool\AsAiTool::class)[0]->newInstance();
        $subject = Subject::guest('guest-1')->withPublicToolHint('find_pickup_point', 'Открыты: Центральная 1. Звонить на +7 (900) 123-45-67 или name@example.org');

        $description = Toolbox::definitions(['find_pickup_point' => $meta], $subject)[0]['function']['description'];

        self::assertStringContainsString('Открыты: Центральная 1.', $description);
        self::assertStringContainsString('[телефон]', $description);
        self::assertStringContainsString('[почта]', $description);
        self::assertStringNotContainsString('123-45-67', $description);
        self::assertStringNotContainsString('name@example.org', $description);
    }

    public function testSubjectLabelWithFormatPersonalDataIsMaskedNotRejected(): void
    {
        // Метка приходит от проекта и уходит провайдеру и в журнал: форматные данные в ней заменяются, ход при этом не падает.
        foreach (['+7 (900) 123-45-67', 'name@example.org', 'клиент 89001234567'] as $label) {
            foreach ([Subject::guest($label), Subject::person('17', $label)] as $subject) {
                self::assertSame(Masker::mask($label), $subject->label);
                self::assertNotSame($label, $subject->label);
                self::assertStringNotContainsString('123', $subject->label);
                self::assertStringNotContainsString('example.org', $subject->label);
            }
        }
        // Обезличенные метки проходят без изменений: идентификатор сессии, хеш, пустая метка.
        self::assertSame('sess-4f9c2a71', Subject::guest('sess-4f9c2a71')->label);
        self::assertSame('', Subject::person('17')->label);
    }

    public function testUnrecognizedPublicInputAsksModelOnceAndPreservesOtherCards(): void
    {
        $this->f = new GatewayFactory(['tools' => ['find_pickup_point', 'show_cards']]);
        $call = ['name' => 'find_pickup_point', 'arguments' => '{"mode":"city","city":"Центральная"}'];
        $listener = new RecordingListener();
        $runner = $this->runner(Sse::of('', tools: [$call, 'show_cards']), Sse::of("TALK\nУточните, пожалуйста, город пункта выдачи."));
        $result = $runner->run('consultant', [], 'На Центральной и мои карты', Subject::person('17'), $listener);
        self::assertSame('tool_clarification', $result->reason);
        self::assertSame('Уточните, пожалуйста, город пункта выдачи.', $result->text);
        self::assertSame($result->text, $listener->all());
        self::assertSame(['show_cards'], array_column($result->shown, 'tool'));
        self::assertSame(['show_cards'], array_column($listener->widgets, 0));
        self::assertSame([['name' => 'find_pickup_point', 'arguments' => ['mode' => 'city', 'city' => 'Центральная'], 'field' => 'city']], $result->requestedInputs);
        self::assertSame([], $this->events[0]->result->requestedInputs);
        self::assertCount(2, $this->sent);
        $followup = $this->sent[1];
        self::assertSame('none', $followup['tool_choice']);
        self::assertSame(['system', 'user', 'assistant', 'tool'], array_column($followup['messages'], 'role'));
        self::assertSame($followup['messages'][2]['tool_calls'][0]['id'], $followup['messages'][3]['tool_call_id']);
        self::assertStringContainsString('city', $followup['messages'][3]['content']);
        self::assertStringNotContainsString(CardsTool::CANARY, json_encode($followup, \JSON_UNESCAPED_UNICODE));
        self::assertSame([$result->turnId, $result->turnId], array_column($this->f->rows(), 'turn_id'));
        self::assertSame(['cost_micro_rub' => 20000, 'cost_pending' => false], $this->f->journal->turnCost($result->turnId));
        self::assertSame(['cost_micro_rub' => 0, 'cost_pending' => false], $this->f->journal->turnCost('no-calls'));
    }

    public function testRepeatedToolCallDuringClarificationDoesNotLoopOrShowEmptyMap(): void
    {
        $this->f = new GatewayFactory(['tools' => ['find_pickup_point']]);
        $stream = Sse::of('', tools: [['name' => 'find_pickup_point', 'arguments' => '{"mode":"city"}']]);
        $r = $this->runner($stream, $stream)->run('consultant', [], 'Где сервис?');
        self::assertCount(2, $this->sent);
        self::assertSame([TurnResult::HANDOFF, 'bad_clarification', []], [$r->status, $r->reason, $r->shown]);
    }

    public function testMalformedCallsAndUnexpectedOwnerCannotOpenWidgets(): void
    {
        $this->f = new GatewayFactory(['tools' => ['find_pickup_point', 'show_cards']]);
        $calls = [];
        foreach (['[]', 'null', '', '{', '{}', '{"city":"Заречный"}', '{"mode":"employee"}', '{"mode":"city","city":["Южный"]}',
            '{"mode":"city","city":""}', '{"mode":"city","owner":"17"}', json_encode(['mode' => 'city', 'city' => str_repeat('я', 65)])] as $arguments) {
            $calls[] = ['name' => 'find_pickup_point', 'arguments' => $arguments];
        }
        $calls[] = ['name' => 'show_cards', 'arguments' => '{"owner":"other-client"}'];
        $calls[] = ['name' => 'show_cards', 'arguments' => '{"public_answer":"","owner":"other-client"}'];
        $result = $this->runner(Sse::of('', tools: $calls))->run('consultant', [], 'Где пункты выдачи?', Subject::person('17'));
        self::assertSame(TurnResult::FAILED, $result->status);
        self::assertSame([], $result->shown);
        self::assertSame([], $this->cards->askedBy);
    }

    public function testNextTurnRemembersThatWidgetWasShownButNotWhatWasInIt(): void
    {
        $history = [
            ['role' => 'user', 'content' => 'Покажите мои карты'],
            ['role' => 'assistant', 'content' => '', 'tools' => [['name' => 'show_cards', 'outcome' => Shown::SHOWN]]],
            ['role' => 'user', 'content' => 'Спасибо'],
            ['role' => 'assistant', 'content' => 'Пожалуйста!'],
        ];

        $this->runner("TALK\nЧем ещё помочь?")->run('tooled', $history, 'А новости?', Subject::person('17'));

        $messages = $this->sent[0]['messages'];
        self::assertSame(['system', 'user', 'assistant', 'tool', 'user', 'assistant', 'user'], array_column($messages, 'role'));
        self::assertNull($messages[2]['content']);
        self::assertSame('show_cards', $messages[2]['tool_calls'][0]['function']['name']);
        self::assertSame($messages[2]['tool_calls'][0]['id'], $messages[3]['tool_call_id']);
        self::assertSame('Показано человеку.', $messages[3]['content'], 'Ни данных, ни их количества');
        self::assertStringNotContainsString(CardsTool::CANARY, json_encode($this->sent, \JSON_UNESCAPED_UNICODE));
    }

    public function testRemovedToolInHistoryBecomesPlainNote(): void
    {
        $history = [
            ['role' => 'user', 'content' => 'Покажите мои отзывы'],
            ['role' => 'assistant', 'content' => '', 'tools' => [['name' => 'show_reviews', 'outcome' => Shown::SHOWN]]],
        ];

        $this->runner("TALK\nЧем помочь?")->run('tooled', $history, 'Привет', Subject::person('17'));

        self::assertSame(['system', 'user', 'assistant', 'user'], array_column($this->sent[0]['messages'], 'role'));
        self::assertSame('Человеку показана карточка с его данными.', $this->sent[0]['messages'][2]['content'], 'Вызов инструмента, которого модели не предлагают, провайдер не примет');
    }

    public function testAnswerFromKnowledgeAndWidgetComeTogether(): void
    {
        $listener = new RecordingListener();

        $result = $this->runner(Sse::of("SOURCES: 1\nОтследить заказ можно в личном кабинете.", tools: ['show_cards']))
            ->run('tooled', [], 'Как отследить заказ и что с моими картами?', Subject::person('17'), $listener);

        self::assertSame(TurnResult::ANSWERED, $result->status);
        self::assertSame('Отследить заказ можно в личном кабинете.', $result->text);
        self::assertSame(['articles:1#0'], array_map(static fn (Evidence $e): string => $e->ref, $result->sources));
        self::assertCount(1, $result->shown);
        self::assertSame('Отследить заказ можно в личном кабинете.', $listener->all());
    }

    public function testPersonWhoDidNotIntroduceThemselvesGetsSignInFormInsteadOfData(): void
    {
        $result = $this->runner(Sse::of('', tools: ['show_cards', 'show_news']))->run('tooled', [], 'Покажите мои карты и новости', Subject::guest('guest-1'));

        self::assertSame([], $this->cards->askedBy, 'Инструмент с данными человека для гостя не вызывался');
        self::assertSame([Shown::SIGN_IN, Shown::SHOWN], array_map(static fn (Shown $s): string => $s->outcome(), $result->shown));
        self::assertSame(Widget::SIGN_IN, $result->shown[0]->widget->type);
        self::assertSame(['tool' => 'show_cards', 'title' => 'Мои карты'], $result->shown[0]->widget->data);
        self::assertSame('news', $result->shown[1]->widget->type, 'Виджет без данных о человеке гостю показан');
    }

    public function testHandoffWithToolCallGivesBothCardAndHandoff(): void
    {
        $listener = new RecordingListener();

        $result = $this->runner(Sse::of('HANDOFF: no_answer', tools: ['show_cards']))
            ->run('tooled', [], 'Покажите мои карты и скажите, какая по ним скидка', Subject::person('17'), $listener);

        self::assertSame([TurnResult::HANDOFF, 'no_answer', 'Передаю специалисту.'], [$result->status, $result->reason, $result->text]);
        self::assertCount(1, $result->shown, 'Карточку человек видит, а вопрос всё равно уходит специалисту');
        self::assertSame('show_cards', $listener->widgets[0][0]);
        self::assertSame('', $listener->all());

        // Модель после «передать специалисту» ещё и пишет: текст человеку не идёт, но вызова ответ дожидается.
        $result = $this->runner(Sse::of("HANDOFF: no_answer\nК сожалению, скидку я назвать не могу, это сделает специалист.", tools: ['show_cards']))
            ->run('tooled', [], 'Покажите мои карты и скажите, какая по ним скидка', Subject::person('17'), $listener = new RecordingListener());
        self::assertSame([TurnResult::HANDOFF, 'Передаю специалисту.', ''], [$result->status, $result->text, $listener->all()]);
        self::assertCount(1, $result->shown);
    }

    public function testUncheckedTextNeverComesWithWidget(): void
    {
        // Реплика без сведений с цифрами показу не подлежит, а виджет человек получает.
        $listener = new RecordingListener();
        $result = $this->runner(Sse::of("TALK\nУ вас 2 карты, смотрите ниже.", tools: ['show_cards']))->run('tooled', [], 'Мои карты', Subject::person('17'), $listener);

        self::assertSame(TurnResult::ANSWERED, $result->status);
        self::assertSame('', $result->text);
        self::assertSame('', $listener->all());
        self::assertCount(1, $result->shown);

        // Текст без служебной строки человеку не идёт, но ответ из-за него не обрывается: вызов приходит после текста.
        $listener = new RecordingListener();
        $result = $this->runner(Sse::of('Вот ваши карты, их две, номера такие-то и такие-то, а ещё вот что я о них думаю.', tools: ['show_cards']))
            ->run('tooled', [], 'Мои карты', Subject::person('17'), $listener);
        self::assertSame(TurnResult::ANSWERED, $result->status);
        self::assertSame(['', ''], [$result->text, $listener->all()]);
        self::assertCount(1, $result->shown);
        self::assertFalse($result->response?->cancelled());

        // Тот же текст без вызова инструмента — передача специалисту, как у навыка без инструментов.
        $listener = new RecordingListener();
        $result = $this->runner('Вот ваши карты, их две, номера такие-то и такие-то.')->run('tooled', [], 'Мои карты', Subject::person('17'), $listener);
        self::assertSame([TurnResult::HANDOFF, 'bad_verdict'], [$result->status, $result->reason]);
        self::assertSame([[], ''], [$result->shown, $listener->all()]);
    }

    public function testLongHiddenTextIsCutEvenWhenToolCallMightFollow(): void
    {
        // Короткое вступление перед вызовом терпим, длинный текст без служебной строки — нет: платить за него незачем.
        $long = str_repeat('Вот что я думаю о ваших картах и о жизни вообще. ', 30);
        $result = $this->runner(Sse::of($long, tools: ['show_cards']))->run('tooled', [], 'Мои карты', Subject::person('17'), $listener = new RecordingListener());

        self::assertSame([TurnResult::HANDOFF, 'bad_verdict', ''], [$result->status, $result->reason, $listener->all()]);
        self::assertTrue($result->response?->cancelled(), 'Ответ оборван, а не дочитан до предела токенов');
        self::assertLessThan(mb_strlen($long) / 2, mb_strlen((string) $result->response?->text));
        self::assertSame([], $result->shown);

        // То же после «передать специалисту» и в реплике без сведений.
        foreach (["HANDOFF: no_answer\n".$long => 'no_answer', "TALK\n".$long => 'ungrounded'] as $reply => $reason) {
            $result = $this->runner(Sse::of($reply, tools: ['show_cards']))->run('tooled', [], 'Мои карты', Subject::person('17'));
            self::assertSame([TurnResult::HANDOFF, $reason, true, []], [$result->status, $result->reason, $result->response?->cancelled(), $result->shown]);
        }
    }

    public function testShortRemarkMayComeWithWidget(): void
    {
        $listener = new RecordingListener();

        $result = $this->runner(Sse::of("TALK\nСейчас покажу.", tools: ['show_cards']))->run('tooled', [], 'Мои карты', Subject::person('17'), $listener);

        self::assertSame([TurnResult::ANSWERED, 'Сейчас покажу.'], [$result->status, $result->text]);
        self::assertSame('Сейчас покажу.', $listener->all());
        self::assertCount(1, $result->shown);
    }

    public function testStoppedAnswerDoesNotRunTool(): void
    {
        $result = $this->runner(Sse::of("SOURCES: 1\nОтследить заказ можно в личном кабинете, указав номер заказа.", 5, ['show_cards']))
            ->run('tooled', [], 'Как отследить заказ и что с картами?', Subject::person('17'), new RecordingListener(stopAfterChunks: 2));

        self::assertSame(TurnResult::CANCELLED, $result->status);
        self::assertSame([], $result->shown);
        self::assertSame([], $this->cards->askedBy);
    }

    public function testBrokenToolGivesNoticeAndKeepsItsErrorTextOutOfLogs(): void
    {
        $result = $this->runner(Sse::of('', tools: ['show_broken']))->run('tooled', [], 'Покажите', Subject::person('17'));

        self::assertSame(TurnResult::ANSWERED, $result->status);
        self::assertSame(Shown::UNAVAILABLE, $result->shown[0]->outcome());
        self::assertSame('Не получилось показать эти данные. Попробуйте чуть позже.', $result->shown[0]->widget->fallback);
        self::assertCount(1, $this->logged);
        self::assertStringContainsString('show_broken', $this->logged[0]);
        self::assertStringContainsString('RuntimeException', $this->logged[0]);
        self::assertStringNotContainsString(CardsTool::CANARY, $this->logged[0], 'В тексте ошибки инструмента могут быть данные человека');
    }

    public function testSwitchedOffToolIsNeitherOfferedNorShown(): void
    {
        $this->f->switch->set(Toolbox::scope('show_cards'), false, 'проверка', 'тест');

        $result = $this->runner(Sse::of('', tools: ['show_cards']))->run('tooled', [], 'Мои карты', Subject::person('17'));

        self::assertSame(['show_broken', 'show_news'], array_map(static fn (array $t): string => $t['function']['name'], $this->sent[0]['tools']));
        self::assertSame([TurnResult::FAILED, 'empty_reply'], [$result->status, $result->reason], 'Вызов того, чего модели не предлагали, не исполняется');
        self::assertSame([], $this->cards->askedBy);

        // Повторный показ истории идёт тем же путём и получает тот же отказ.
        $widget = $this->toolbox()->show($this->f->skills->get('tooled'), 'show_cards', Subject::person('17'));
        self::assertSame(Widget::UNAVAILABLE, $widget?->type);
        self::assertSame([], $this->cards->askedBy);
    }

    public function testAnswerRulesMatchTheToolsOfferedToTheModel(): void
    {
        $skill = $this->f->skills->get('tooled');
        $subject = Subject::person('17');
        $runner = $this->runner("TALK\nЧем могу помочь?");
        $runner->run($skill->key, [], 'Здравствуйте!', $subject);

        self::assertNotEmpty($this->sent[0]['tools']);
        self::assertSame($skill->prompt."\n\n".AnswerRules::rules(true), $this->sent[0]['messages'][0]['content']);
        self::assertStringContainsString('по правилу 5', $this->sent[0]['messages'][0]['content']);

        foreach ($skill->tools as $name) {
            $this->f->switch->set(Toolbox::scope($name), false, 'проверка', 'тест');
        }
        $runner->run($skill->key, [], 'Здравствуйте!', $subject);

        self::assertArrayNotHasKey('tools', $this->sent[1]);
        $prompt = $this->sent[1]['messages'][0]['content'];
        self::assertSame($skill->prompt."\n\n".AnswerRules::rules(), $prompt);
        self::assertStringContainsString('ответ нельзя получить из сведений.', $prompt);
        self::assertStringNotContainsString('правилу 5', $prompt);
        self::assertStringNotContainsString("\n5. ", $prompt);
    }

    public function testSwitchedOffAiHidesWidgetsOnRereadToo(): void
    {
        $toolbox = $this->toolbox();
        $skill = $this->f->skills->get('tooled');
        self::assertSame('cards', $toolbox->show($skill, 'show_cards', Subject::person('17'))?->type);

        $this->f->switch->set(AiSwitch::AI, false, 'проверка', 'тест');
        self::assertSame(Widget::UNAVAILABLE, $toolbox->show($skill, 'show_cards', Subject::person('17'))?->type);

        self::assertNull($toolbox->show($this->f->skills->get('consultant'), 'show_cards', Subject::person('17')), 'У навыка такого инструмента нет');
        self::assertNull($toolbox->show($skill, 'show_missing', Subject::person('17')), 'Назван в конфигурации, но в проекте его нет');
    }

    public function testSameToolCalledTwiceIsShownOnce(): void
    {
        $result = $this->runner(Sse::of('', tools: ['show_cards', 'show_cards']))->run('tooled', [], 'Мои карты', Subject::person('17'));

        self::assertCount(1, $result->shown);
        self::assertCount(1, $this->cards->askedBy);
    }

    public function testSubscribersGetOutcomeWithoutWidgetData(): void
    {
        $result = $this->runner(Sse::of('', tools: ['show_cards']))->run('tooled', [], 'Мои карты', Subject::person('17', 'client-17'));

        self::assertSame(CardsTool::CANARY, $result->shown[0]->widget->data['number'], 'Вызывающий код данные получает');
        self::assertCount(1, $this->events);
        self::assertSame('client-17', $this->events[0]->subject);
        self::assertSame('show_cards', $this->events[0]->result->shown[0]->tool);
        self::assertSame([], $this->events[0]->result->shown[0]->widget->data);
        self::assertStringNotContainsString(CardsTool::CANARY, serialize($this->events[0]->result->shown));
    }

    public function testModelCanAskForMissingToolInputWithoutShowingAWidget(): void
    {
        $listener = new RecordingListener();
        $question = 'В каком городе искать пункт выдачи?';
        $result = $this->runner("TALK\n".$question)->run('tooled', [], 'Пункт выдачи на Центральной', Subject::guest('g'), $listener);

        self::assertSame(TurnResult::ANSWERED, $result->status);
        self::assertSame($question, $result->text);
        self::assertSame($question, $listener->all());
        self::assertSame([], $result->sources);
        self::assertSame([], $listener->widgets);
        self::assertStringContainsString('уточняющий вопрос по правилу 5', $this->sent[0]['messages'][1]['content']);
    }

    public function testSkillWithoutKnowledgeCanShowWidgetsToo(): void
    {
        $result = $this->runner(Sse::of('Сейчас покажу.', tools: ['show_cards']))->run('free', [], 'Мои карты', Subject::person('17'));

        self::assertSame(TurnResult::ANSWERED, $result->status);
        self::assertSame('Сейчас покажу.', $result->text);
        self::assertCount(1, $result->shown);
        self::assertStringNotContainsString('Правила ответа', $this->sent[0]['messages'][0]['content']);
    }

    /**
     * Принцип 11: содержимое личной карточки и идентификатор владельца есть только в виджете. Их нет в запросах к модели,
     * в журнале вызовов, в логе и в событии хода, в том числе на следующем ходе, когда карточка уже в истории.
     */
    public function testP11PersonalDataStaysInsideTheWidget(): void
    {
        $owner = 'ВЛАДЕЛЕЦ-5519-СЕРЕБРО';
        $client = Subject::person($owner, 'client-p11');
        $first = $this->runner(Sse::of('', tools: ['show_cards']))->run('tooled', [], 'Покажите мои карты', $client, new RecordingListener());
        self::assertSame([$owner, CardsTool::CANARY], [$first->shown[0]->widget->data['owner'], $first->shown[0]->widget->data['number']], 'Проверка не пустая: данные в виджете есть');

        $history = [
            ['role' => 'user', 'content' => 'Покажите мои карты'],
            ['role' => 'assistant', 'content' => '', 'tools' => [['name' => 'show_cards', 'outcome' => Shown::SHOWN]]],
        ];
        $this->runner(Sse::of("TALK\nПожалуйста!"))->run('tooled', $history, 'Спасибо', $client, new RecordingListener());

        $outside = [
            'запросы к модели' => json_encode($this->sent, \JSON_UNESCAPED_UNICODE),
            'журнал вызовов' => json_encode($this->f->rows(), \JSON_UNESCAPED_UNICODE),
            'лог' => implode("\n", $this->logged),
            'событие хода' => serialize(array_map(static fn (TurnFinished $e): array => [$e->result->text, $e->result->shown], $this->events)),
        ];
        foreach ($outside as $where => $haystack) {
            foreach ([CardsTool::CANARY, $owner] as $canary) {
                self::assertStringNotContainsString($canary, (string) $haystack, \sprintf('Принцип 11: «%s» попало в %s.', $canary, $where));
            }
        }
    }

    /** Приём проекта: инструмент с параметрами для узнанного клиента сам проверяет Subject::known(). */
    public function testToolWithParametersForKnownClientChecksWhoAsksItself(): void
    {
        $this->f = new GatewayFactory(['tools' => ['find_order']]);
        $call = ['name' => 'find_order', 'arguments' => '{"order":"A-17"}'];

        $guest = $this->runner(Sse::of('', tools: [$call]))->run('consultant', [], 'Покажите заказ A-17', Subject::guest('guest-1'));
        self::assertSame([Shown::SIGN_IN, Widget::SIGN_IN], [$guest->shown[0]->outcome(), $guest->shown[0]->widget->type]);
        self::assertSame(['order' => 'A-17'], $guest->shown[0]->arguments, 'Параметры модели проверены схемой и дошли до инструмента');
        self::assertStringNotContainsString(OrderLookupTool::CANARY, json_encode($guest->shown[0]->widget->data, \JSON_UNESCAPED_UNICODE));

        $client = Subject::person('17', 'client-17');
        $known = $this->runner(Sse::of('', tools: [$call]))->run('consultant', [], 'Покажите заказ A-17', $client);
        self::assertSame([Shown::SHOWN, 'order'], [$known->shown[0]->outcome(), $known->shown[0]->widget->type]);
        self::assertSame(['owner' => '17', 'order' => 'A-17', 'total' => OrderLookupTool::CANARY], $known->shown[0]->widget->data);
        self::assertSame([false, true], array_map(static fn (Subject $s): bool => $s->known(), $this->orders->askedBy));

        self::assertStringNotContainsString(OrderLookupTool::CANARY, json_encode($this->sent, \JSON_UNESCAPED_UNICODE), 'Модель карточки не видит');
        self::assertStringNotContainsString(OrderLookupTool::CANARY, json_encode($this->events[1]->result->shown, \JSON_UNESCAPED_UNICODE), 'Подписчик получает исход без данных');
    }

    public function testToolNamesMustBeUnique(): void
    {
        $toolbox = new Toolbox([new CardsTool(), new CardsTool()], $this->f->switch);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('занято дважды');
        $toolbox->has('show_cards');
    }

    /** Прогон без человека допускается только внутри кампании под её меткой. */
    private function inEvalRun(\Closure $run): void
    {
        $this->f->admission->withEvalBudget('eval', 1_000_000, $run);
    }

    private function toolbox(): Toolbox
    {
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
                )).' '.json_encode(array_filter($context, \is_scalar(...)), \JSON_UNESCAPED_UNICODE);
            }
        };

        return new Toolbox([$this->cards, new BrokenTool(), new NewsTool(), $this->points, $this->orders], $this->f->switch, $logger);
    }

    private function runner(string $stream, ?string $second = null): TurnRunner
    {
        $stream = str_starts_with($stream, 'data: ') ? $stream : Sse::of($stream);
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($stream, $second): MockResponse {
            $this->sent[] = json_decode((string) $options['body'], true);
            $reply = $second && \count($this->sent) > 1 ? $second : $stream;

            return new MockResponse(GatewayFactory::inPieces($reply), ['http_code' => 200, 'response_headers' => ['content-type' => 'text/event-stream', 'x-request-id' => 'chat-test-1']]);
        });
        $events = new EventDispatcher();
        $events->addListener(TurnFinished::class, function (TurnFinished $event): void {
            $this->events[] = $event;
        });
        $knowledge = new FixedGrounding([new Evidence('articles:1#0', 'Как отследить заказ?', 'Отследить заказ можно в личном кабинете.')]);

        return new TurnRunner(
            $this->f->skills,
            new SkillSettingsStore($this->f->db, $this->f->models, $this->f->changes, $this->f->clock),
            $this->f->gateway($http), [$knowledge], $events, null, $this->toolbox(),
        );
    }
}
