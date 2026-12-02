# Установка

Инструкция для проекта на Symfony. Шаги 1–6 повторяет автоматическая проверка `tools/consumer-smoke` в репозитории модуля: она ставит пакет в чистый `symfony/skeleton` 7.4 и 8.1 на SQLite, применяет миграции, делает ход через `Conversation` без ключа провайдера и открывает страницы настроек. Живой вызов модели в проверке не делается: нужен настоящий ключ.

База знаний (`x-dep/rag-bundle`) для установки не нужна. Её ставят отдельно по `docs/install.md` самого `rag-bundle`, когда навыку нужен ответ «только по найденному».

## Требования

| Что | Версия |
| --- | --- |
| PHP | 8.4 и новее, расширения `ctype`, `filter`, `mbstring` |
| Symfony | 7.4 или 8.1 и новее |
| Doctrine | ORM 3.5+, DBAL 4, DoctrineBundle, DoctrineMigrationsBundle |
| База | MySQL 8.0 или 8.4 |

- **SQLite** — только для тестов и пробной установки. На ней модуль тестируется, но рабочая база — MySQL.
- **PostgreSQL не поддерживается.** Миграция модуля на нём останавливается с сообщением о неподдерживаемой платформе и ничего не создаёт.
- Ключ провайдера моделей и адрес его API нужны для настоящих ответов. Без них модуль ставится и работает, но каждый вызов получает отказ `no_key` (шаг 2).

## 1. Пакет

```bash
composer require x-dep/ai-bundle
```

Composer подтянет Doctrine, Security, Twig и остальное из `require` модуля. Symfony Flex сам допишет бандл в `config/bundles.php`. Без Flex добавьте строку вручную:

```php
// config/bundles.php
return [
    // …
    XDep\AiBundle\XDepAiBundle::class => ['all' => true],
];
```

Рецепт Flex для Doctrine записывает в `.env` адрес PostgreSQL. Это заготовка: замените его адресом MySQL (шаг 2).

## 2. Настройки модуля

### База

Адрес базы — в `.env.local` (в Git он не попадает):

```dotenv
DATABASE_URL="mysql://user:password@127.0.0.1:3306/app?serverVersion=8.4&charset=utf8mb4"
```

Модуль работает на соединении Doctrine по умолчанию, отдельного ключа для соединения нет (`tests/ConfigKeysTest.php::testConnectionKeyIsNotAnOption`).

### Модель, навык, бюджет, хранение переписки

```yaml
# config/packages/xdep_ai.yaml
xdep_ai:
    api_key: '%env(default::trim:file:XDEP_AI_KEY_FILE)%'
    base_url: 'https://api.aitunnel.ru/v1'      # пример: адрес API вашего провайдера
    # panel_url: 'https://…'                    # ссылка на кабинет провайдера на страницах настроек; не задана — ссылки нет
    conversation_store: doctrine                # переписку хранит модуль; null — проект хранит сам (docs/conversations.md)
    models:
        deepseek-v4.1-flash:
            title: DeepSeek V4.1 Flash
            roles: [chat]
            reasoning: none
            # Рубли за миллион токенов, по верхней цене поставщика: по ним откладывается резерв под вызов.
            input_price: 30
            output_price: 160
    budget:
        day_rub: 100
        week_rub: 400
        month_rub: 1200
    skills:
        consultant:
            title: Консультант
            model: deepseek-v4.1-flash
            max_tokens: 600
            prompt: Ты — помощник интернет-магазина. Отвечай по-русски, коротко и по делу.
            fallback: Сейчас я не могу ответить. Попробуйте, пожалуйста, чуть позже.
```

Что обязательно: у модели `input_price` и `output_price`, у навыка `title`, `prompt`, `model`. К модели, которой нет в `models`, модуль не обращается. Поставщик модели выбирается среди тех, кто не хранит запросы (`provider.zdr`, по умолчанию включено).

