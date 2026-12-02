<?php

declare(strict_types=1);

namespace XDep\AiBundle\Tests\MySql;

use PHPUnit\Framework\Attributes\Group;
use XDep\AiBundle\Conversation\ConversationStore;
use XDep\AiBundle\Conversation\DoctrineConversationStore;
use XDep\AiBundle\Conversation\Message;
use XDep\AiBundle\Image\SeenImage;
use XDep\AiBundle\Test\ConversationStoreContractTestCase;
use XDep\AiBundle\Tests\Support\TestDatabase;

/** Контракт хранилища переписки на MySQL: порядок, длинные тексты, повторная запись. */
#[Group('mysql')]
final class DoctrineConversationStoreTest extends ConversationStoreContractTestCase
{
    protected function store(): ConversationStore
    {
        return new DoctrineConversationStore(TestDatabase::mysql());
    }

    public function testPhotoVerdictsSurviveTheTable(): void
    {
        $store = $this->store();
        $id = 'photos-'.bin2hex(random_bytes(6));
        $images = [new SeenImage('p1', SeenImage::ACCEPTED, ['kind' => 'object', 'items' => 2, 'visible' => true], 'предмет'), new SeenImage('p2', SeenImage::SKIPPED)];

        $store->append($id, Message::user('Вот', new \DateTimeImmutable('2026-12-01 10:00:00'), images: $images));

        self::assertEquals($images, $store->load($id)[0]->images());
    }
}
