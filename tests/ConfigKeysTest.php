<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use XDep\AiBundle\Command\PurgeConversationsCommand;
use XDep\AiBundle\Conversation\Conversation;
use XDep\AiBundle\Conversation\ConversationStore;
use XDep\AiBundle\Conversation\DoctrineConversationStore;
use XDep\AiBundle\XDepAiBundle;

final class ConfigKeysTest extends TestCase
{
    /** Модуль всегда пользуется соединением Doctrine по умолчанию: ключа connection нет. */
    public function testConnectionKeyIsNotAnOption(): void
    {
        $tree = (new XDepAiBundle())->getContainerExtension()->getConfiguration([], new ContainerBuilder())->getConfigTreeBuilder()->buildTree();

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Unrecognized option "connection"');
        (new Processor())->process($tree, [['connection' => 'other']]);
    }

    /** Пустая конфигурация: модуль поднимается, ничего не хранит и никуда не ходит. */
    public function testEmptyConfigurationHasNoProviderNoQuickActionsAndNoConversationStore(): void
    {
        $container = self::container([]);

        self::assertFalse($container->has(Conversation::class), 'Без conversation_store фасада нет, модуль переписку не пишет');
        self::assertFalse($container->has(ConversationStore::class));
        self::assertFalse($container->has(PurgeConversationsCommand::class));
        $config = self::processed([]);
        self::assertNull($config['base_url']);
        self::assertNull($config['panel_url']);
        self::assertSame([], $config['quick_actions']);
        self::assertSame([], $config['models']);
        self::assertSame('xdep_ai', (new XDepAiBundle())->getContainerExtension()->getAlias());
    }

    #[IgnoreDeprecations]
    public function testDoctrineStoreBringsFacadeAndPurgeCommand(): void
    {
        $this->expectUserDeprecationMessage('Since x-dep/ai-bundle 2.1: Значение xdep_ai.conversation_store: doctrine устарело и уйдёт в 3.0. Храните переписку в x-dep/chat-bundle: он переносит xdep_ai_message при миграции.');
        $container = self::container(['conversation_store' => 'doctrine']);

        self::assertTrue($container->has(Conversation::class));
        self::assertSame(DoctrineConversationStore::class, (string) $container->getAlias(ConversationStore::class));
        self::assertTrue($container->getDefinition(PurgeConversationsCommand::class)->hasTag('console.command'));
    }

    public function testProjectStoreIsUsedByServiceId(): void
    {
        $container = self::container(['conversation_store' => 'app.crm_conversations']);

        self::assertSame('app.crm_conversations', (string) $container->getAlias(ConversationStore::class));
        self::assertFalse($container->has(DoctrineConversationStore::class));
        self::assertEquals(new Reference(ConversationStore::class), $container->getDefinition(Conversation::class)->getArgument(1));
    }

    /** @return array<string, mixed> */
    private static function processed(array $config): array
    {
        $tree = (new XDepAiBundle())->getContainerExtension()->getConfiguration([], new ContainerBuilder())->getConfigTreeBuilder()->buildTree();

        return (new Processor())->process($tree, [$config]);
    }

    private static function container(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension = (new XDepAiBundle())->getContainerExtension();
        $extension->load([$config], $container);

        return $container;
    }
}
