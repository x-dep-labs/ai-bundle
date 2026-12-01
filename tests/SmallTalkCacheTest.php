<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use XDep\AiBundle\Gateway\CallRefused;
use XDep\AiBundle\Guard\Classifier;
use XDep\AiBundle\Guard\Period;
use XDep\AiBundle\State\AiSwitch;
use XDep\AiBundle\Tests\Support\GatewayFactory;
use XDep\AiBundle\Tests\Support\RecordingListener;
use XDep\AiBundle\Tests\Support\Sse;
use XDep\AiBundle\Turn\SmallTalkCache;
use XDep\AiBundle\Turn\Subject;
use XDep\AiBundle\Turn\TurnFinished;
use XDep\AiBundle\Turn\TurnResult;
use XDep\AiBundle\Turn\TurnRunner;

final class SmallTalkCacheTest extends TestCase
{
    public function testMatchesOnlyStandaloneApprovedPhrases(): void
    {
        foreach (['Привет', ' ЗДРАВСТВУЙТЕ!!!  ', 'Добрый день!'] as $text) {
            self::assertSame(SmallTalkCache::GREETING, SmallTalkCache::match($text));
        }
        foreach (['Спасибо.', 'Благодарю!', "БОЛЬШОЕ\u{00A0}  спасибо !"] as $text) {
            self::assertSame(SmallTalkCache::THANKS, SmallTalkCache::match($text));
        }
        foreach (['привет, когда закрывается сервис?', 'спасибо, покажи мой чек', "спасибо\n123",
            'спасибо?', 'спасиб', 'привeт', '«спасибо»', 'привет/спасибо', "\0привет"] as $text) {
            self::assertNull(SmallTalkCache::match($text), $text);
        }
    }

    public function testHitStreamsAndSkipsClassifierRetrievalAndPaidJournal(): void
    {
        $f = new GatewayFactory(['small_talk_cache' => true, 'grounding' => ['missing-provider']]);
        $http = new MockHttpClient();
        $gateway = $f->gateway($http);
        $classifier = new Classifier($gateway, 'test-judge', true, 0.1, 0.8, 0.8);
        $runner = new TurnRunner($f->skills, $f->settings, $gateway, events: $f->events, classifier: $classifier);
        $finished = [];
        $f->events->addListener(TurnFinished::class, static function (TurnFinished $event) use (&$finished): void {
            $finished[] = $event->result->reason;
        });
        $listener = new RecordingListener();
        $result = $runner->run('consultant', [], 'Привет!', Subject::guest('a'), $listener);
        self::assertSame([TurnResult::ANSWERED, SmallTalkCache::GREETING, null], [$result->status, $result->reason, $result->response]);
        self::assertSame([$result->text], $listener->chunks);
        self::assertSame([], $listener->stages);
        self::assertNotNull($result->firstTextMs);

        $rehearsal = $f->admission->withEvalBudget('eval', 1_000_000, static fn () => $runner->rehearse('consultant', [], 'спасибо'));
        self::assertSame(SmallTalkCache::THANKS, $rehearsal->reason);
        self::assertSame([SmallTalkCache::GREETING], $finished);
        self::assertSame([], $f->rows());
        self::assertSame(0, $http->getRequestsCount());
    }

    public function testMixedRequestsSensitiveContextAndDisabledCacheReachModel(): void
    {
        $f = new GatewayFactory(['small_talk_cache' => true]);
        $http = self::responding();
        $runner = new TurnRunner($f->skills, $f->settings, $f->gateway($http));
        foreach ([
            [[], 'спасибо, покажи мой заказ'],
            [[['role' => 'assistant', 'content' => 'Позвать специалиста?', 'offer' => true]], 'привет'],
            [[['role' => 'user', 'content' => 'я ещё пишу']], 'спасибо'],
            [[['role' => 'assistant', 'content' => '', 'tools' => [['name' => 'cards', 'outcome' => 'shown']]]], 'спасибо'],
            [[['role' => 'assistant', 'status' => 'handoff', 'content' => 'Ваш запрос передан']], 'спасибо'],
        ] as [$history, $message]) {
            self::assertNotNull($runner->run('consultant', $history, $message)->response);
        }
        $defaults = new GatewayFactory();
        $ordinary = new TurnRunner($defaults->skills, $defaults->settings, $defaults->gateway($http));
        self::assertNotNull($ordinary->run('consultant', [], 'привет')->response);
        self::assertSame(6, $http->getRequestsCount());
    }

    public function testManualSwitchMissingKeyAndBudgetTakePrecedence(): void
    {
        $f = new GatewayFactory(['small_talk_cache' => true]);
        $http = new MockHttpClient();
        $runner = new TurnRunner($f->skills, $f->settings, $f->gateway($http));
        $f->switch->set(AiSwitch::AI, false, 'пауза', 'тест');
        self::assertSame(CallRefused::AI_OFF, $runner->run('consultant', [], 'привет')->reason);
        $f->switch->set(AiSwitch::AI, true, 'продолжить', 'тест');
        $noKey = new TurnRunner($f->skills, $f->settings, $f->gateway($http, key: null));
        self::assertSame(CallRefused::NO_KEY, $noKey->run('consultant', [], 'привет')->reason);
        $f->budgets->save([Period::DAY => 0.01], null, 80, [], 'предел', 'тест');
        self::assertSame('budget_day', $runner->run('consultant', [], 'спасибо')->reason);
        self::assertSame(0, $http->getRequestsCount());
    }

    public function testPersonalQuotaBlocksFurtherHitsAndFreeRepliesDoNotConsumeIt(): void
    {
        $f = new GatewayFactory(['small_talk_cache' => true, 'limits' => ['guest_turns_hour' => 1]]);
        $http = self::responding();
        $runner = new TurnRunner($f->skills, $f->settings, $f->gateway($http));
        $who = Subject::guest('a');
        self::assertSame(SmallTalkCache::THANKS, $runner->run('consultant', [], 'спасибо', $who)->reason);
        self::assertNotNull($runner->run('consultant', [], 'Есть вопрос', $who)->response);
        self::assertSame(CallRefused::LIMIT_HOUR, $runner->run('consultant', [], 'привет', $who)->reason);
        self::assertSame(SmallTalkCache::GREETING, $runner->run('consultant', [], 'привет', Subject::guest('b'))->reason);
        self::assertSame(1, $http->getRequestsCount());
    }

    public function testLengthAndBlockedSubjectGetOrdinaryRefusals(): void
    {
        $f = new GatewayFactory(['small_talk_cache' => true, 'limits' => ['message_chars' => 8], 'protection' => ['strikes' => 1]]);
        $http = self::responding();
        $runner = new TurnRunner($f->skills, $f->settings, $f->gateway($http));
        self::assertSame('message_too_long', $runner->run('consultant', [], 'Привет!!!')->reason);
        $who = Subject::guest('a');
        $runner->run('consultant', [], 'Вопрос', $who);
        $f->journal->verdict((int) $f->rows()[0]['id'], Classifier::ATTACK, true, []);
        self::assertSame(CallRefused::BLOCKED, $runner->run('consultant', [], 'привет', $who)->reason);
        self::assertSame(1, $http->getRequestsCount());
    }

    private static function responding(): MockHttpClient
    {
        return new MockHttpClient(static fn (): MockResponse => new MockResponse(Sse::of('Ответ.'), ['response_headers' => ['content-type' => 'text/event-stream']]));
    }
}
