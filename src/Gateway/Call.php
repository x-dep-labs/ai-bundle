<?php

declare(strict_types=1);

namespace XDep\AiBundle\Gateway;

/**
 * Обращение к провайдеру, каким его видят журнал и допуск: чьё оно, от какого навыка и к какой модели.
 *
 * @internal шов между частями модуля; проекту не нужен
 */
interface Call
{
    /** Человек, которого проект узнал. */
    public const string PERSON = 'person';
    /** Человек, который себя не назвал. */
    public const string GUEST = 'guest';
    /** Прогон эталонного набора: деньги настоящие, но лимиты на человека к нему не относятся. */
    public const string EVAL = 'eval';

    public string $skill { get; }

    public string $model { get; }

    /** Роль модели в ходе: chat, classifier, image. */
    public string $role { get; }

    public string $turnId { get; }

    public int $settingsVersion { get; }

    /** Постоянная обезличенная метка собеседника. По ней считаются его лимиты. */
    public ?string $subject { get; }

    /** Кто вызывает: одна из констант этого интерфейса. */
    public string $caller { get; }
}
