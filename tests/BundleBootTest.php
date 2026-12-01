<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Loader\PhpFileLoader;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use XDep\AiBundle\Gateway\AiTunnelAccount;
use XDep\AiBundle\Gateway\CallRefused;
use XDep\AiBundle\Gateway\ChatRequest;
use XDep\AiBundle\Gateway\ModelGatewayInterface;
use XDep\AiBundle\Journal\CostReconciler;
use XDep\AiBundle\Skill\SkillRegistry;
use XDep\AiBundle\Tests\Support\TestDatabase;
use XDep\AiBundle\Turn\TurnRunner;
use XDep\AiBundle\XDepAiBundle;

/**
 * Модуль собирается в приложении, где кроме него есть только Symfony и Doctrine.
 */
final class BundleBootTest extends TestCase
{
    private string $projectDir;
    private Kernel $kernel;
    private mixed $exceptionHandler;

    protected function setUp(): void
    {
        $this->exceptionHandler = self::exceptionHandler();
        $this->projectDir = sys_get_temp_dir().'/xdep-ai-bundle-'.bin2hex(random_bytes(4));
        $this->kernel = new class('test', true, $this->projectDir) extends Kernel implements CompilerPassInterface {
            public function __construct(string $environment, bool $debug, private readonly string $dir)
            {
                parent::__construct($environment, $debug);
            }

            public function registerBundles(): iterable
            {
                return [new FrameworkBundle(), new DoctrineBundle(), new DoctrineMigrationsBundle(), new XDepAiBundle()];
            }

            public function registerContainerConfiguration(LoaderInterface $loader): void
            {
                $loader->load(static function (ContainerBuilder $container): void {
                    $container->loadFromExtension('framework', [
                        'secret' => 'test', 'test' => true, 'http_method_override' => false,
                        'handle_all_throwables' => true, 'php_errors' => ['log' => true],
                    ]);
                    $container->loadFromExtension('doctrine', [
                        'dbal' => ['driver' => 'pdo_sqlite', 'memory' => true],
                        'orm' => [],
                    ]);
                    $container->loadFromExtension('xdep_ai', [
                        'models' => ['deepseek-v4.1-flash' => ['title' => 'DeepSeek', 'roles' => ['chat', 'image'], 'input_price' => 30, 'output_price' => 160]],
                        'skills' => [
                            'consultant' => ['title' => 'Консультант', 'prompt' => 'Ты консультант.', 'model' => 'deepseek-v4.1-flash'],
                            42 => ['title' => 'Тестовый навык', 'prompt' => 'Ты консультант.', 'model' => 'deepseek-v4.1-flash'],
                        ],
                    ]);
                });
            }

            public function process(ContainerBuilder $container): void
            {
                // Проект получает эти службы через конструктор. Тесту приходится брать их из контейнера напрямую.
                foreach ([TurnRunner::class, SkillRegistry::class, AiTunnelAccount::class, CostReconciler::class] as $id) {
                    $container->getDefinition($id)->setPublic(true);
                }
                $container->getAlias(ModelGatewayInterface::class)->setPublic(true);
            }

            public function getProjectDir(): string
            {
                return $this->dir;
            }
        };
        $this->kernel->boot();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        (new Filesystem())->remove($this->projectDir);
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

    public function testServicesAreWiredAndConfigKeepsModelNamesIntact(): void
    {
        $container = $this->kernel->getContainer();

        self::assertInstanceOf(TurnRunner::class, $container->get(TurnRunner::class));
        self::assertInstanceOf(CostReconciler::class, $container->get(CostReconciler::class));
        self::assertFalse($container->get(AiTunnelAccount::class)->hasKey(), 'Ключ не задан — модуль всё равно собирается');

        $skill = $container->get(SkillRegistry::class)->get('consultant');
        self::assertSame('deepseek-v4.1-flash', $skill->model, 'Дефисы и точки в имени модели не искажаются');
        self::assertSame(600, $skill->maxTokens);
        self::assertNotSame('', $skill->fallback);
    }

    public function testWithoutKeyGatewayRefusesInsteadOfCallingProvider(): void
    {
        $this->createTables();
        $gateway = $this->kernel->getContainer()->get(ModelGatewayInterface::class);

        try {
            $gateway->complete(new ChatRequest('consultant', 'deepseek-v4.1-flash', [['role' => 'user', 'content' => 'Привет']], 50, 'turn-1'));
            self::fail('Ожидался отказ.');
        } catch (CallRefused $refused) {
            self::assertSame(CallRefused::NO_KEY, $refused->reason);
        }
    }

    public function testAdminRoutesKeepConfiguredSkillIdentifiers(): void
    {
        $skill = $this->kernel->getContainer()->get(SkillRegistry::class)->get('42');
        self::assertSame('42', $skill->key);

        $loader = new PhpFileLoader(new FileLocator(\dirname(__DIR__).'/config'));
        $routes = $loader->load('routes.php');
        $context = new RequestContext();
        $generator = new UrlGenerator($routes, $context);
        $matcher = new UrlMatcher($routes, $context);

        foreach (['GET' => 'xdep_ai_admin_skill', 'POST' => 'xdep_ai_admin_skill_save'] as $method => $route) {
            $context->setMethod($method);
            $path = $generator->generate($route, ['key' => 'sales/estimate']);
            self::assertSame('/skills/sales/estimate', $path);
            self::assertSame('sales/estimate', $matcher->match($path)['key']);
            self::assertSame($route, $matcher->match($path)['_route']);
        }
    }

    public function testEntityMappingDescribesExactlyWhatMigrationCreates(): void
    {
        $em = $this->entityManager();
        $connection = $em->getConnection();

        $fromMigration = TestDatabase::schema($connection);
        $fromMapping = (new SchemaTool($em))->getSchemaFromMetadata($em->getMetadataFactory()->getAllMetadata());

        self::assertSame(
            ['xdep_ai_budget', 'xdep_ai_call', 'xdep_ai_change', 'xdep_ai_day', 'xdep_ai_message', 'xdep_ai_pardon', 'xdep_ai_skill_settings', 'xdep_ai_switch'],
            self::tableNames($fromMapping),
        );
        $diff = $connection->createSchemaManager()->createComparator()->compareSchemas($fromMigration, $fromMapping);
        self::assertTrue($diff->isEmpty(), 'Описание таблиц в сущностях разошлось с миграцией');
    }

    private function createTables(): void
    {
        $em = $this->entityManager();
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
    }

    private function entityManager(): EntityManagerInterface
    {
        return $this->kernel->getContainer()->get('doctrine')->getManager();
    }

    /**
     * @return list<string>
     */
    private static function tableNames(Schema $schema): array
    {
        $names = array_map(static fn ($table): string => $table->getName(), $schema->getTables());
        sort($names);

        return $names;
    }
}