Необязательные ключи навыка, которые пригодятся позже: `small_talk_cache: true` — отвечать на отдельные приветствия и благодарности локальным шаблоном, без обращения к модели; `grounding` — отвечать только по найденным сведениям; `tools` — инструменты с карточками; `quick_routing` — быстрый выбор готового действия; `images` — фото во входе (нужны модель с ролью `image` и `image_tokens`, проверьте лимиты на ход). Всё это описано в [расширении модуля](extending.md).

### Ключ и адрес провайдера

Ключ хранится в файле, а не в конфигурации и не в `.env`. Положите файл вне `public/` и вне Git, с правами `0600`, в постоянный каталог с доступом только пользователю приложения:

```bash
install -m 0600 /dev/null /etc/app-secrets/xdep_ai_key
printf '%s' 'ВАШ_КЛЮЧ' > /etc/app-secrets/xdep_ai_key
```

Путь — в `.env.local` или в окружении сервера:

```dotenv
XDEP_AI_KEY_FILE=/etc/app-secrets/xdep_ai_key
```

Выражение `default::trim:file:` читает файл и обрезает пробелы по краям; если переменной или файла нет, ключ равен `null`. Сам ключ модуль нигде не показывает: ни на страницах, ни в журнале, ни в текстах ошибок (`tests/AiTunnelGatewayTest.php::testKeyNeverLeavesTheGateway`).

У `base_url` значения по умолчанию нет. Пока не задан ключ или адрес, модуль работает, но каждый вызов модели получает отказ `no_key`: в журнал пишется отказ, человек видит заготовленный ответ навыка, провайдер не вызывается. Это доказывают `tests/BundleBootTest.php::testWithoutKeyGatewayRefusesInsteadOfCallingProvider` и `tests/AiTunnelGatewayTest.php::testRefusalMakesNoRequestAndIsJournaled` (случаи «нет ключа» и «нет адреса провайдера»). Страница «Общее» в обоих случаях пишет «Не заданы ключ или адрес провайдера».

### Бюджет

Бюджет закрыт по умолчанию. Без него модуль не делает ни одного вызова: каждый получает отказ `budget_not_set`, человек видит `fallback` навыка (`tests/AdmissionTest.php::testWithoutBudgetTheCallIsRefusedBeforeProviderAndJournaled`). Блок `budget` выше задаёт начальный бюджет в рублях. День не может быть больше недели, неделя — больше месяца: иначе контейнер не соберётся (`tests/AdmissionTest.php::testInitialBudgetFromConfigurationIsChecked`). Конфигурация действует, пока в базе нет сохранённого бюджета, дальше его правят на странице «Общее» (`tests/AdmissionTest.php::testInitialBudgetFromConfigurationAppliesOnlyUntilOneIsSaved`). Подробности — в [бюджете и лимитах](budget.md).

### Маршруты страниц настроек

```yaml
# config/routes/xdep_ai.yaml — адрес выбирает проект
xdep_ai_admin:
    resource: '@XDepAiBundle/config/routes.php'
    prefix: /admin/ai
```

## 3. Доступ к страницам настроек

Каждая страница закрыта ролью `ROLE_XDEP_AI_ADMIN`; имя роли меняет ключ `xdep_ai.admin_role`. Кто получает роль, решает проект: модуль пользователей не заводит. Пример для проверки с пользователем в памяти (`config/packages/security.yaml`):

```yaml
security:
    password_hashers:
        Symfony\Component\Security\Core\User\InMemoryUser: auto
    providers:
        users:
            memory:
                users:
                    admin:
                        password: '%env(trim:file:ADMIN_PASSWORD_HASH_FILE)%'   # хеш из security:hash-password, в файле вне Git
                        roles: [ROLE_XDEP_AI_ADMIN]
    firewalls:
        main:
            provider: users
            http_basic: ~
    access_control:
        - { path: ^/admin, roles: IS_AUTHENTICATED }
```

Хеш пароля получите командой `php bin/console security:hash-password`. В рабочем проекте — своя система входа. Если роль администратора уже есть, свяжите роли, а не заводите пользователей заново:

```yaml
security:
    role_hierarchy:
        ROLE_ADMIN: [ROLE_XDEP_AI_ADMIN]
```

