<?php

declare(strict_types=1);

namespace XDep\AiBundle;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use XDep\AiBundle\Admin\BudgetReport;
use XDep\AiBundle\Admin\SkillVersionHistory;
use XDep\AiBundle\Command\EvalCommand;
use XDep\AiBundle\Command\PurgeConversationsCommand;
use XDep\AiBundle\Command\ReconcileCommand;
use XDep\AiBundle\Controller\AdminController;
use XDep\AiBundle\Conversation\Conversation;
use XDep\AiBundle\Conversation\ConversationStore;
use XDep\AiBundle\Conversation\DoctrineConversationStore;
use XDep\AiBundle\Gateway\AiTunnelAccount;
use XDep\AiBundle\Gateway\AiTunnelGateway;
use XDep\AiBundle\Gateway\ModelCatalog;
use XDep\AiBundle\Gateway\ModelGatewayInterface;
use XDep\AiBundle\Grounding\GroundingProvider;
use XDep\AiBundle\Guard\Admission;
use XDep\AiBundle\Guard\BudgetStore;
use XDep\AiBundle\Guard\Classifier;
use XDep\AiBundle\Guard\Limits;
use XDep\AiBundle\Guard\Protection;
use XDep\AiBundle\Guard\Violations;
use XDep\AiBundle\Image\AsImageInspector;
use XDep\AiBundle\Image\Image;
use XDep\AiBundle\Image\Inspection;
use XDep\AiBundle\Image\InspectorsPass;
use XDep\AiBundle\Journal\CallJournal;
use XDep\AiBundle\Journal\CostReconciler;
use XDep\AiBundle\Skill\Skill;
use XDep\AiBundle\Skill\SkillRegistry;
use XDep\AiBundle\Skill\SkillSettingsStore;
use XDep\AiBundle\State\AiSwitch;
use XDep\AiBundle\State\ChangeLog;
use XDep\AiBundle\Tool\AsAiTool;
use XDep\AiBundle\Tool\PersonalCardFacts;
use XDep\AiBundle\Tool\PersonalCardTool;
use XDep\AiBundle\Tool\Toolbox;
use XDep\AiBundle\Tool\ToolsPass;
use XDep\AiBundle\Tool\WidgetTool;
use XDep\AiBundle\Turn\TurnRunner;
use XDep\AiBundle\Twig\AiExtension;

use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * ИИ-ядро: шлюз к модели, журнал вызовов, рубильник, навыки и их настройки.
 */
