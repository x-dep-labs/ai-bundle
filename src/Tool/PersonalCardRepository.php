<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tool;

/** Читает данные карточки для владельца, установленного сервером. */
interface PersonalCardRepository
{
    /** @return array<string, mixed> Данные для приложения клиента. */
    public function read(string $card, string $owner): array;
}
