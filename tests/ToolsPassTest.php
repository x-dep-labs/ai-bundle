<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use XDep\AiBundle\Tests\Support\CardsTool;
use XDep\AiBundle\Tests\Support\NewsTool;
use XDep\AiBundle\Tool\ToolsPass;

/**
 * Ошибка в списке инструментов останавливает сборку контейнера.
 */
final class ToolsPassTest extends TestCase
{
    public function testSkillMayNameOnlyToolsThatExist(): void
    {
        $container = $this->container(['consultant' => ['tools' => ['show_cards', 'show_news']]], [CardsTool::class, NewsTool::class]);
        (new ToolsPass())->process($container);
        $this->addToAssertionCount(1);

        $container = $this->container(['consultant' => ['tools' => ['show_cards', 'show_orders']]], [CardsTool::class, NewsTool::class]);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('У навыка «consultant» назван инструмент «show_orders», которого в проекте нет. Есть: show_cards, show_news.');
        (new ToolsPass())->process($container);
    }

    public function testToolNameCannotBeTakenTwice(): void
    {
        $container = $this->container([], [CardsTool::class]);
        $container->register('second', CardsTool::class)->addTag('xdep_ai.tool');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Имя инструмента «show_cards» занято дважды');
        (new ToolsPass())->process($container);
    }

    /**
     * @param array<string, array<string, mixed>> $skills
     * @param list<class-string>                  $tools
     */
    private function container(array $skills, array $tools): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('xdep_ai.skills', $skills);
        foreach ($tools as $class) {
            $container->register($class, $class)->addTag('xdep_ai.tool');
        }

        return $container;
    }
}
