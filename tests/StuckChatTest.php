<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use XDep\AiBundle\Grounding\Evidence;
use XDep\AiBundle\Guard\Classifier;
use XDep\AiBundle\Tests\Support\FixedGrounding;
use XDep\AiBundle\Tests\Support\GatewayFactory;
use XDep\AiBundle\Tests\Support\RecordingListener;
use XDep\AiBundle\Tests\Support\Sse;
use XDep\AiBundle\Turn\Subject;
use XDep\AiBundle\Turn\TurnResult;
use XDep\AiBundle\Turn\TurnRunner;

/**
 * Чат топчется на месте: что видит человек после нескольких пустых реплик подряд и по какой реплике ищет модуль.
 */
final class StuckChatTest extends TestCase
{
    private GatewayFactory $f;
    private FixedGrounding $knowledge;
    private string $model = "TALK\nПонимаю ваше недовольство. Напишите, что случилось.";

    protected function setUp(): void
    {
        $this->f = new GatewayFactory(['grounding' => ['knowledge'], 'protection' => ['repeated_talk' => 2]]);
        $this->knowledge = new FixedGrounding([new Evidence('articles:1#0', 'Как отследить заказ?', 'Отследить заказ можно в личном кабинете.')]);
    }

    public function testSecondEmptyReplyInARowIsReplacedByOperatorOfferOnce(): void
    {
        $runner = $this->runner();
        $listener = new RecordingListener();

        $first = $runner->run('consultant', [], 'ваш сервис плохо работает', Subject::guest('guest-a'), $listener);
        self::assertSame([TurnResult::ANSWERED, 'talk', 'Понимаю ваше недовольство. Напишите, что случилось.'], [$first->status, $first->answer, $first->text]);

        $history = [
            ['role' => 'user', 'content' => 'ваш сервис плохо работает'],
            ['role' => 'assistant', 'content' => $first->text, 'answer' => 'talk'],
        ];
        $listener = new RecordingListener();
        $second = $runner->run('consultant', $history, 'всё равно плохо', Subject::guest('guest-a'), $listener);

        self::assertSame([TurnResult::REFUSED, 'repeated_talk', true, null], [$second->status, $second->reason, $second->offered, $second->answer]);
        self::assertStringContainsString('Подключить оператора', $second->text);
        self::assertSame('', $listener->all(), 'Пустая реплика человеку не показана: предложение занимает её место');

        $history[] = ['role' => 'user', 'content' => 'всё равно плохо', 'refusal' => null];
        $history[] = ['role' => 'assistant', 'content' => $second->text, 'offer' => true];
        $third = $runner->run('consultant', [...$history, ['role' => 'user', 'content' => 'нет'], ['role' => 'assistant', 'content' => 'Хорошо.', 'answer' => 'talk']], 'ну и ладно', Subject::guest('guest-a'), new RecordingListener());
        self::assertSame(TurnResult::ANSWERED, $third->status, 'Предложение делается один раз за диалог');
    }

    public function testClarifyingQuestionCountsAsEmptyAndAnswerBySourcesDoesNot(): void
    {
        $runner = $this->runner();
        $this->model = "TALK\nУточните, пожалуйста, какой заказ вас интересует?";
        $asked = $runner->run('consultant', [], 'не знаю', Subject::guest('guest-a'), new RecordingListener());
        self::assertSame([TurnResult::ANSWERED, 'talk'], [$asked->status, $asked->answer], 'Уточняющий вопрос тоже не ответ по делу');

        $this->model = "SOURCES: 1\nОтследить заказ можно в личном кабинете.";
        $history = [['role' => 'user', 'content' => 'привет'], ['role' => 'assistant', 'content' => 'Здравствуйте.', 'answer' => 'talk']];
        $sourced = $runner->run('consultant', $history, 'как отследить заказ', Subject::guest('guest-a'), new RecordingListener());
        self::assertSame([TurnResult::ANSWERED, 'sources'], [$sourced->status, $sourced->answer], 'Ответ по сведениям цепочку прерывает');

        $history = [...$history, ['role' => 'user', 'content' => 'как отследить заказ'], ['role' => 'assistant', 'content' => $sourced->text, 'answer' => 'sources']];
        $this->model = "TALK\nПонимаю.";
        $after = $runner->run('consultant', $history, 'плохо', Subject::guest('guest-a'), new RecordingListener());
        self::assertSame([TurnResult::ANSWERED, 'talk'], [$after->status, $after->answer], 'Прежняя пустая реплика до ответа по сведениям не считается');
    }

