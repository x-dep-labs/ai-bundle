<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/**
 * Проверки модуля как модуля. Принципы и их номера — в docs/bundle-development.md репозитория x-dep/ai-bundle.
 * Файл одинаков в обоих модулях: всё, что зависит от модуля, читается из его composer.json.
 *
 * Снимки контракта обновляются так: XDEP_UPDATE_SNAPSHOTS=1 vendor/bin/phpunit --filter ModuleContractTest.
 */
final class ModuleContractTest extends TestCase
{
    private const string ROOT = __DIR__.'/..';
    private const string PUBLIC_API = self::ROOT.'/tests/fixtures/public-api.txt';
    private const string CONTRACT = self::ROOT.'/tests/fixtures/contract.txt';

    public function testP1CoreKnowsNothingAboutTheHost(): void
    {
        $found = [];
        foreach (self::sources() as $file => $tokens) {
            foreach ($tokens as $token) {
                if (!\is_array($token)) {
                    continue;
                }
                $hostName = \in_array($token[0], [\T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED], true) && str_starts_with(ltrim($token[1], '\\'), 'App\\');
                $hostLiteral = \T_CONSTANT_ENCAPSED_STRING === $token[0] && 1 === preg_match('/\bApp\\\\/', $token[1]);
                if ($hostName || $hostLiteral) {
                    $found[] = self::relative($file).':'.$token[2].' '.$token[1];
                }
            }
        }

        self::assertSame([], $found, 'Принцип 1: ядро не знает проект — ни классов App\\, ни типов и ключей проекта.');
    }

    public function testP2DependsOnlyOnRequiredPackages(): void
    {
        $allowed = self::allowedNamespaces();
        $found = [];
        foreach (self::sources() as $file => $tokens) {
            foreach (self::referencedNames($tokens) as [$name, $line]) {
                // Помощники тестов проекта (src/Test) опираются на PHPUnit из его require-dev.
                if (str_starts_with(self::relative($file), 'src/Test/') && str_starts_with($name, 'PHPUnit\\')) {
                    continue;
                }
                if (!self::allowed($name, $allowed)) {
                    $found[] = self::relative($file).':'.$line.' '.$name;
                }
            }
        }

        self::assertSame([], $found, 'Принцип 2: код модуля использует только свои классы, PHP и пакеты из require (вместе с их зависимостями).');
    }

    public function testP5PublicContractIsListedAndPortsAreNotForgotten(): void
    {
        $listed = self::publicApi();
        $missing = array_values(array_filter($listed, static fn (string $class): bool => !class_exists($class) && !interface_exists($class) && !enum_exists($class)));
        self::assertSame([], $missing, 'Принцип 5: в списке публичного контракта есть несуществующие типы.');

        $unlisted = [];
        foreach (self::classes() as $class) {
            $reflection = new \ReflectionClass($class);
            $port = $reflection->isInterface() || [] !== $reflection->getAttributes(\Attribute::class);
            $internal = str_contains((string) $reflection->getDocComment(), '@internal');
            if (\in_array($class, $listed, true) && $internal) {
                $unlisted[] = $class.' — в списке, но помечен @internal';
            } elseif ($port && !$internal && !\in_array($class, $listed, true)) {
                $unlisted[] = $class.' — интерфейс или атрибут не в списке';
            }
        }

        self::assertSame([], $unlisted, 'Принцип 5: каждый интерфейс и атрибут либо в tests/fixtures/public-api.txt, либо помечен @internal.');
    }

    public function testP6PublicContractMatchesSnapshot(): void
    {
        $actual = self::contract();
        if ('1' === getenv('XDEP_UPDATE_SNAPSHOTS')) {
            file_put_contents(self::CONTRACT, $actual);
        }

        self::assertSame(
            is_file(self::CONTRACT) ? file_get_contents(self::CONTRACT) : '',
            $actual,
            'Принцип 6: публичный контракт изменился. Обновите снимок (XDEP_UPDATE_SNAPSHOTS=1), запишите изменение в раздел «Версии» README и выберите номер версии.',
        );
    }

    public function testP8MigrationsAreReversibleAndOwnOnlyPrefixedTables(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $migrations = [];
        $files = glob(self::ROOT.'/migrations/Version*.php') ?: [];
        sort($files);
        foreach ($files as $file) {
            require_once $file;
            preg_match('/^namespace ([^;]+);/m', (string) file_get_contents($file), $namespace);
            $class = $namespace[1].'\\'.basename($file, '.php');
            $migrations[] = new $class($connection, new NullLogger());
        }
        self::assertNotSame([], $migrations);

        $up = static function (Schema $schema) use ($migrations): Schema {
            foreach ($migrations as $migration) {
                $migration->up($schema);
            }

            return $schema;
        };
        $platform = $connection->getDatabasePlatform();
        $once = $up(new Schema());
        $prefix = str_replace(['/', '-bundle', '-'], ['_', '', ''], self::composer()['name']).'_';
        $foreign = array_values(array_filter(array_map(static fn ($t): string => $t->getName(), $once->getTables()), static fn (string $name): bool => !str_starts_with($name, $prefix)));
        self::assertSame([], $foreign, \sprintf('Принцип 8: модуль владеет только таблицами с префиксом %s.', $prefix));

        $down = clone $once;
        foreach (array_reverse($migrations) as $migration) {
            $migration->down($down);
        }
        self::assertSame([], $down->getTables(), 'Принцип 8: откат всех миграций убирает все таблицы модуля.');
        self::assertSame($once->toSql($platform), $up($down)->toSql($platform), 'Принцип 8: после отката миграции снова дают ту же схему.');
    }

