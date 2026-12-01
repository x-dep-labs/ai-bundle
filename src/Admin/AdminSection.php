<?php

declare(strict_types=1);

namespace XDep\AiBundle\Admin;

/**
 * Раздел в меню настроек ИИ, который добавляет другой модуль.
 *
 * Модуль объявляет сервис этого класса с тегом «xdep_ai.admin_section» и наследует свои страницы
 * от шаблона «@XDepAi/admin/layout.html.twig» — пункт меню появится на всех страницах настроек.
 */
final readonly class AdminSection
{
    /**
     * @param string       $route              имя маршрута, на который ведёт пункт меню
     * @param string       $prefix             начало имён маршрутов раздела: по нему пункт подсвечивается на своих страницах
     * @param list<string> $groundingProviders ключи поставщиков сведений, которыми управляют в этом разделе
     */
    public function __construct(
        public string $label,
        public string $route,
        public string $prefix,
        public array $groundingProviders = [],
    ) {
    }
}
