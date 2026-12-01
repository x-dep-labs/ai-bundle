<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tool;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Проверяет инструменты при сборке контейнера: имена не повторяются, и навыки называют только те, что есть.
 * Ошибка в конфигурации видна при выкладке, а не по тому, что модель перестала показывать виджет.
 *
 * @internal
 */
final class ToolsPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $classes = [];
        foreach (array_keys($container->findTaggedServiceIds('xdep_ai.tool')) as $id) {
            $class = $container->getParameterBag()->resolveValue($container->getDefinition($id)->getClass());
            if (PersonalCardTool::class === $class) {
                // Проверить ту же метаинформацию при сборке контейнера, до первого запроса к модели.
                $metadata = $container->getDefinition($id)->getArgument(0);
                $meta = new AsAiTool(...$container->getParameterBag()->resolveValue($metadata->getArguments()));
            } else {
                $attribute = (new \ReflectionClass($class))->getAttributes(AsAiTool::class)[0] ?? null;
                if (null === $attribute) {
                    throw new \LogicException(\sprintf('У сервиса «%s» есть тег инструмента, но нет атрибута %s.', $id, AsAiTool::class));
                }
                $meta = $attribute->newInstance();
                if ($meta->parameters->hasFields() && !is_a($class, ArgumentWidgetTool::class, true)) {
                    throw new \LogicException(\sprintf('Инструмент «%s» объявляет параметры, но не реализует %s.', $meta->name, ArgumentWidgetTool::class));
                }
            }
            $name = $meta->name;
            if (isset($classes[$name])) {
                throw new \LogicException(\sprintf('Имя инструмента «%s» занято дважды: %s и %s.', $name, $classes[$name], $class));
            }
            $classes[$name] = $class;
        }

        /** @var array<array-key, array{tools?: array<array-key, string>}> $skills параметр задаёт сам модуль из своей конфигурации */
        $skills = $container->getParameter('xdep_ai.skills');
        foreach ($skills as $key => $skill) {
            foreach ($skill['tools'] ?? [] as $name) {
                if (!isset($classes[$name])) {
                    throw new \LogicException(\sprintf('У навыка «%s» назван инструмент «%s», которого в проекте нет. Есть: %s.', $key, $name, [] === $classes ? 'ни одного' : implode(', ', array_keys($classes))));
                }
            }
        }
    }
}
