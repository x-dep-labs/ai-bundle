<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;
use XDep\AiBundle\State\ChangeLog;
use XDep\AiBundle\Tests\Support\AdminKernel;

/**
 * Перечисляющая проверка страниц настроек: каждый маршрут модуля, который появится, попадает сюда сам.
 * Без входа — 401, без роли — 403, изменение без CSRF-токена отклонено и ничего не меняет, чужой текст экранирован.
 */
final class AdminSecurityTest extends TestCase
{
    private const string CANARY = '<script>xdep_canary()</script>';

    private string $dir;
    private AdminKernel $kernel;
    private mixed $exceptionHandler;

    protected function setUp(): void
    {
        $this->exceptionHandler = self::exceptionHandler();
        $this->dir = sys_get_temp_dir().'/xdep-ai-admin-'.bin2hex(random_bytes(4));
        $this->kernel = new AdminKernel($this->dir);
        $this->kernel->boot();
        $em = $this->kernel->getContainer()->get('doctrine')->getManager();
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        (new Filesystem())->remove($this->dir);
        // symfony/error-handler до 7.4 ставит при загрузке ядра свой обработчик исключений и не снимает его.
        while (null !== self::exceptionHandler() && self::exceptionHandler() !== $this->exceptionHandler) {
            restore_exception_handler();
        }
    }

    private static function exceptionHandler(): mixed
    {
        $handler = set_exception_handler(null);
        restore_exception_handler();

        return $handler;
    }

    public function testModuleHasAdminRoutesToCheck(): void
    {
        self::assertGreaterThanOrEqual(10, \count($this->routes()), 'Перебор маршрутов нашёл страницы модуля');
    }

    public function testEveryRouteRequiresLogin(): void
    {
        foreach ($this->requests() as [$method, $path]) {
            self::assertSame(401, $this->statusOf($method, $path), "$method $path без входа");
        }
    }

    public function testEveryRouteRequiresTheModuleRole(): void
    {
        foreach ($this->requests() as [$method, $path]) {
            self::assertSame(403, $this->statusOf($method, $path, 'user:u'), "$method $path без роли модуля");
        }
    }

    public function testEveryChangingRouteRefusesWithoutCsrfTokenAndChangesNothing(): void
    {
        $before = $this->state();
        $changing = 0;
        foreach ($this->requests() as [$method, $path]) {
            if ('GET' === $method) {
                continue;
            }
            ++$changing;
            self::assertSame(403, $this->statusOf($method, $path, 'admin:a', ['_token' => 'чужой', 'reason' => 'проверка', 'enabled' => '0']), "$method $path без верного токена");
        }

        self::assertGreaterThan(0, $changing);
        self::assertSame($before, $this->state(), 'Отклонённые запросы не изменили таблицы модуля');
    }

    public function testForeignTextIsEscapedOnEveryPage(): void
    {
        (new ChangeLog($this->db(), new MockClock()))->add('ai', 'off', self::CANARY, self::CANARY);
        $query = ['reason' => self::CANARY, 'skill' => self::CANARY, 'subject' => self::CANARY, 'q' => self::CANARY, 'turn' => self::CANARY];
        $pages = 0;
        $shown = 0;
        foreach ($this->requests() as [$method, $path]) {
            if ('GET' !== $method) {
                continue;
            }
            $response = $this->kernel->handle(self::request($method, $path.'?'.http_build_query($query), 'admin:a'));
            if (200 !== $response->getStatusCode()) {
                continue;
            }
            ++$pages;
            self::assertStringNotContainsString('<script>xdep_canary', (string) $response->getContent(), "$path выводит чужой текст без экранирования");
            $shown += substr_count((string) $response->getContent(), '&lt;script&gt;xdep_canary');
        }

        self::assertGreaterThanOrEqual(3, $pages, 'Канарейку проверили на открывшихся страницах');
        self::assertGreaterThan(0, $shown, 'Канарейка дошла до страниц — экранированной');
    }

    /** @return array<string, Route> */
    private function routes(): array
    {
        $routes = $this->kernel->getContainer()->get('router')->getRouteCollection()->all();

        return array_filter($routes, static fn (Route $route, string $name): bool => str_starts_with($name, 'xdep_ai_'), \ARRAY_FILTER_USE_BOTH);
    }

    /** @return list<array{string, string}> */
    private function requests(): array
    {
        $requests = [];
        foreach ($this->routes() as $route) {
            $path = strtr($route->getPath(), ['{key}' => 'consultant', '{turnId}' => '01890000-0000-7000-8000-000000000000']);
            self::assertStringNotContainsString('{', $path, 'Для нового параметра маршрута нужен пример значения');
            foreach ($route->getMethods() ?: ['GET'] as $method) {
                $requests[] = [$method, $path];
            }
        }

        return $requests;
    }

    /** @param array<string, string> $body */
    private function statusOf(string $method, string $path, ?string $user = null, array $body = []): int
    {
        return $this->kernel->handle(self::request($method, $path, $user, $body))->getStatusCode();
    }

    /** @param array<string, string> $body */
    private static function request(string $method, string $path, ?string $user = null, array $body = []): Request
    {
        $server = null === $user ? [] : ['PHP_AUTH_USER' => explode(':', $user)[0], 'PHP_AUTH_PW' => explode(':', $user)[1]];

        return Request::create($path, $method, $body, [], [], $server);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function state(): array
    {
        $state = [];
        foreach ($this->db()->createSchemaManager()->listTableNames() as $table) {
            if (str_starts_with($table, 'xdep_ai_')) {
                $state[$table] = $this->db()->fetchAllAssociative('SELECT * FROM '.$table);
            }
        }

        return $state;
    }

    private function db(): Connection
    {
        return $this->kernel->getContainer()->get('doctrine')->getConnection();
    }
}
