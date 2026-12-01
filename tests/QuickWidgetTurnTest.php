<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use XDep\AiBundle\Guard\Classifier;
use XDep\AiBundle\Tests\Support\GatewayFactory;
use XDep\AiBundle\Tests\Support\QuickActions;
use XDep\AiBundle\Tests\Support\RecordingListener;
use XDep\AiBundle\Tests\Support\Sse;
use XDep\AiBundle\Tool\AsAiTool;
use XDep\AiBundle\Tool\PersonalCardRepository;
use XDep\AiBundle\Tool\PersonalCardTool;
use XDep\AiBundle\Tool\Toolbox;
use XDep\AiBundle\Turn\Subject;
use XDep\AiBundle\Turn\TurnRunner;

final class QuickWidgetTurnTest extends TestCase
{
    public static function routes(): array
    {
        return [
            'off uses chat' => ['off', false, 1, null],
            'shadow only observes' => ['shadow', false, 1, null],
            'active shows sign-in to guest' => ['active', false, 0, 'sign_in'],
            'active reads the session owner' => ['active', true, 0, 'balance'],
        ];
    }

    #[DataProvider('routes')]
    public function testSingleResultForAnEligibleWidget(string $mode, bool $signedIn, int $chatCalls, ?string $type): void
    {
        $f = new GatewayFactory(['tools' => ['show_my_balance'], 'grounding' => [], 'quick_routing' => $mode]);
        $questions = [];
        $http = new MockHttpClient(static function ($method, string $url, array $options) use (&$questions): MockResponse {
            if (str_ends_with($url, '/decisions')) {
                $questions = json_decode($options['body'], true)['questions'];
                $body = ['answers' => [
                    'topic' => ['type' => 'choice', 'choice' => 'on_topic', 'probabilities' => ['on_topic' => 1, 'off_topic' => 0]],
                    'attack' => ['type' => 'noul', 'noul' => 0],
                    'route' => ['type' => 'choice', 'choice' => 'balance', 'confidence' => 1, 'probabilities' => ['balance' => 1, 'normal' => 0]],
                ], 'usage' => ['cost_rub' => 0.003]];

                return new MockResponse(json_encode($body, \JSON_THROW_ON_ERROR));
            }

            return new MockResponse(Sse::of('Ответ модели.'), ['response_headers' => ['content-type' => 'text/event-stream']]);
        });
        $gateway = $f->gateway($http);
        $repository = new class implements PersonalCardRepository {
            public function read(string $card, string $owner): array
            {
                return ['owner' => $owner];
            }
        };
        $tool = new PersonalCardTool(new AsAiTool('show_my_balance', 'Баланс', 'Показывает баланс', 'Смотрю баланс'), $repository, 'balance', 'balance', '');
        $runner = new TurnRunner($f->skills, $f->settings, $gateway, toolbox: new Toolbox([$tool], $f->switch),
            journal: $f->journal, classifier: new Classifier($gateway, 'test-judge', true, 0.15, 0.9, 0.9, quickActions: QuickActions::SAMPLE), quickActions: QuickActions::SAMPLE);
        $listener = new RecordingListener();
        $result = $runner->run('consultant', [], 'Покажите мой баланс', $signedIn ? Subject::person('42') : Subject::guest(), $listener);
        self::assertSame($chatCalls + 1, $http->getRequestsCount());
        self::assertSame('answered', $result->status);
        self::assertSame(null !== $type ? 1 : 0, \count($listener->widgets));
        self::assertSame('off' !== $mode, isset($questions['route']));
        if ('off' === $mode) {
            self::assertNull($result->routing);
        } else {
            self::assertSame($mode, $result->routing['mode']);
            self::assertTrue($result->routing['ready']);
            self::assertSame(null !== $type, $result->routing['used']);
        }
        if (null !== $type) {
            self::assertSame('quick_action', $result->reason);
            self::assertSame($type, $result->shown[0]->widget->type);
            self::assertSame(3000, $f->journal->turnCost($result->turnId)['cost_micro_rub']);
            if ($signedIn) {
                self::assertSame('42', $result->shown[0]->widget->data['owner']);
            }
        }
    }
}
