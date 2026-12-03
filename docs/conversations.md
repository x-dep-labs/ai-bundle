# Хранение переписки

Документ для разработчиков, которые подключают модуль. Модуль может сам читать и дописывать переписку: ход берёт историю из хранилища, а после ответа записывает в него реплику человека и ответ помощника. Хранилище выбирает проект: модуль [`x-dep/chat-bundle`](https://github.com/x-dep-labs/chat-bundle) (диалоги, сообщения и фото с владельцем и сроком хранения), своя таблица, CRM, внешний сервис. Можно не хранить ничего и передавать историю в каждый ход самому.

Пути тестов даны от корня репозитория модуля, формат `файл::метод`. Тесты в пакет с Packagist не входят: чтобы их запустить, клонируйте репозиторий с GitHub (раздел «Проверка» в конце).

## Три режима

Режим задаёт ключ `xdep_ai.conversation_store`:

| Значение | Что происходит | Чем доказано |
| --- | --- | --- |
| `null` (по умолчанию) | Модуль ничего не хранит. Фасада `Conversation` в контейнере нет, историю проект передаёт в `TurnRunner::run()` сам (раздел «Без хранилища») | `tests/ConfigKeysTest.php::testEmptyConfigurationHasNoProviderNoQuickActionsAndNoConversationStore` |
| id сервиса проекта | Фасад работает с вашим сервисом, реализующим `ConversationStore` (например, адаптер CRM). Таблица модуля не используется. Так подключается и `x-dep/chat-bundle`: он сам ставит сюда свой сервис | `tests/ConfigKeysTest.php::testProjectStoreIsUsedByServiceId` |
| `doctrine` — **устарело с 2.1, уйдёт в 3.0** | Переписка лежит в таблице модуля `xdep_ai_message`. Появляются фасад `Conversation` и команда `xdep:ai:conversations:purge`. Сборка контейнера сообщает об устаревании | `tests/ConfigKeysTest.php::testDoctrineStoreBringsFacadeAndPurgeCommand` |

```yaml
# config/packages/xdep_ai.yaml
xdep_ai:
    conversation_store: App\Crm\CrmConversationStore   # или null; локальное хранение — x-dep/chat-bundle
```

Таблицу `xdep_ai_message` миграция модуля создаёт всегда, в любом режиме: пустая она ничего не стоит.

## Фасад `Conversation`

```php
use XDep\AiBundle\Conversation\Conversation;

$reply = $conversation->reply($conversationId, 'consultant', $text, $subject, $listener);

$reply->result;     // TurnResult — как у TurnRunner::run()
$reply->messages;   // list<Message> — что записано (или что пытались записать)
$reply->persisted;  // false — хранилище не приняло запись
```

Полная сигнатура `reply(string $conversationId, string $skillKey, string $userText, ?Subject $subject = null, ?TurnListener $listener = null, ?string $requestedTool = null, array $images = []): Reply`.

- `$conversationId` — ваш номер диалога, строка до 191 знака для `doctrine`. Модуль не знает, чей это диалог: связь «человек → его диалоги» хранит проект.
- `$subject` — кто пишет (`Subject::person()` или `Subject::guest()`), из серверной сессии. Без него ход идёт как гость с пустой меткой, и лимиты человека считать не по чему. Передавайте всегда.
- `$listener` — слушатель хода, как у `TurnRunner::run()`: этапы, куски текста, виджеты, остановка.
- `$requestedTool` — имя инструмента, который человек открыл кнопкой (как у `TurnRunner::run()`).
- `$images` — список `Image` для осмотра в этом ходе.

Состояние виджетов (выбор на карте, выбранный вариант над карточкой) фасад сохраняет в `meta.widgets` ответа помощника и сам передаёт следующему ходу: вызывать `Toolbox::selectionMetadata()` руками не нужно.

Реплика сотрудника, ответившего вместо помощника:

```php
$conversation->staffSaid($conversationId, 'Перезвоним вам сегодня до 18:00.', 'Оператор');  // bool: записалось ли
```

Модель увидит её в следующем ходе как «Ответ Оператор: …», с маскированными форматными данными; в хранилище остаётся оригинал (`tests/ConversationTest.php::testStaffReplyReachesTheModelMaskedAndSigned`).

### Что идёт в историю для модели

Фасад записывает реплику человека всегда, а ответ помощника — если он есть. Видит ли модель эти сообщения в следующих ходах, зависит от итога хода:

| Итог хода | Что записано | Видит ли модель |
| --- | --- | --- |
| `answered`, `handoff` | реплика и ответ | да |
| `refused` (лимит, рубильник, нет ключа) | реплика и заготовленный ответ | да |
| `refused` по решению классификатора | реплика с кодом отказа в `meta.refusal` и ответ | вместо текста реплики — короткая отметка об отказе |
| `failed`, `interrupted`, `cancelled` | реплика и ответ с `meta.history = false` | нет: сообщения хранятся для людей, модели не показываются |
| `waiting` | только реплика | да; ответа ещё нет |

Доказывают `tests/ConversationTest.php::testTurnReadsHistoryFromStoreAndWritesBothMessagesWithRawText` (второй ход видит первый из хранилища) и `tests/ConversationTest.php::testFailedTurnIsStoredForPeopleButHiddenFromTheModel`. Строку про `refused` доказывает `tests/ConversationTest.php::testRefusedTurnIsStoredAndTheModelSeesItNextTime`. Строка про `waiting` описывает код `Conversation::reply()`, отдельного теста на неё нет.

Сколько сообщений читать, фасад решает по лимитам навыка: больше из `history_messages` и четырёх `dialog_turns`. Если любой из двух равен 0, читается весь диалог. Модель увидит из прочитанного окно `history_messages`, как и при ручной передаче истории ([бюджет и лимиты](budget.md)).

### Сбой хранилища

Хранилище сообщает о сбое исключением любого типа. Фасад его ловит, пишет в лог только класс, файл и строку (текст исключения может содержать данные человека) и не роняет ход.

| Что сломалось | Что получает человек | Что в `Reply` | Чем доказано |
| --- | --- | --- | --- |
| `load()` — история не прочиталась | заготовленный ответ навыка (`fallback`); модель не вызывается, деньги не тратятся | `result->status = failed`, `result->reason = store_unavailable`, `retryable = true`, `messages = []`, `persisted = false` | `tests/ConversationTest.php::testStoreThatCannotLoadStopsTheTurnWithFallbackAndNoCall` |
| `append()` — запись не прошла | обычный ответ: ход уже состоялся | `persisted = false`, в `messages` обе записи хода | `tests/ConversationTest.php::testStoreThatCannotAppendStillAnswersAndReportsIt` |

При сбое `load()` реплика человека никуда не записывается: если она нужна, сохраните её сами. При сбое `append()` повторите запись теми же сообщениями. Повтор безопасен: сообщения с тем же `id` хранилище не дублирует.

```php
if (!$reply->persisted && [] !== $reply->messages) {
    $this->retryQueue->push($conversationId, $reply->messages);   // ваша очередь; потом $store->append($id, ...$messages)
}
```

### Параллельные ходы одного диалога

Фасад их не упорядочивает. Если человек может отправить второе сообщение до ответа на первое, оба хода прочтут одну и ту же историю, а записи лягут вперемешку. Ставьте ходы одного диалога в очередь сами, например блокировкой по номеру диалога (`symfony/lock`):

```php
$lock = $this->locks->createLock('chat-'.$conversationId, 120);
$lock->acquire(true);
try {
    $reply = $this->conversation->reply($conversationId, 'consultant', $text, $subject, $listener);
} finally {
    $lock->release();
}
```

## Сообщение: `Message`

`XDep\AiBundle\Conversation\Message` — одно сообщение в том виде, в каком его хранит проект:

| Поле | Что это |
| --- | --- |
| `id` | уникальный ключ сообщения, по нему запись идемпотентна. У сообщений модуля — UUID v7. В таблице `doctrine` до 64 знаков и уникален по всей таблице, а не только внутри диалога |
| `role` | `Message::USER`, `Message::ASSISTANT` или `Message::STAFF` |
| `text` | текст как есть, без маскирования |
| `createdAt` | время сообщения |
| `meta` | служебные поля хода: статус и инструменты ответа, код отказа, состояние виджетов, `turn_id`, видимость для модели (`history`), подпись сотрудника (`who`), вердикты фото реплики (`images`) |

Вердикты фото (`meta.images`, [фото во входе](extending.md)) — список `{id, verdict, observation?, note?}` без байтов фото. Читаются через `Message::images()`; повреждённая запись пропускается (`tests/ConversationTest.php::testMessageWithoutOrWithDamagedPhotoRecordsIsRead`). Своё хранилище должно сохранять этот ключ вместе с остальными `meta`: иначе модель в следующих ходах не узнает, что было на фото.

Сообщение без `meta` тоже читается. Если оператор ответил прямо в CRM, мимо модуля, такая запись придёт ходу как обычная реплика нужной роли (`tests/ConversationTest.php::testMessageWrittenByTheCrmWithoutMetaIsReadable`). У сотрудника без `meta.who` подпись — «Сотрудник».

Для хранения в JSON или в полях CRM есть плоский вид:

```php
$row = $message->toArray();   // ['v' => 1, 'id' => …, 'role' => …, 'text' => …, 'created_at' => DATE_ATOM, 'meta' => […]]
$message = Message::fromArray($row);
```

`v` — версия формата. `fromArray()` принимает запись без `v` и без `meta`, а запись с версией новее, чем знает модуль, отклоняет исключением (`tests/ConversationTest.php::testFormatRoundTripsAndRejectsNewerVersions`). Ключи `meta` читает ядро: не правьте их руками.

## Хранилище `doctrine` (устарело)

С версии 2.1 локальное хранение переписки — модуль `x-dep/chat-bundle`: у диалога есть владелец и срок хранения от последней активности, фото хранятся и удаляются вместе с сообщениями. Его миграция переносит `xdep_ai_message` в свои таблицы, а команда `xdep:chat:import-ai-messages` догоняет сообщения, записанные во время выкатки; порядок — в `docs/install.md` chat-bundle. В 3.0 значение `doctrine`, класс `DoctrineConversationStore`, команда `xdep:ai:conversations:purge` и таблица `xdep_ai_message` уйдут.

Ниже — как это хранилище работает до перехода.

`DoctrineConversationStore` пишет в `xdep_ai_message`: номер диалога, роль, текст, `meta` (JSON) и время. Повтор записи с тем же `id` молча пропускается.

**В таблице лежат персональные данные.** Модуль маскирует телефон, почту, номера карт и документов на пути к модели, в журнал, лог и событие хода, но не в хранилище: людям, которые читают переписку, нужен оригинал (`tests/ConversationTest.php::testTurnReadsHistoryFromStoreAndWritesBothMessagesWithRawText`). Включив `doctrine`, проект хранит сырой текст людей, и срок хранения, доступ и удаление по запросу — его обязанность. Для этого есть:

- `xdep:ai:conversations:purge --older-than-days=N` удаляет сообщения старше N дней. Без срока или с неверным сроком команда ничего не удаляет и возвращает ошибку. Ставьте её в расписание:

  ```cron
  15 3 * * * cd /var/www/app && php bin/console xdep:ai:conversations:purge --older-than-days=180 --env=prod
  ```

- `DoctrineConversationStore::forget($conversationId)` удаляет диалог целиком (запрос человека на удаление) и возвращает число удалённых сообщений. Модуль не знает, кому принадлежит диалог, поэтому список диалогов человека ведёт проект.
- `DoctrineConversationStore::purgeOlderThan(\DateTimeImmutable $before)` — то же, что команда, из своего кода.

Срок хранения выбирает бизнес, модуль его не навязывает. Доказывает `tests/ConversationStoreTest.php::testForgetRemovesOneConversationAndPurgeRemovesOldMessages`.

## Своё хранилище: адаптер CRM

Порт `XDep\AiBundle\Conversation\ConversationStore` состоит из двух методов:

```php
interface ConversationStore
{
    /** Последние сообщения диалога, от раннего к позднему; $limit = null — все; пустой список, если диалога нет. */
    public function load(string $conversationId, ?int $limit = null): array;

    /** Дописывает сообщения в конец в переданном порядке. Повтор с тем же Message::$id ничего не меняет. */
    public function append(string $conversationId, Message ...$messages): void;
}
```

Набросок адаптера к CRM. Клиент CRM здесь выдуманный: обращение (тикет) — это диалог, сообщения в нём пишут клиент, бот и оператор.

```php
namespace App\Crm;

use XDep\AiBundle\Conversation\ConversationStore;
use XDep\AiBundle\Conversation\Message;

/** Выдуманный клиент CRM проекта. */
interface CrmClient
{
    /**
     * Сообщения обращения от раннего к позднему; $last — сколько последних.
     *
     * @return list<array{external_id: string, author: string, body: string, sent_at: string, payload: ?string}>
     */
    public function ticketMessages(string $ticketId, ?int $last = null): array;

    /** Добавляет сообщение. Сообщение с уже известным external_id CRM не создаёт второй раз. */
    public function postMessage(string $ticketId, array $fields): void;
}

final class CrmConversationStore implements ConversationStore
{
    private const array AUTHORS = ['client' => Message::USER, 'bot' => Message::ASSISTANT, 'operator' => Message::STAFF];

    public function __construct(private readonly CrmClient $crm)
    {
    }

    public function load(string $conversationId, ?int $limit = null): array
    {
        $timezone = new \DateTimeZone(date_default_timezone_get());
        $messages = [];
        foreach ($this->crm->ticketMessages($conversationId, $limit) as $row) {
            $meta = null === $row['payload'] ? [] : json_decode($row['payload'], true, flags: \JSON_THROW_ON_ERROR);
            $messages[] = new Message(
                $row['external_id'],
                self::AUTHORS[$row['author']] ?? throw new \UnexpectedValueException('Неизвестный автор сообщения CRM.'),
                $row['body'],
                (new \DateTimeImmutable($row['sent_at']))->setTimezone($timezone),
                \is_array($meta) ? $meta : [],
            );
        }

        return $messages;
    }

    public function append(string $conversationId, Message ...$messages): void
    {
        foreach ($messages as $message) {
            $this->crm->postMessage($conversationId, [
                'external_id' => $message->id,
                'author' => array_search($message->role, self::AUTHORS, true),
                'body' => $message->text,
                'sent_at' => $message->createdAt->format(\DATE_ATOM),
                'payload' => [] === $message->meta ? null : json_encode($message->meta, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            ]);
        }
    }
}
```

```yaml
xdep_ai:
    conversation_store: App\Crm\CrmConversationStore
```

Что важно в адаптере:

- **Идемпотентность — по `Message::$id`.** Фасад и проект повторяют запись после сбоя теми же сообщениями. Если CRM не умеет «не создавать второй раз», проверьте `external_id` сами до записи.
- **Ошибка — исключением.** Не глотайте сбой CRM и не возвращайте пустой список вместо него: пустой список значит «диалога нет», и ход пойдёт без истории.
- **`meta` храните целиком** (поле, JSON-колонка, вложение). Без неё ход прочтёт сообщения, но потеряет статусы, инструменты и выбор в виджетах.
- **Время — в том же часовом поясе, что и при записи.** Контрактный тест сравнивает время до смещения.

### Контрактный тест своего хранилища

Модуль поставляет абстрактный тест `XDep\AiBundle\Test\ConversationStoreContractTestCase`. Наследник получает пять проверок: неизвестный диалог пуст, сообщения возвращаются по порядку со всеми полями (текст без маскирования, `meta` цела), `$limit` даёт последние сообщения по порядку, повтор записи не создаёт дубля, диалоги не смешиваются. Нужен `phpunit/phpunit` в `require-dev` проекта.

```php
namespace App\Tests\Crm;

use App\Crm\CrmConversationStore;
use XDep\AiBundle\Conversation\ConversationStore;
use XDep\AiBundle\Test\ConversationStoreContractTestCase;

final class CrmConversationStoreTest extends ConversationStoreContractTestCase
{
    protected function store(): ConversationStore
    {
        // Каждому тесту — пустое хранилище: фейк CRM в памяти или песочница CRM.
        return new CrmConversationStore(new InMemoryCrmClient());
    }
}
```

`InMemoryCrmClient` пишет проект: фейк, который ведёт себя как настоящая CRM (порядок, последние N, повтор по `external_id`). Тот же контракт полезно прогнать и на песочнице CRM, если она есть. Модуль прогоняет его на своих реализациях: в памяти (`tests/InMemoryConversationStoreTest.php`), на SQLite (`tests/ConversationStoreTest.php`) и на MySQL (`tests/MySql/DoctrineConversationStoreTest.php`, группа `mysql`).

Для тестов своего кода без базы есть `InMemoryConversationStore`: переписка в памяти процесса.

## Без хранилища: история в `TurnRunner::run()`

С `conversation_store: null` модуль ничего не запоминает между ходами. Проект хранит переписку сам и передаёт её в каждый ход:

```php
$result = $turns->run('consultant', $history, $text, $subject, $listener);
```

Записи истории собирает `XDep\AiBundle\Turn\History`, руками ключи не собирают:

- `History::user($text, $result->refusal())` — реплика человека. С кодом отказа классификатора модель текст реплики не увидит, вместо него придёт короткая отметка;
- `History::assistant($result)` — ответ помощника: текст, статус, инструменты с исходом и параметрами, служебные отметки. Данных карточек в записи нет;
- `History::staff($text, 'Оператор')` — ответ сотрудника, модель прочтёт его как «Ответ Оператор: …» с маскированным текстом.

```php
$history = $this->dialogs->history($dialogId);               // записи в том виде, в каком вы их сохранили
$result  = $this->turns->run('consultant', $history, $text, $subject, $listener);

if (TurnResult::WAITING === $result->status) {
    $this->dialogs->add($dialogId, History::user($text));     // ответа пока нет
} elseif (!\in_array($result->status, [TurnResult::FAILED, TurnResult::INTERRUPTED, TurnResult::CANCELLED], true)) {
    $this->dialogs->add($dialogId, History::user($text, $result->refusal()), History::assistant($result));
}
```

Правила записей доказывают `tests/HistoryTest.php::testRecordsHaveTheShapeTheRunnerReads` и `tests/HistoryTest.php::testTurnWrittenByHistoryIsReadByTheNextTurn`. Отдавайте в `run()` всю историю: окно для модели модуль отрежет сам по `history_messages`, а длину диалога (`dialog_turns`) посчитает по всей истории.

Сырой текст, который проект записал в свою таблицу, лежит там как есть. Срок хранения и удаление — те же обязанности, что и с `doctrine`. Если оригинал не нужен, записывайте `Masker::mask($text)`.

## Проверка

```bash
git clone https://github.com/x-dep-labs/ai-bundle.git && cd ai-bundle
composer install
vendor/bin/phpunit --filter 'Conversation'
```

Контракт на MySQL: `make test-mysql` с адресом тестовой базы в `XDEP_TEST_MYSQL_URL`.
