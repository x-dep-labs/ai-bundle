<?php

declare(strict_types=1);

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use XDep\AiBundle\Controller\AdminController;

/**
 * Страницы настроек ИИ. Проект подключает этот файл под своим адресом, например /admin/ai.
 */
return static function (RoutingConfigurator $routes): void {
    $routes->add('xdep_ai_admin_overview', '/')->controller([AdminController::class, 'overview'])->methods(['GET']);
    $routes->add('xdep_ai_admin_switch', '/switch')->controller([AdminController::class, 'flip'])->methods(['POST']);
    $routes->add('xdep_ai_admin_check', '/check')->controller([AdminController::class, 'check'])->methods(['POST']);
    $routes->add('xdep_ai_admin_reconcile', '/reconcile')->controller([AdminController::class, 'reconcile'])->methods(['POST']);
    $routes->add('xdep_ai_admin_budget', '/budget')->controller([AdminController::class, 'saveBudget'])->methods(['POST']);
    $routes->add('xdep_ai_admin_skill', '/skills/{key}')->requirements(['key' => '.+'])->controller([AdminController::class, 'skill'])->methods(['GET']);
    $routes->add('xdep_ai_admin_skill_save', '/skills/{key}')->requirements(['key' => '.+'])->controller([AdminController::class, 'saveSkill'])->methods(['POST']);
    $routes->add('xdep_ai_admin_violations', '/violations')->controller([AdminController::class, 'violations'])->methods(['GET']);
    $routes->add('xdep_ai_admin_pardon', '/violations/pardon')->controller([AdminController::class, 'pardon'])->methods(['POST']);
    $routes->add('xdep_ai_admin_journal', '/journal')->controller([AdminController::class, 'journal'])->methods(['GET']);
    $routes->add('xdep_ai_admin_turn', '/journal/turn/{turnId}')->controller([AdminController::class, 'turn'])->methods(['GET']);
};