Тогда все носители `ROLE_ADMIN` смогут менять бюджет, промпты и выключать ИИ: решите это осознанно или выдайте `ROLE_XDEP_AI_ADMIN` узкому кругу.

Формы настроек проверяют CSRF-токен: в `config/packages/framework.yaml` должны быть включены `session: true` и `csrf_protection: true`. Каждый маршрут модуля без входа отвечает 401, без роли — 403, а изменение без верного токена отклоняется и ничего не меняет (`tests/AdminSecurityTest.php::testEveryRouteRequiresLogin`, `tests/AdminSecurityTest.php::testEveryRouteRequiresTheModuleRole`, `tests/AdminSecurityTest.php::testEveryChangingRouteRefusesWithoutCsrfTokenAndChangesNothing`).

## 4. Таблицы

Если в базе уже есть данные проекта, сделайте снимок базы. Путь к миграциям модуль добавляет в `doctrine_migrations` сам, править `doctrine_migrations.yaml` не нужно.

```bash
php bin/console doctrine:migrations:migrate --no-interaction
```

Создаются восемь таблиц с префиксом `xdep_ai_`: `budget`, `call`, `change`, `day`, `message`, `pardon`, `skill_settings`, `switch`. Таблица `message` нужна только при `conversation_store: doctrine`, но создаётся всегда. Модуль не трогает чужие таблицы, миграция обратима (`tests/ModuleContractTest.php::testP8MigrationsAreReversibleAndOwnOnlyPrefixedTables`, на MySQL — `tests/MySql/MigrationTest.php::testUpDownUpLeavesExactlyTheMigrationSchema`). Сущности модуля совпадают с миграцией (`tests/BundleBootTest.php::testEntityMappingDescribesExactlyWhatMigrationCreates`), поэтому после миграции `doctrine:migrations:diff` не предлагает изменений по таблицам `xdep_ai_*`.

## 5. Первый ход

С `conversation_store: doctrine` ход идёт через фасад `Conversation`: он читает историю диалога, делает ход и записывает реплику и ответ. Для первой проверки хватит консольной команды:

```php
// src/Command/AskCommand.php
namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use XDep\AiBundle\Conversation\Conversation;
use XDep\AiBundle\Turn\Subject;

#[AsCommand(name: 'app:ask', description: 'Один вопрос навыку consultant')]
final class AskCommand extends Command
{
    public function __construct(private readonly Conversation $conversation)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('text', InputArgument::REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $reply = $this->conversation->reply('console-1', 'consultant', (string) $input->getArgument('text'), Subject::guest('console'));
        $output->writeln($reply->result->text);
        $output->writeln(sprintf('status=%s reason=%s persisted=%s', $reply->result->status, $reply->result->reason ?? '-', $reply->persisted ? 'yes' : 'no'));

        return Command::SUCCESS;
    }
}
```

```bash
php bin/console app:ask "Здравствуйте! Где мой заказ?"
```

С ключом, адресом и бюджетом приходит ответ модели и `status=answered`. Без ключа или адреса — `status=refused reason=no_key`, с ключом, но без бюджета — `reason=budget_not_set`. В обоих случаях человек видит `fallback` навыка, а реплика и ответ записаны в `xdep_ai_message` (`persisted=yes`). Удаление старой переписки проверяет `php bin/console xdep:ai:conversations:purge --older-than-days=1`.

Без хранилища (`conversation_store: null`) фасада в контейнере нет: ход делает `TurnRunner::run()`, а историю передаёт проект ([хранение переписки](conversations.md), раздел «Без хранилища»).

### Контроллер чата (шаблон для проекта)

Консольная команда проверяет ход, но не диалог. В рабочем коде ход идёт через контроллер, который держит границы: собеседник из сессии, обезличенная метка, номер диалога из сессии, текст человека не попадает в лог, ответ с заголовком `private, no-store`. Шаблон без потока (ответ целиком):

