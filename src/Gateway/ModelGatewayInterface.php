<?php

declare(strict_types=1);

namespace XDep\AiBundle\Gateway;

/**
 * Единственный выход к провайдеру моделей.
 *
 * Перед каждой попыткой шлюз сам проверяет рубильник, лимиты человека и бюджет и пишет попытку в журнал, включая отказы.
 * Ответ всегда запрашивается потоком: слушатель видит текст по мере появления и может остановить вызов.
 *
 * @internal шов между частями модуля; проекту не нужен
 */
interface ModelGatewayInterface
{
    /**
     * @throws CallRefused   вызов не сделан: ИИ или навык выключен, нет ключа, модель не из списка проверенных,
     *                       человек исчерпал свой лимит или вызов не помещается в бюджет
     * @throws GatewayFailed провайдер не дал ответа или ответ оборвался
     */
    public function complete(ChatRequest $request, ?CallListener $listener = null): ChatResponse;
}
