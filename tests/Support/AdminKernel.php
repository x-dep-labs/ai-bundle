<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests\Support;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\User\InMemoryUser;
use XDep\AiBundle\XDepAiBundle;

/**
 * Проект в миниатюре: вход по http_basic, сессия и CSRF, страницы настроек под /admin/ai.
 * admin — с ролью модуля, user — вошёл, но без роли.
 */
final class AdminKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $dir)
    {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new SecurityBundle(), new TwigBundle(), new DoctrineBundle(), new DoctrineMigrationsBundle(), new XDepAiBundle()];
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        // Отказы 401/403 — ожидаемый итог проверок, им не место в выводе теста.
        $container->services()->set('logger', NullLogger::class);
        $container->extension('framework', [
            'secret' => 'test', 'test' => true, 'http_method_override' => false, 'handle_all_throwables' => true,
            'php_errors' => ['log' => true], 'csrf_protection' => true,
            'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'],
        ]);
        $container->extension('security', [
            'password_hashers' => [InMemoryUser::class => 'plaintext'],
            'providers' => ['users' => ['memory' => ['users' => [
                'admin' => ['password' => 'a', 'roles' => ['ROLE_XDEP_AI_ADMIN']],
                'user' => ['password' => 'u', 'roles' => ['ROLE_USER']],
            ]]]],
            'firewalls' => ['main' => ['provider' => 'users', 'http_basic' => null, 'stateless' => false]],
        ]);
        $container->extension('twig', ['default_path' => $this->dir.'/templates']);
        $container->extension('doctrine', ['dbal' => ['url' => 'sqlite:///'.$this->dir.'/db.sqlite'], 'orm' => []]);
        $container->extension('xdep_ai', [
            'models' => ['test-model' => ['title' => 'Тестовая', 'roles' => ['chat'], 'input_price' => 10, 'output_price' => 100]],
            'skills' => ['consultant' => ['title' => 'Консультант', 'prompt' => 'Ты консультант.', 'model' => 'test-model']],
        ]);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('@XDepAiBundle/config/routes.php')->prefix('/admin/ai');
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }
}