```php
#[Route('/chat/turn', methods: ['POST'])]
public function turn(Request $request, Conversation $conversation): JsonResponse
{
    // Токен страница получает в шаблоне: {{ csrf_token('chat') }} и присылает полем _token.
    if (!$this->isCsrfTokenValid('chat', (string) $request->request->get('_token'))) {
        return $this->reply(['text' => 'Не удалось отправить сообщение. Обновите страницу.'], 403);
    }
    $text = trim((string) $request->request->get('text'));
    if ('' === $text) {
        return $this->reply(['text' => 'Напишите сообщение.'], 422);
    }

    $user = $this->getUser();                     // ваш пользователь; владельца берут только из сессии
    $subject = null !== $user
        ? Subject::person((string) $user->getId(), $this->label('client:'.$user->getId()))
        : Subject::guest($this->label('guest:'.$request->getClientIp()));
    $session = $request->getSession();
    if (!$session->has('chat_id')) {
        $session->set('chat_id', bin2hex(random_bytes(16)));   // или свой постоянный номер диалога
    }
    $conversationId = (string) $session->get('chat_id');

    try {
        $reply = $conversation->reply($conversationId, 'consultant', $text, $subject);
    } catch (\Throwable) {
        // Текст исключения и реплику человека в лог не пишите: в них могут быть персональные данные.
        return $this->reply(['text' => 'Сейчас не получается ответить. Попробуйте позже.'], 503);
    }

    return $this->reply(['text' => $reply->result->text, 'status' => $reply->result->status]);
}

private function reply(array $data, int $status = 200): JsonResponse
{
    $response = new JsonResponse($data, $status);
    $response->headers->set('Cache-Control', 'private, no-store');

    return $response;
}

/** Постоянная метка без персональных данных: по ней считаются лимиты человека. $this->secret — секрет проекта, который не покидает сервер. */
private function label(string $value): string
{
    return 'h'.substr(hash_hmac('sha256', $value, $this->secret), 0, 16);
}
```

Что здесь нельзя менять: владельца и номер диалога берут из сессии, а не из запроса; в метку не кладут ни номер, ни имя; ответ не кэшируется; в лог не идут ни реплика, ни текст исключения. За гостем, стоящим за обратным прокси, `getClientIp()` вернёт адрес прокси, пока вы не назвали Symfony доверенные прокси (`trusted_proxies`): иначе у всех гостей один общий лимит. Если человек может отправить второе сообщение до ответа на первое, ставьте ходы одного диалога в очередь ([хранение переписки](conversations.md)). Карточки инструментов клиенту отдают через `Toolbox::payload()` ([расширение](extending.md), раздел 3).

## 6. Проверка на страницах настроек

Откройте `/admin/ai/` под пользователем с ролью администратора ИИ.

- **Провайдер** — «Ключ задан». Кнопка «Проверить ключ и баланс» бесплатна и модель не вызывает. Если задан `panel_url`, рядом с ошибкой ключа и пустым балансом есть ссылка на кабинет провайдера.
- **Бюджет** — пределы из конфигурации и пометка «Из конфигурации»: до первого вызова бюджет ещё не записан в базу. Если вместо этого видно «Бюджет не задан — ИИ не отвечает», бюджет в конфигурации не подхватился.
- В меню есть страница навыка «Консультант», «Нарушители» и «Журнал». После `app:ask` в «Журнале» есть строка хода: исход `ok` с ключом или `refused` с причиной без него.

Без входа `/admin/ai/` отвечает 401 (при входе `http_basic` из примера; при входе формой — переход на страницу входа), вошедшему без роли — 403.

## Проверка

Команды, которые возвращают 0:

```bash
php bin/console lint:container
php bin/console doctrine:migrations:up-to-date
php bin/console xdep:ai:reconcile
php bin/console debug:router | grep xdep_ai_admin_     # одиннадцать маршрутов
```

`doctrine:schema:validate` вернёт 0, только если в проекте нет других расхождений схемы с маппингом. Если у проекта свои сущности, смотрите только вывод про таблицы `xdep_ai_*`.

Дальше: [хранение переписки](conversations.md), [расширение модуля](extending.md), [гарантии](guarantees.md), [эксплуатация](operations.md).
