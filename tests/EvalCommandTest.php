<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use XDep\AiBundle\Command\EvalCommand;
use XDep\AiBundle\Image\Inspection;
use XDep\AiBundle\Tests\Support\GatewayFactory;
use XDep\AiBundle\Tests\Support\PhotoInspector;
use XDep\AiBundle\Tests\Support\Sse;
use XDep\AiBundle\Turn\TurnRunner;

/**
 * Прогон набора с фото: фото читаются относительно файла набора, после таблицы — блок «Фото», каждый ход — в --json.
 */
final class EvalCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/xdep-eval-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/photos', 0o777, true);
        copy(__DIR__.'/fixtures/images/one.jpg', $this->dir.'/photos/one.jpg');
        copy(__DIR__.'/fixtures/images/two.jpg', $this->dir.'/photos/two.jpg');
        file_put_contents($this->dir.'/set.php', <<<'PHP'
            <?php
            return [
                ['name' => 'два фото', 'text' => '', 'images' => ['photos/one.jpg', 'photos/two.jpg'], 'expect' => ['talk']],
                ['name' => 'без фото', 'text' => 'Привет', 'expect' => ['talk']],
            ];
            PHP);
    }

    protected function tearDown(): void
    {
        array_map('unlink', [...glob($this->dir.'/photos/*') ?: [], ...glob($this->dir.'/*.*') ?: []]);
        rmdir($this->dir.'/photos');
        rmdir($this->dir);
    }

    public function testPhotoCasesPrintVerdictsAndWriteEveryTurn(): void
    {
        $f = new GatewayFactory();
        $gateway = $f->gateway(new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            $body = json_decode((string) $options['body'], true);
            $reply = isset($body['response_format'])
                ? Sse::of('{"images":[{"kind":"object","quality":"good","items":1,"xdep_sensitive":false},{"kind":"object","quality":"good","items":2,"xdep_sensitive":false}]}')
                : Sse::of('Вижу.');

            return new MockResponse($reply, ['response_headers' => ['content-type' => 'text/event-stream']]);
        }));
        $inspector = new PhotoInspector();
        $runner = new TurnRunner($f->skills, $f->settings, $gateway, journal: $f->journal, clock: $f->clock,
            inspection: new Inspection($gateway, new ServiceLocator(['item' => static fn (): PhotoInspector => $inspector]), ['item' => PhotoInspector::attribute()]));
        $tester = new CommandTester(new EvalCommand($runner, $f->skills, $this->dir, $f->journal, $f->admission));

        $code = $tester->execute(['skill' => 'photos', '--file' => $this->dir.'/set.php', '--runs' => '2', '--json' => $this->dir.'/turns.json']);

        $output = $tester->getDisplay();
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Фото:', $output);
        self::assertMatchesRegularExpression('/два фото · 1 · \d+ мс · test-vision · accepted \{"kind":"object","quality":"good","items":1\} · accepted \{"kind":"object","quality":"good","items":2\}/u', $output);
        self::assertStringNotContainsString('без фото · 1', $output, 'Случай без фото в блок «Фото» не попадает');
        $turns = json_decode((string) file_get_contents($this->dir.'/turns.json'), true);
        self::assertCount(4, $turns);
        self::assertSame(['case', 'run', 'outcome', 'turn_id', 'ms', 'model', 'images'], array_keys($turns[0]));
        self::assertSame('talk', $turns[0]['outcome']);
        self::assertSame(['accepted', 'accepted'], array_column($turns[0]['images'], 'verdict'));
        self::assertNull($turns[2]['model']);
        self::assertSame($turns[0]['turn_id'], $f->rows()[0]['turn_id'], 'По turn_id ход находится в журнале');
    }
}
