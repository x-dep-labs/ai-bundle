<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use XDep\AiBundle\Image\Inspection;
use XDep\AiBundle\Image\InspectorsPass;
use XDep\AiBundle\Tests\Support\CardsTool;
use XDep\AiBundle\Tests\Support\PhotoInspector;

/**
 * Ошибка в настройке фото останавливает сборку контейнера, а не первый ход с фото.
 */
final class InspectorsPassTest extends TestCase
{
    private const array VISION = ['roles' => ['image'], 'reasoning' => 'none', 'image_tokens' => 1200];

    public function testValidSetupRegistersTheInspector(): void
    {
        $container = $this->container(['photos' => ['images' => self::images()]], ['vision' => self::VISION]);

        (new InspectorsPass())->process($container);

        $attributes = $container->getDefinition(Inspection::class)->getArgument(2);
        self::assertSame(['item'], array_keys($attributes));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, string}> */
    public static function mistakes(): iterable
    {
        yield 'неизвестный осмотр' => [['images' => self::images('other')], self::VISION, 'назван осмотр фото «other», которого в проекте нет'];
        yield 'фото и база знаний' => [['images' => self::images(), 'grounding' => ['knowledge']], self::VISION, 'не может одновременно принимать фото и отвечать по базе знаний'];
        yield 'модель без роли image' => [['images' => self::images()], ['roles' => ['chat']] + self::VISION, 'нет роли image'];
        yield 'image_tokens = 0' => [['images' => self::images()], ['image_tokens' => 0] + self::VISION, 'не задан image_tokens'];
        yield 'reasoning: high' => [['images' => self::images()], ['reasoning' => 'high'] + self::VISION, 'рассуждения должны быть выключены'];
        yield 'reasoning: ~' => [['images' => self::images()], ['reasoning' => null] + self::VISION, 'рассуждения должны быть выключены'];
    }

    /**
     * @param array<string, mixed> $skill
     * @param array<string, mixed> $model
     */
    #[DataProvider('mistakes')]
    public function testMistakeStopsTheBuild(array $skill, array $model, string $message): void
    {
        $container = $this->container(['photos' => $skill], ['vision' => $model]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);
        (new InspectorsPass())->process($container);
    }

    public function testKeyCannotBeTakenTwice(): void
    {
        $container = $this->container([], []);
        $container->register('second', PhotoInspector::class)->addTag('xdep_ai.image_inspector');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Ключ осмотра фото «item» занят дважды');
        (new InspectorsPass())->process($container);
    }

    public function testInspectorMustImplementTheInterface(): void
    {
        $container = $this->container([], []);
        $container->register('wrong', CardsTool::class)->addTag('xdep_ai.image_inspector');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('должен реализовать');
        (new InspectorsPass())->process($container);
    }

    /** @return array{inspector: string, model: string, max_per_message: int} */
    private static function images(string $inspector = 'item'): array
    {
        return ['inspector' => $inspector, 'model' => 'vision', 'max_per_message' => 4];
    }

    /**
     * @param array<string, array<string, mixed>> $skills
     * @param array<string, array<string, mixed>> $models
     */
    private function container(array $skills, array $models): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('xdep_ai.skills', $skills);
        $container->setParameter('xdep_ai.models', $models);
        $container->register(Inspection::class, Inspection::class)->setArguments([null, null, []]);
        $container->register(PhotoInspector::class, PhotoInspector::class)->addTag('xdep_ai.image_inspector');

        return $container;
    }
}