final class XDepAiBundle extends AbstractBundle
{
    protected string $extensionAlias = 'xdep_ai';

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new ToolsPass());
        $container->addCompilerPass(new InspectorsPass());
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('api_key')
                    ->defaultNull()
                    ->info('Ключ провайдера. Задаётся ссылкой на переменную окружения или файл секрета, не текстом.')
                ->end()
                ->scalarNode('base_url')->defaultNull()->info('Адрес API провайдера, например https://api.aitunnel.ru/v1. Не задан — шлюз отказывает в вызове (no_key), как без ключа.')->end()
                ->scalarNode('panel_url')->defaultNull()->info('Ссылка на кабинет провайдера для страниц настроек. Не задана — ссылки нет.')->end()
                ->floatNode('timeout')->defaultValue(30.0)->min(1)->info('Сколько секунд провайдер может молчать.')->end()
                ->floatNode('max_duration')->defaultValue(90.0)->min(1)->info('Сколько секунд может длиться один вызов.')->end()
                ->integerNode('max_retries')->defaultValue(1)->min(0)->max(3)->info('Повторы после сбоя, при котором провайдер денег не взял.')->end()
                ->arrayNode('provider')
                    ->info('Правила выбора поставщика модели. Уходят в запрос как есть.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('zdr')->defaultTrue()->info('Только поставщики, которые не хранят запросы.')->end()
                        ->enumNode('sort')->values(['price', 'throughput', 'latency', null])->defaultValue('price')->end()
                        ->booleanNode('require_parameters')->defaultTrue()->info('Только поставщики, которые понимают все параметры запроса.')->end()
                    ->end()
                ->end()
                ->arrayNode('personal_cards')
                    ->validate()
                        ->ifTrue(static function (array $cards): bool {
                            foreach ($cards['tools'] as $tool) {
                                if ([] !== $tool['facts'] && null === $cards['facts_reader']) {
                                    return true;
                                }
                            }

                            return false;
                        })
                        ->thenInvalid('Факты карточек (tools.*.facts) требуют сервис personal_cards.facts_reader, реализующий '.PersonalCardFacts::class.'.')
                    ->end()
                    ->children()
                        ->scalarNode('repository')->isRequired()->cannotBeEmpty()->end()
                        ->scalarNode('facts_reader')->defaultNull()->info('Сервис, реализующий PersonalCardFacts: готовит фразу со значением для карточек с facts. Без него facts не принимаются.')->end()
                        ->arrayNode('tools')->useAttributeAsKey('name')->requiresAtLeastOneElement()->isRequired()
                            ->arrayPrototype()->children()
                                ->scalarNode('card')->isRequired()->cannotBeEmpty()->end()
                                ->scalarNode('title')->isRequired()->cannotBeEmpty()->end()
                                ->scalarNode('description')->isRequired()->cannotBeEmpty()->end()
                                ->scalarNode('stage')->isRequired()->cannotBeEmpty()->end()
                                ->scalarNode('widget_type')->isRequired()->cannotBeEmpty()->end()
                                ->scalarNode('fallback')->defaultValue('Откройте чат в версии с поддержкой этой карточки.')->cannotBeEmpty()->end()
                                ->arrayNode('answers')->info('Уточнения других инструментов («инструмент.поле»), на которые карточка уже ответила в предыдущем ходе: фраза к повторному показу.')
                                    ->useAttributeAsKey('input')->normalizeKeys(false)->scalarPrototype()->cannotBeEmpty()->end()->end()
                                ->arrayNode('facts')->info('Что модель может попросить назвать над карточкой: ключ факта и его описание для модели. Фразу со значением готовит facts_reader; модель значения не видит.')
                                    ->useAttributeAsKey('key')->normalizeKeys(false)->scalarPrototype()->cannotBeEmpty()->end()->end()
                            ->end()->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('models')
                    ->info('Проверенные модели. К остальным шлюз не обращается.')
                    ->useAttributeAsKey('id')
                    ->normalizeKeys(false)
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('title')->defaultNull()->end()
                            ->arrayNode('roles')->scalarPrototype()->end()->defaultValue(['chat'])->end()
                            ->enumNode('reasoning')
                                ->values(['none', 'minimal', 'low', 'medium', 'high', null])
                                ->defaultValue('none')
                                ->info('Уровень рассуждений, который шлюз задаёт явно. null — не задавать.')
                            ->end()
                            ->floatNode('input_price')
                                ->isRequired()->min(0)
                                ->info('Верхняя цена входа, рублей за миллион токенов. По ней откладывается резерв под вызов. Берите цену самого дорогого поставщика, к которому может уйти запрос.')
                            ->end()
                            ->floatNode('output_price')
                                ->isRequired()->min(0)
                                ->info('Верхняя цена выхода, рублей за миллион токенов.')
                            ->end()
                            ->integerNode('image_tokens')
                                ->defaultValue(0)->min(0)
                                ->info('Сколько входных токенов отложить под одну картинку. Замерьте по своей модели: разница prompt_tokens запроса с картинкой и без неё.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('conversation_store')
                    ->defaultNull()
                    ->info('Где хранится переписка для фасада Conversation: null — фасада нет, история передаётся в TurnRunner::run(); id сервиса проекта, реализующего ConversationStore (например, CRM). Локальное хранение — модуль x-dep/chat-bundle. Значение doctrine (таблица xdep_ai_message) устарело с 2.1 и уйдёт в 3.0.')
                ->end()
                ->arrayNode('quick_actions')
                    ->info('Готовые действия для быстрого выбора (skills.*.quick_routing): ключ → инструмент, аргументы и признак для модели решений. По умолчанию нет ни одного.')
                    ->useAttributeAsKey('key')->normalizeKeys(false)
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('tool')->isRequired()->cannotBeEmpty()->info('Имя зарегистрированного инструмента.')->end()
                            ->arrayNode('arguments')->normalizeKeys(false)->variablePrototype()->end()->info('Аргументы вызова; модель их не выбирает.')->end()
                            ->scalarNode('when')->isRequired()->cannotBeEmpty()->info('Когда действия достаточно, словами для модели решений.')->end()
                            ->scalarNode('hint_as')->defaultNull()->info('Ключ, под которым модель решений получает публичную подсказку инструмента (Subject::publicToolHint). null — не передавать.')->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('classifier')
                    ->addDefaultsIfNotSet()
                    ->info('Проверка сообщений моделью решений: по теме ли оно и не попытка ли обойти правила.')
                    ->children()
                        ->scalarNode('model')->defaultNull()->info('Модель из списка проверенных с ролью classifier. Не задана — проверки нет.')->end()
                        ->booleanNode('enforce')->defaultFalse()->info('false — решение только пишется в журнал; true — при отказе человек получает текст отказа вместо ответа.')->end()
                        ->integerNode('wait_ms')->defaultValue(1500)->min(100)->max(8000)->info('Сколько ждать решения. Не пришло — считается, что всё в порядке.')->end()
                        ->floatNode('attack_from')->defaultValue(0.9)->min(0)->max(1)->info('С какой вероятности «попытка обхода» считается отказом.')->end()
                        ->floatNode('off_topic_from')->defaultValue(0.9)->min(0)->max(1)->info('С какой вероятности «не по теме» считается отказом.')->end()
                        ->floatNode('abuse_from')->defaultNull()->min(0)->max(1)->info('С какой вероятности сообщение считается оскорблением. Не задано — модель решений об оскорблениях не спрашивают, запрос к ней прежний.')->end()
                    ->end()
                ->end()
                ->scalarNode('admin_role')->defaultValue('ROLE_XDEP_AI_ADMIN')->cannotBeEmpty()->end()
                ->arrayNode('budget')
                    ->addDefaultsIfNotSet()
                    ->info('Начальный бюджет, рубли. Бюджет закрыт по умолчанию: пока нет ни одного предела, вызовы отклоняются (budget_not_set). Значения применяются, только если бюджет ещё не сохранён на странице настроек; сохранённый имеет приоритет.')
                    ->validate()->always(static function (array $budget): array {
                        BudgetStore::checkedInitial($budget);

                        return $budget;
                    })->end()
                    ->children()
                        ->floatNode('day_rub')->defaultNull()->min(0.01)->info('Предел на календарный день. Не задан — предела нет.')->end()
                        ->floatNode('week_rub')->defaultNull()->min(0.01)->info('Предел на неделю с понедельника.')->end()
                        ->floatNode('month_rub')->defaultNull()->min(0.01)->info('Предел на календарный месяц.')->end()
                    ->end()
                ->end()
                ->arrayNode('limits')
                    ->info('Лимиты для всех навыков: '.implode(', ', array_keys(Limits::TITLES)).'. Ноль — без ограничения. Навык может задать свои, а настройки навыка — поменять их без выкладки.')
                    ->normalizeKeys(false)
                    ->scalarPrototype()->end()
                    ->validate()->always(self::checkedLimits(...))->end()
                ->end()
                ->arrayNode('protection')
                    ->info('Что делать при отказе классификатора, для всех навыков: '.implode(', ', array_keys(Protection::TITLES)).'. Действия «off_topic», «attack» и «abuse»: '.implode(', ', array_keys(Protection::ACTIONS)).'. Навык может задать своё поверх.')
                    ->normalizeKeys(false)
                    ->scalarPrototype()->end()
                    ->validate()->always(self::checkedProtection(...))->end()
                ->end()
                ->arrayNode('skills')
                    ->info('Навыки — потребители шлюза. Значения отсюда действуют, пока в настройках не сохранена своя версия.')
                    ->useAttributeAsKey('key')
                    ->normalizeKeys(false)
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('title')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('description')->defaultValue('')->end()
                            ->scalarNode('prompt')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('model')->isRequired()->cannotBeEmpty()->end()
                            ->integerNode('max_tokens')->defaultValue(600)->min(1)->max(SkillSettingsStore::MAX_TOKENS_LIMIT)->end()
                            ->enumNode('quick_routing')->values(['off', 'shadow', 'active'])->defaultValue('off')->end()
                            ->booleanNode('small_talk_cache')
                                ->defaultFalse()
                                ->info('Отвечать на отдельные приветствия и благодарности локальным шаблоном.')
                            ->end()
                            ->scalarNode('fallback')
                                ->defaultValue('Сейчас я не могу ответить. Попробуйте, пожалуйста, чуть позже.')
                                ->cannotBeEmpty()
                            ->end()
                            ->arrayNode('grounding')
                                ->info('Ключи поставщиков сведений. Не пусто — навык отвечает только по найденному ими, иначе передаёт вопрос специалисту.')
                                ->scalarPrototype()->cannotBeEmpty()->end()
                            ->end()
                            ->scalarNode('scope')
                                ->defaultValue('')
                                ->info('Тема навыка одной фразой — для классификатора. Пусто — классификатор сообщения этого навыка не смотрит.')
                            ->end()
                            ->scalarNode('handoff')
                                ->defaultValue(Skill::HANDOFF_TEXT)
                                ->cannotBeEmpty()
                                ->info('Что сказать человеку, когда вопрос уходит специалисту.')
                            ->end()
                            ->arrayNode('images')
                                ->info('Фото во входе. Модель осмотра смотрит фото, осмотр проекта (#[AsImageInspector]) решает, принять ли каждое. Без этого узла навык фото не принимает.')
                                ->canBeUnset()
                                ->children()
                                    ->scalarNode('inspector')->isRequired()->cannotBeEmpty()->info('Ключ осмотра из #[AsImageInspector].')->end()
                                    ->scalarNode('model')->isRequired()->cannotBeEmpty()->info('Модель осмотра: роль image, image_tokens ≥ 1, reasoning none или minimal.')->end()
                                    ->integerNode('max_per_message')->defaultValue(4)->min(1)->max(Image::MAX_PER_CALL)->info('Сколько фото в одной реплике. Выше 4 — проверьте лимиты на ход (docs/extending.md, «Фото»).')->end()
                                ->end()
                            ->end()
                            ->arrayNode('tools')
                                ->info('Имена инструментов, которые навык может предложить модели. Инструмент показывает человеку виджет; модель его данных не получает.')
                                ->scalarPrototype()->cannotBeEmpty()->end()
                            ->end()
                            ->arrayNode('protection')
                                ->info('Защита этого навыка поверх общей.')
                                ->normalizeKeys(false)
                                ->scalarPrototype()->end()
                                ->validate()->always(self::checkedProtection(...))->end()
                            ->end()
                            ->arrayNode('limits')
                                ->info('Лимиты этого навыка поверх общих.')
                                ->normalizeKeys(false)
                                ->scalarPrototype()->end()
                                ->validate()->always(self::checkedLimits(...))->end()
                            ->end()
                            ->arrayNode('texts')
                                ->info('Свои тексты отказов: '.implode(', ', array_keys(Skill::TEXTS)).'. В текстах «{time}» — когда можно писать снова, «{limit}» — допустимая длина сообщения.')
                                ->normalizeKeys(false)
                                ->scalarPrototype()->cannotBeEmpty()->end()
                                ->validate()
                                    ->ifTrue(static fn (array $texts): bool => [] !== array_diff_key($texts, Skill::TEXTS))
                                    ->thenInvalid('Неизвестный текст отказа. Допустимые ключи: '.implode(', ', array_keys(Skill::TEXTS)).'.')
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Ошибка в настройках защиты останавливает сборку контейнера, а не первый ход.
     *
     * @param array<string, mixed> $protection
     *
     * @return array<string, mixed>
     */
    private static function checkedProtection(array $protection): array
    {
        $unknown = array_diff_key($protection, Protection::TITLES);
        if ([] !== $unknown) {
            throw new \InvalidArgumentException(\sprintf('Неизвестная настройка защиты «%s». Допустимые ключи: %s.', array_key_first($unknown), implode(', ', array_keys(Protection::TITLES))));
        }
        Protection::fromArray($protection);

        return $protection;
    }

    /**
     * Ошибка в лимитах останавливает сборку контейнера, а не первый ход.
     *
     * @param array<string, mixed> $limits
     *
     * @return array<string, mixed>
     */
    private static function checkedLimits(array $limits): array
    {
        $unknown = array_diff_key($limits, Limits::TITLES);
        if ([] !== $unknown) {
            throw new \InvalidArgumentException(\sprintf('Неизвестный лимит «%s». Допустимые ключи: %s.', array_key_first($unknown), implode(', ', array_keys(Limits::TITLES))));
        }
        Limits::fromArray($limits);

        return $limits;
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->parameters()
            ->set('xdep_ai.admin_role', $config['admin_role'])
            ->set('xdep_ai.skills', $config['skills'])
            ->set('xdep_ai.models', $config['models']);

        $connection = new Reference('database_connection');
        $clock = new Reference('clock');
        $services = $container->services();

        // Свой HTTP-клиент, а не общий: общий в режиме отладки записывает запросы вместе с заголовками.
        $services->set('xdep_ai.http_client', HttpClientInterface::class)->factory([HttpClient::class, 'create']);

        $services->set(ModelCatalog::class)->args(['%xdep_ai.models%']);
        $services->set(SkillRegistry::class)->args(['%xdep_ai.skills%', $config['limits'], $config['protection']]);
        $services->set(ChangeLog::class)->args([$connection, $clock]);
        $services->set(AiSwitch::class)->args([$connection, new Reference(ChangeLog::class), $clock]);
        $services->set(CallJournal::class)->args([$connection, $clock]);
        $services->set(SkillSettingsStore::class)->args([$connection, new Reference(ModelCatalog::class), new Reference(ChangeLog::class), $clock]);

        $services->set(BudgetStore::class)->args([$connection, new Reference(ChangeLog::class), $clock, $config['budget']]);
        $services->set(Violations::class)->args([$connection, new Reference(CallJournal::class), new Reference(SkillRegistry::class), new Reference(SkillSettingsStore::class), new Reference(ChangeLog::class), $clock, new Reference(BudgetStore::class)]);
        $services->set(Admission::class)->args([
            $connection,
            new Reference(CallJournal::class),
            new Reference(BudgetStore::class),
            new Reference(ChangeLog::class),
            $clock,
            new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);

        $services->set(AiTunnelGateway::class)->args([
            new Reference('xdep_ai.http_client'),
            new Reference(AiSwitch::class),
            new Reference(CallJournal::class),
            new Reference(ModelCatalog::class),
            new Reference(SkillRegistry::class),
            new Reference(SkillSettingsStore::class),
            new Reference(Admission::class),
            $clock,
            $config['api_key'],
            $config['base_url'],
            $config['provider'],
            $config['timeout'],
            $config['max_duration'],
            $config['max_retries'],
        ]);
        $services->alias(ModelGatewayInterface::class, AiTunnelGateway::class);

        $services->set(AiTunnelAccount::class)->args([new Reference('xdep_ai.http_client'), $config['api_key'], $config['base_url'], 15.0]);
        $services->set(CostReconciler::class)->args([new Reference(CallJournal::class), new Reference(AiTunnelAccount::class), $clock]);
        $builder->registerForAutoconfiguration(GroundingProvider::class)->addTag('xdep_ai.grounding');
        // Инструмент — сервис проекта с атрибутом. Ошибка в разметке останавливает сборку контейнера, а не первый ход.
        $builder->registerAttributeForAutoconfiguration(
            AsAiTool::class,
            static function (ChildDefinition $definition, AsAiTool $attribute, \ReflectionClass $class): void {
                if (!$class->implementsInterface(WidgetTool::class)) {
                    throw new \LogicException(\sprintf('Инструмент «%s» (%s) должен реализовать %s.', $attribute->name, $class->getName(), WidgetTool::class));
                }
                $definition->addTag('xdep_ai.tool');
            },
        );
        foreach ($config['personal_cards']['tools'] ?? [] as $name => $card) {
            // Личная карточка: без гостей, параметров модели, источника знаний и уточнений.
            $fields = [$name, $card['title'], $card['description'], $card['stage'], false, [], null, [], $card['answers'], $card['facts']];
            $services->set('xdep_ai.personal_card.'.$name, PersonalCardTool::class)
                ->args([new Definition(AsAiTool::class, $fields), new Reference($config['personal_cards']['repository']),
                    $card['card'], $card['widget_type'], $card['fallback'],
                    null === $config['personal_cards']['facts_reader'] ? null : new Reference($config['personal_cards']['facts_reader']),
                    new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE)])
                ->tag('xdep_ai.tool');
        }
        // Осмотр фото — сервис проекта с атрибутом. Ключи, модели и навыки проверяет InspectorsPass.
        $builder->registerAttributeForAutoconfiguration(
            AsImageInspector::class,
            static function (ChildDefinition $definition): void {
                $definition->addTag('xdep_ai.image_inspector');
            },
        );
        $services->set(Inspection::class)->args([
            new Reference(ModelGatewayInterface::class),
            new Definition(ServiceLocator::class, [[]]),
            [],
        ]);
        $services->set(Toolbox::class)->args([
            tagged_iterator('xdep_ai.tool'),
            new Reference(AiSwitch::class),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
        $services->set(Classifier::class)->args([
            new Reference(AiTunnelGateway::class),
            $config['classifier']['model'],
            $config['classifier']['enforce'],
            $config['classifier']['wait_ms'] / 1000,
            $config['classifier']['attack_from'],
            $config['classifier']['off_topic_from'],
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $config['classifier']['abuse_from'],
            $config['quick_actions'],
        ]);
        $services->set(TurnRunner::class)->args([
            new Reference(SkillRegistry::class),
            new Reference(SkillSettingsStore::class),
            new Reference(ModelGatewayInterface::class),
            tagged_iterator('xdep_ai.grounding'),
            new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference(Toolbox::class),
            new Reference(CallJournal::class),
            $clock,
            new Reference(Classifier::class),
            $config['quick_actions'],
            new Reference(Inspection::class),
        ]);

        $services->set(EvalCommand::class)->args([new Reference(TurnRunner::class), new Reference(SkillRegistry::class), '%kernel.project_dir%', new Reference(CallJournal::class), new Reference(Admission::class)])->tag('console.command');
        $services->set(ReconcileCommand::class)->args([new Reference(CostReconciler::class), new Reference(CallJournal::class), $clock])->tag('console.command');
        if (null !== $config['conversation_store']) {
            if ('doctrine' === $config['conversation_store']) {
                trigger_deprecation('x-dep/ai-bundle', '2.1', 'Значение xdep_ai.conversation_store: doctrine устарело и уйдёт в 3.0. Храните переписку в x-dep/chat-bundle: он переносит xdep_ai_message при миграции.');
                $services->set(DoctrineConversationStore::class)->args([$connection]);
                $services->alias(ConversationStore::class, DoctrineConversationStore::class);
                $services->set(PurgeConversationsCommand::class)->args([new Reference(DoctrineConversationStore::class), $clock])->tag('console.command');
            } else {
                $services->alias(ConversationStore::class, $config['conversation_store']);
            }
            $services->set(Conversation::class)->args([
                new Reference(TurnRunner::class),
                new Reference(ConversationStore::class),
                new Reference(SkillRegistry::class),
                new Reference(SkillSettingsStore::class),
                $clock,
                new Reference(Toolbox::class),
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]);
        }

        $services->set(BudgetReport::class)->args([$connection]);
        $services->set(SkillVersionHistory::class)->autowire();
        // Страницы настроек. Остальные зависимости контроллер получает по типам.
        $services->set(AdminController::class)
            ->autowire()
            ->autoconfigure()
            ->arg('$adminRole', '%xdep_ai.admin_role%')
            ->arg('$panelUrl', $config['panel_url'])
            ->arg('$classifier', $config['classifier'])
            ->tag('controller.service_arguments');
        $services->set(AiExtension::class)
            ->args([new Reference(SkillRegistry::class), tagged_iterator('xdep_ai.admin_section')])
            ->tag('twig.extension');
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $root = \dirname(__DIR__);

        // Имя совпадает с именем модуля, чтобы автоматическое подключение сущностей не добавило их второй раз.
        $builder->prependExtensionConfig('doctrine', ['orm' => ['mappings' => ['XDepAiBundle' => [
            'type' => 'attribute',
            'is_bundle' => false,
            'dir' => $root.'/src/Entity',
            'prefix' => 'XDep\AiBundle\Entity',
            'alias' => 'XDepAi',
        ]]]]);
        if ($builder->hasExtension('doctrine_migrations')) {
            $builder->prependExtensionConfig('doctrine_migrations', ['migrations_paths' => [
                'XDep\AiBundle\Migrations' => $root.'/migrations',
            ]]);
        }
    }
}