    /**
     * Сигнатуры публичных типов и дерево конфигурации: всё, на что опирается проект.
     */
    private static function contract(): string
    {
        $lines = [];
        foreach (self::publicApi() as $class) {
            $r = new \ReflectionClass($class);
            $kind = match (true) {
                $r->isInterface() => 'interface',
                $r->isEnum() => 'enum',
                $r->isTrait() => 'trait',
                default => trim(($r->isAbstract() ? 'abstract ' : '').($r->isFinal() ? 'final ' : '').($r->isReadOnly() ? 'readonly ' : '').'class'),
            };
            $parent = $r->getParentClass();
            // Чужие интерфейсы зависят от версии фреймворка в проекте: в снимок идут только свои.
            $interfaces = array_values(array_filter($r->getInterfaceNames(), static fn (string $i): bool => str_starts_with($i, self::ownNamespace())));
            sort($interfaces);
            $lines[] = $kind.' '.$class.($parent ? ' extends '.$parent->getName() : '').([] !== $interfaces ? ' implements '.implode(', ', $interfaces) : '');
            foreach ($r->getReflectionConstants(\ReflectionClassConstant::IS_PUBLIC) as $constant) {
                if ($constant->getDeclaringClass()->getName() === $class && !self::internal($constant)) {
                    $lines[] = '    const '.$constant->getName().' = '.self::export($constant->getValue());
                }
            }
            foreach ($r->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
                if ($property->getDeclaringClass()->getName() === $class && !self::internal($property)) {
                    $lines[] = '    '.($property->isStatic() ? 'static ' : '').($property->isReadOnly() ? 'readonly ' : '').self::type($property->getType(), $class).' $'.$property->getName();
                }
            }
            $methods = array_filter($r->getMethods(\ReflectionMethod::IS_PUBLIC), static fn (\ReflectionMethod $m): bool => $m->getDeclaringClass()->getName() === $class && !self::internal($m));
            usort($methods, static fn (\ReflectionMethod $a, \ReflectionMethod $b): int => $a->getName() <=> $b->getName());
            foreach ($methods as $method) {
                $parameters = array_map(static fn (\ReflectionParameter $p): string => trim(self::type($p->getType(), $class).' '.($p->isVariadic() ? '...' : '').'$'.$p->getName()
                    .($p->isDefaultValueAvailable() ? ' = '.self::export($p->getDefaultValue()) : '')), $method->getParameters());
                $lines[] = '    '.($method->isStatic() ? 'static ' : '').'function '.$method->getName().'('.implode(', ', $parameters).')'.($method->hasReturnType() ? ': '.self::type($method->getReturnType(), $class) : '');
            }
        }

        $bundle = self::bundleClass();
        $container = new ContainerBuilder(new ParameterBag(['kernel.debug' => false, 'kernel.environment' => 'prod', 'kernel.project_dir' => self::ROOT, 'kernel.build_dir' => sys_get_temp_dir()]));
        $extension = (new $bundle())->getContainerExtension();
        $lines[] = '';
        $lines[] = '# Конфигурация '.$extension->getAlias();
        self::configLines($extension->getConfiguration([], $container)->getConfigTreeBuilder()->buildTree(), '', $lines);

        return implode("\n", $lines)."\n";
    }

    /** Член помечен @internal в своём docblock: в публичный контракт он не входит. */
    private static function internal(\ReflectionClassConstant|\ReflectionProperty|\ReflectionMethod $member): bool
    {
        return str_contains((string) $member->getDocComment(), '@internal');
    }

    /** @param list<string> $lines */
    private static function configLines(NodeInterface $node, string $path, array &$lines): void
    {
        $path = '' === $path ? $node->getName() : $path.'.'.$node->getName();
        $type = (new \ReflectionClass($node))->getShortName();
        $traits = array_filter([
            $node->isRequired() ? 'required' : null,
            !$node instanceof ArrayNode && $node->hasDefaultValue() ? 'default '.self::export($node->getDefaultValue()) : null,
            $node instanceof BaseNode && $node->isDeprecated() ? 'deprecated' : null,
        ]);
        $lines[] = $path.': '.$type.([] !== $traits ? ' ('.implode(', ', $traits).')' : '');
        if ($node instanceof PrototypedArrayNode) {
            self::configLines($node->getPrototype(), $path, $lines);
        } elseif ($node instanceof ArrayNode) {
            foreach ($node->getChildren() as $child) {
                self::configLines($child, $path, $lines);
            }
        }
    }

