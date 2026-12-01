<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Типичные ошибки разработчиков бандлов, которые видны по исходникам. Номера — из таблицы ошибок
 * docs/bundle-development.md репозитория x-dep/ai-bundle. Файл одинаков в обоих модулях, кроме namespace.
 * Исключение вписывается в список с причиной — это видно на ревью.
 */
final class BundleConventionsTest extends TestCase
{
    private const string ROOT = __DIR__.'/..';

    /** Сервисы с autowire: контроллеры и классы, чьи зависимости — только службы модуля и Symfony. */
    private const array AUTOWIRE_ALLOWED = ['AdminController', 'SkillVersionHistory'];

    /** Где допустимо системное время: «файл» => причина. */
    private const array WALL_CLOCK_ALLOWED = [
        'src/Turn/TurnRunner.php' => 'часы — необязательная зависимость TurnRunner; без них день лимита считается по системному времени',
    ];

    /** Ошибка 4: сервисы регистрируются явно, без сканирования каталогов и без autowire «на всё». */
    public function testBundleRegistersServicesExplicitly(): void
    {
        $bundle = self::bundleSource();
        self::assertDoesNotMatchRegularExpression('/->load\(/', $bundle, 'Сканирование каталога регистрирует лишнее и делает сервисы неявными.');
        preg_match_all('/->set\((\w+)::class\)(?:(?!->set\().)*?->autowire\(\)/s', $bundle, $matches);
        self::assertSame([], array_values(array_diff($matches[1], self::AUTOWIRE_ALLOWED)), 'autowire у сервиса не из списка: зависимости должны быть видны в регистрации.');
    }

    /** Ошибка 5: корень конфигурации задан явно, а не выведен из имени класса (x_dep_ai). */
    public function testConfigurationAliasIsExplicit(): void
    {
        $composer = json_decode((string) file_get_contents(self::ROOT.'/composer.json'), true, flags: \JSON_THROW_ON_ERROR);
        $expected = 'xdep_'.str_replace('-bundle', '', explode('/', $composer['name'])[1]);
        self::assertMatchesRegularExpression('/protected string \$extensionAlias = \''.$expected.'\';/', self::bundleSource());
    }

    /** Ошибка 3: код модуля не достаёт службы из контейнера — только конструктор. */
    public function testCodeDoesNotPullServicesFromTheContainer(): void
    {
        self::assertSame([], self::linesMatching('src', '/(container|getContainer\(\))->get\(/'), 'Служба из контейнера по имени: зависимость скрыта, а служба должна быть публичной.');
    }

    /** Ошибка 14: маршруты подключает проект под своим адресом; модуль их не навязывает. */
    public function testBundleDoesNotImposeRoutes(): void
    {
        self::assertDoesNotMatchRegularExpression('/routing\.loader|prependExtensionConfig\(\'framework\'.*router/s', self::bundleSource());
    }

    /** Ошибка 18: пойманное исключение не пропадает молча — в блоке catch есть код или комментарий с причиной. */
    public function testNoSilentCatch(): void
    {
        $found = [];
        foreach (self::files('src') as $file) {
            $tokens = array_values(array_filter(\PhpToken::tokenize((string) file_get_contents($file)), static fn (\PhpToken $t): bool => !$t->is(\T_WHITESPACE)));
            foreach ($tokens as $i => $token) {
                if (!$token->is(\T_CATCH)) {
                    continue;
                }
                $j = $i;
                while (isset($tokens[$j]) && '{' !== $tokens[$j]->text) {
                    ++$j;
                }
                if ('}' === ($tokens[$j + 1]->text ?? '')) {
                    $found[] = self::relative($file).':'.$token->line;
                }
            }
        }

        self::assertSame([], $found, 'Пустой catch: запишите в лог, пробросьте или объясните комментарием, почему ошибку можно забыть.');
    }

    /** Ошибка 21: время — из ClockInterface, иначе сроки, лимиты и отчёты не проверить тестом. */
    public function testTimeComesFromTheClock(): void
    {
        $found = [];
        foreach (self::linesMatching('src', '/(?<![\w:>$])(?<!function )(time|date|mktime)\(|new \\\\?DateTime(Immutable)?\((\'now\')?\)|strtotime\(\'now\'\)/') as $hit) {
            if (!isset(self::WALL_CLOCK_ALLOWED[explode(':', $hit)[0]])) {
                $found[] = $hit;
            }
        }

        self::assertSame([], $found, 'Системное время в коде модуля: возьмите ClockInterface.');
    }

    /** Ошибка 29: бандл не делает работу при каждой загрузке ядра. */
    public function testBundleDoesNoWorkAtBoot(): void
    {
        self::assertDoesNotMatchRegularExpression('/function boot\(/', self::bundleSource());
    }

    /** Ошибка 23: тесты не ходят в сеть — только подставной HTTP-клиент. */
    public function testTestsDoNotUseRealHttpClients(): void
    {
        self::assertSame([], self::linesMatching('tests', '/HttpClient::create\(|new (Curl|Native|Amp)HttpClient\(/'));
    }

    private static function bundleSource(): string
    {
        $files = glob(self::ROOT.'/src/XDep*Bundle.php') ?: [];
        self::assertCount(1, $files);

        return (string) file_get_contents($files[0]);
    }

    /** @return list<string> «файл:строка» для каждого совпадения */
    private static function linesMatching(string $directory, string $pattern): array
    {
        $found = [];
        foreach (self::files($directory) as $file) {
            if (__FILE__ === realpath($file)) {
                continue;
            }
            foreach (file($file) ?: [] as $number => $line) {
                if (preg_match($pattern, $line)) {
                    $found[] = self::relative($file).':'.($number + 1);
                }
            }
        }

        return $found;
    }

    /** @return list<string> */
    private static function files(string $directory): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT.'/'.$directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ('php' === $file->getExtension()) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    private static function relative(string $file): string
    {
        return substr($file, \strlen(self::ROOT) + 1);
    }
}
