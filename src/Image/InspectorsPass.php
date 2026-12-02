<?php

declare(strict_types=1);

namespace XDep\AiBundle\Image;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Собирает осмотры фото и проверяет навыки с фото при сборке контейнера: ошибка в настройке видна при выкладке,
 * а не на первом фото человека.
 *
 * @internal
 */
final class InspectorsPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $services = [];
        $attributes = [];
        $classes = [];
        foreach (array_keys($container->findTaggedServiceIds('xdep_ai.image_inspector')) as $id) {
            $class = (string) $container->getParameterBag()->resolveValue($container->getDefinition($id)->getClass());
            if (!is_a($class, ImageInspector::class, true)) {
                throw new \LogicException(\sprintf('Осмотр фото «%s» (%s) должен реализовать %s.', $id, $class, ImageInspector::class));
            }
            $attribute = (new \ReflectionClass($class))->getAttributes(AsImageInspector::class)[0]
                ?? throw new \LogicException(\sprintf('У сервиса «%s» есть тег осмотра фото, но нет атрибута %s.', $id, AsImageInspector::class));
            $meta = $attribute->newInstance();
            if (isset($classes[$meta->key])) {
                throw new \LogicException(\sprintf('Ключ осмотра фото «%s» занят дважды: %s и %s.', $meta->key, $classes[$meta->key], $class));
            }
            $classes[$meta->key] = $class;
            $services[$meta->key] = new Reference($id);
            $attributes[$meta->key] = new Definition(AsImageInspector::class, [$meta->key, $meta->instructions, $meta->schema]);
        }

        /** @var array<array-key, array{images?: array{inspector: string, model: string, max_per_message: int}|null, grounding?: list<string>}> $skills */
        $skills = $container->getParameter('xdep_ai.skills');
        /** @var array<string, array{roles?: list<string>, reasoning?: string|null, image_tokens?: int}> $models */
        $models = $container->getParameter('xdep_ai.models');
        foreach ($skills as $key => $skill) {
            $images = $skill['images'] ?? null;
            if (null === $images) {
                continue;
            }
            if (!isset($classes[$images['inspector']])) {
                throw new \LogicException(\sprintf('У навыка «%s» назван осмотр фото «%s», которого в проекте нет. Есть: %s.', $key, $images['inspector'], [] === $classes ? 'ни одного' : implode(', ', array_keys($classes))));
            }
            if ([] !== ($skill['grounding'] ?? [])) {
                throw new \LogicException(\sprintf('Навык «%s» не может одновременно принимать фото и отвечать по базе знаний (grounding).', $key));
            }
            $model = $models[$images['model']] ?? null;
            if (null === $model) {
                throw new \LogicException(\sprintf('Модели осмотра «%s» навыка «%s» нет в xdep_ai.models.', $images['model'], $key));
            }
            if (!\in_array('image', $model['roles'] ?? [], true)) {
                throw new \LogicException(\sprintf('У модели «%s» нет роли image: навык «%s» не может осматривать ею фото.', $images['model'], $key));
            }
            if (($model['image_tokens'] ?? 0) < 1) {
                throw new \LogicException(\sprintf('У модели «%s» не задан image_tokens: без него резерв не учтёт фото.', $images['model']));
            }
            if (!\in_array($model['reasoning'] ?? null, ['none', 'minimal'], true)) {
                throw new \LogicException(\sprintf('У модели осмотра «%s» рассуждения должны быть выключены: reasoning none или minimal.', $images['model']));
            }
        }

        $container->getDefinition(Inspection::class)
            ->replaceArgument(1, ServiceLocatorTagPass::register($container, $services))
            ->replaceArgument(2, $attributes);
    }
}