    /** Версии PHP по-разному печатают self: в снимке всегда полное имя. */
    private static function type(?\ReflectionType $type, string $class): string
    {
        return (string) preg_replace('/(?<![\\\\\w])self\b/', $class, (string) $type);
    }

    private static function export(mixed $value): string
    {
        return match (true) {
            $value instanceof \UnitEnum => $value::class.'::'.$value->name,
            \is_object($value) => 'new '.$value::class,
            default => json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR),
        };
    }

    /** @return list<string> */
    private static function publicApi(): array
    {
        $lines = array_map(trim(...), file(self::PUBLIC_API, \FILE_IGNORE_NEW_LINES) ?: []);

        return array_values(array_filter($lines, static fn (string $line): bool => '' !== $line && !str_starts_with($line, '#')));
    }

    /** @return array<string, mixed> */
    private static function composer(): array
    {
        return json_decode((string) file_get_contents(self::ROOT.'/composer.json'), true, flags: \JSON_THROW_ON_ERROR);
    }

    private static function ownNamespace(): string
    {
        return (string) array_key_first(self::composer()['autoload']['psr-4']);
    }

    private static function bundleClass(): string
    {
        $files = glob(self::ROOT.'/src/*Bundle.php') ?: [];

        return self::ownNamespace().basename($files[0], '.php');
    }

    /** @return array<string, list<mixed>> */
    private static function sources(): array
    {
        $sources = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT.'/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ('php' === $file->getExtension()) {
                $sources[$file->getPathname()] = token_get_all((string) file_get_contents($file->getPathname()));
            }
        }
        ksort($sources);

        return $sources;
    }

    /** @return list<class-string> */
    private static function classes(): array
    {
        $classes = [];
        foreach (array_keys(self::sources()) as $file) {
            $class = self::ownNamespace().str_replace('/', '\\', substr($file, \strlen(self::ROOT.'/src/'), -4));
            if (class_exists($class) || interface_exists($class) || enum_exists($class) || trait_exists($class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    /**
     * Импорты файла и полные имена в коде.
     *
     * @param list<mixed> $tokens
     *
     * @return list<array{string, int}>
     */
    private static function referencedNames(array $tokens): array
    {
        $names = [];
        $depth = 0;
        foreach ($tokens as $i => $token) {
            if ('{' === $token || (\is_array($token) && \in_array($token[0], [\T_CURLY_OPEN, \T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                ++$depth;
            } elseif ('}' === $token) {
                --$depth;
            }
            if (!\is_array($token)) {
                continue;
            }
            if (\T_USE === $token[0] && 0 === $depth) {
                for ($j = $i + 1; isset($tokens[$j]) && ';' !== $tokens[$j]; ++$j) {
                    if (\is_array($tokens[$j]) && \in_array($tokens[$j][0], [\T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED], true)) {
                        $names[] = [ltrim($tokens[$j][1], '\\'), $tokens[$j][2]];
                        break;
                    }
                }
            } elseif (\T_NAME_FULLY_QUALIFIED === $token[0] && substr_count($token[1], '\\') > 1) {
                $names[] = [ltrim($token[1], '\\'), $token[2]];
            }
        }

        return $names;
    }

    /** @return list<string> */
    private static function allowedNamespaces(): array
    {
        // Список установленных пакетов берётся там, где лежит автозагрузчик, который сейчас работает: у модуля — его собственный vendor,
        // а когда тесты модуля прогоняет проект-потребитель, — vendor проекта (строгая проверка по пакетам из `require` модуля идёт в его собственном прогоне).
        $installed = json_decode((string) file_get_contents(\dirname((new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName()).'/installed.json'), true, flags: \JSON_THROW_ON_ERROR);
        $dev = $installed['dev-package-names'] ?? [];
        $allowed = [self::ownNamespace()];
        foreach ($installed['packages'] ?? $installed as $package) {
            if (\in_array($package['name'], $dev, true)) {
                continue;
            }
            foreach (['psr-4', 'psr-0'] as $standard) {
                array_push($allowed, ...array_filter(array_keys($package['autoload'][$standard] ?? []), static fn (string $ns): bool => '' !== $ns));
            }
        }

        return $allowed;
    }

    /** @param list<string> $allowed */
    private static function allowed(string $name, array $allowed): bool
    {
        foreach ($allowed as $namespace) {
            if (str_starts_with($name, $namespace)) {
                return true;
            }
        }
        // Пространства имён самого PHP: Random\, Dom\ и подобные.
        foreach ([$name, substr($name, 0, (int) strrpos($name, '\\'))] as $candidate) {
            if ((class_exists($candidate, false) || interface_exists($candidate, false) || enum_exists($candidate, false)) && (new \ReflectionClass($candidate))->isInternal()) {
                return true;
            }
        }

        return false;
    }

    private static function relative(string $file): string
    {
        return substr($file, \strlen(self::ROOT) + 1);
    }
}