    public function testNothingChangesWhileSettingIsOffOrWithoutClassifier(): void
    {
        $this->f = new GatewayFactory(['grounding' => ['knowledge']]);
        $history = [['role' => 'user', 'content' => 'плохо'], ['role' => 'assistant', 'content' => 'Жаль.', 'answer' => 'talk']];
        $off = $this->runner()->run('consultant', $history, 'очень плохо', Subject::guest('guest-a'), new RecordingListener());
        self::assertSame(TurnResult::ANSWERED, $off->status, 'repeated_talk: 0 — как раньше');

        $this->f = new GatewayFactory(['grounding' => ['knowledge'], 'protection' => ['repeated_talk' => 2]]);
        $noClassifier = $this->runner(withClassifier: false)->run('consultant', $history, 'очень плохо', Subject::guest('guest-a'), new RecordingListener());
        self::assertSame(TurnResult::ANSWERED, $noClassifier->status, 'Без классификатора ответ человека на предложение разобрать некому');
    }

    public function testSearchUsesPreviousMessageOnlyWhenItWasAnsweredBySources(): void
    {
        $runner = $this->runner();
        $history = [
            ['role' => 'user', 'content' => 'как отследить заказ'], ['role' => 'assistant', 'content' => 'Так.', 'answer' => 'sources'],
            ['role' => 'user', 'content' => 'ваш сервис говно'], ['role' => 'assistant', 'content' => 'Жаль.', 'answer' => 'talk'],
        ];
        $runner->run('consultant', $history, 'говно', Subject::guest('guest-a'), new RecordingListener());
        self::assertSame(['как отследить заказ'], $this->knowledge->queries[0]->previous, 'Реплика, на которую ответили пустой репликой, в поиск не идёт');

        $legacy = [['role' => 'user', 'content' => 'ваш сервис говно'], ['role' => 'assistant', 'content' => 'Жаль.']];
        $runner->run('consultant', $legacy, 'говно', Subject::guest('guest-a'), new RecordingListener());
        self::assertSame(['ваш сервис говно'], $this->knowledge->queries[1]->previous, 'Без ключа answer — прежнее поведение');
    }

    private function runner(bool $withClassifier = true): TurnRunner
    {
        $gateway = $this->f->gateway(new MockHttpClient(function (string $method, string $url): MockResponse {
            if (str_ends_with($url, '/decisions')) {
                return new MockResponse((string) json_encode(['model' => 'test-judge-1', 'answers' => [
                    'attack' => ['type' => 'noul', 'noul' => 0.01],
                    'topic' => ['type' => 'choice', 'choice' => 'on_topic', 'confidence' => 0.9, 'probabilities' => ['on_topic' => 1.0, 'off_topic' => 0.0]],
                ], 'usage' => ['input_tokens' => 400, 'cost_rub' => 0.008]]), ['http_code' => 200]);
            }

            return new MockResponse(Sse::of($this->model), ['http_code' => 200, 'response_headers' => ['content-type' => 'text/event-stream']]);
        }));

        return new TurnRunner(
            $this->f->skills, $this->f->settings, $gateway, [$this->knowledge], journal: $this->f->journal, clock: $this->f->clock,
            classifier: $withClassifier ? new Classifier($gateway, 'test-judge', true, 1.0, 0.9, 0.9) : null,
        );
    }
}
