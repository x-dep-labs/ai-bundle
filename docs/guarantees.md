# Что гарантирует модуль и чего нельзя делать проекту

Документ для разработчиков, которые подключают модуль и пишут бизнес-логику: инструменты, источники знаний, сценарии. Вам не нужно разбираться в безопасности LLM и защите персональных данных: её держит модуль. Вам нужно знать две вещи: что модуль делает сам и где проект может это сломать.

Правило документа: гарантия записана, только если её доказывает тест. Пути тестов даны от корня репозитория модуля, формат `файл::метод`. Что тестом не покрыто, вынесено в конец раздела и не обещается.

Тесты в пакет с Packagist не входят. Чтобы их запустить, клонируйте репозиторий и выполните `make test` (или `vendor/bin/phpunit`) после `composer install`:

```bash
git clone https://github.com/x-dep-labs/ai-bundle.git && cd ai-bundle
composer install
make test
```

Тесты группы `mysql` идут на настоящей MySQL и запускаются отдельно: `make test-mysql` с адресом тестовой базы в `XDEP_TEST_MYSQL_URL`. В CI модуля они прогоняются на MySQL 8.0 и 8.4.

## Что модуль делает без участия проекта

### Данные людей

| Гарантия | Что это значит | Чем доказано |
| --- | --- | --- |
| Маскирование | Телефон, почта, номер карты, паспорт, СНИЛС и ИНН в реплике человека и в прежних репликах человека заменяются метками («[телефон]») до модели, поиска, классификатора, журнала и события. Контрольные числа не дают принять за карту сумму или номер заказа | `tests/MaskerTest.php::testFormatDataIsReplacedByLabel`, `tests/MaskerTest.php::testOrdinarySpeechIsLeftAlone`, `tests/CanaryTest.php::testP11CanariesNeverReachProviderJournalLogOrEvent` |
| События без тела запроса | `TurnFinished` приходит без тела запроса к провайдеру (`response->payload` пуст) и без данных виджетов: только имена инструментов и исходы | `tests/GroundedTurnTest.php::testSubscriberGetsResultWithoutProviderRequestBody`, `tests/ToolTurnTest.php::testSubscribersGetOutcomeWithoutWidgetData` |
| Данные карточек остаются в карточке | Содержимое карточки, подпись над ней и идентификатор владельца не попадают в запрос к модели, журнал, лог и событие | `tests/ToolTurnTest.php::testP11PersonalDataStaysInsideTheWidget`, `tests/PersonalFactsTest.php::testSubscribersHistoryAndLogNeverGetThePhrase`, `tests/CanaryTest.php::testP11CanariesNeverReachProviderJournalLogOrEvent` |
| Журнал без текстов | В строке журнала вызова нет колонок для текстов запроса и ответа: токены, рубли, время, исход, причина, метка собеседника. Схему задаёт сущность `CallRecord`, и она совпадает с миграцией | `tests/BundleBootTest.php::testEntityMappingDescribesExactlyWhatMigrationCreates`, `tests/CanaryTest.php::testP11CanariesNeverReachProviderJournalLogOrEvent` |
| Метка собеседника маскируется | `Subject::guest()` и `Subject::person()` заменяют форматные данные в метке. Ход при этом не падает | `tests/ToolTurnTest.php::testSubjectLabelWithFormatPersonalDataIsMaskedNotRejected` |
| Подсказка публичного инструмента маскируется | Подсказка `Subject::withPublicToolHint()` проходит маскирование до модели | `tests/ToolTurnTest.php::testPublicToolHintIsMaskedBeforeItReachesTheModel` |
| Текст сотрудника маскируется | `History::staff()` и `Conversation::staffSaid()` отдают модели реплику в форме «Ответ <кто>: …» с маскированным текстом | `tests/HistoryTest.php::testRecordsHaveTheShapeTheRunnerReads`, `tests/HistoryTest.php::testTurnWrittenByHistoryIsReadByTheNextTurn`, `tests/ConversationTest.php::testStaffReplyReachesTheModelMaskedAndSigned` |
| Логи без текста исключений | В лог пишутся класс, файл и строка, но не текст исключения: поиск, подписчик на ход, классификатор, инструмент, хранилище переписки | `tests/GroundedTurnTest.php::testBrokenSearchLogsClassFileAndLineButNotTheErrorText`, `tests/GroundedTurnTest.php::testFailingSubscriberIsLoggedByClassFileAndLineOnly`, `tests/ClassifierTest.php::testClassifierDatabaseFailureLeavesNoErrorTextInLogs`, `tests/ToolTurnTest.php::testBrokenToolGivesNoticeAndKeepsItsErrorTextOutOfLogs`, `tests/ConversationTest.php::testStoreThatCannotLoadStopsTheTurnWithFallbackAndNoCall` |
| Владельца называет только проект | Модель не может открыть карточку другого человека: вызов личного инструмента с параметром `owner` отклоняется, инструмент не вызывается | `tests/ToolTurnTest.php::testMalformedCallsAndUnexpectedOwnerCannotOpenWidgets` |
| Гость не видит данных | Гость вместо личных данных получает виджет `sign_in` | `tests/ToolTurnTest.php::testPersonWhoDidNotIntroduceThemselvesGetsSignInFormInsteadOfData` |
| Данных карточки нет в истории | Запись `History::assistant()` хранит имя инструмента и исход показа, но не данные карточки | `tests/HistoryTest.php::testRecordsHaveTheShapeTheRunnerReads`, `tests/ToolTurnTest.php::testNextTurnRemembersThatWidgetWasShownButNotWhatWasInIt` |

### Ответы модели

| Гарантия | Что это значит | Чем доказано |
| --- | --- | --- |
| Ответ только по найденному | У навыка с `grounding` ответ без служебной строки или со ссылкой на сведения, которых модели не давали, человек не увидит. Нет сведений или поиск упал: вопрос уходит специалисту | `tests/VerdictGateTest.php::testAnswerOutsideRulesIsNeverShown`, `tests/GroundedTurnTest.php::testAnswerWithoutServiceLineIsNeverShown`, `tests/GroundedTurnTest.php::testQuestionWithoutAnswerGoesToSpecialist`, `tests/GroundedTurnTest.php::testBrokenSearchHandsOffWithoutCallingModel`, `tests/GroundedTurnTest.php::testMissingProviderHandsOffInsteadOfAnsweringFreely` |
| Текст рядом с карточкой проверен | Реплика без сведений с цифрами или длиннее предела человеку рядом с карточкой не показывается | `tests/ToolTurnTest.php::testUncheckedTextNeverComesWithWidget` |
| Быстрое действие только при ясном решении | Готовое действие (`quick_actions`) выполняется без чат-модели, только если решение пришло вовремя, классификатор исполняет решения, сообщение по теме и уверенность достаточна. Иначе ход ведёт чат-модель | `tests/QuickWidgetTurnTest.php::testSingleResultForAnEligibleWidget`, `tests/ClassifierTest.php::testOnlyAClearCompletePermittedChoiceCanTakeTheShortcut`, `tests/ClassifierTest.php::testLateChoiceIsObservableButCannotTakeOver` |

### Ключ, деньги, сбои

| Гарантия | Что это значит | Чем доказано |
| --- | --- | --- |
| Ключ не покидает шлюз | Ключ не попадает ни в исключение, ни в журнал, ни в трассу | `tests/AiTunnelGatewayTest.php::testKeyNeverLeavesTheGateway` |
| Без ключа — отказ, а не вызов | Без ключа шлюз отказывает (`no_key`) до обращения к провайдеру | `tests/BundleBootTest.php::testWithoutKeyGatewayRefusesInsteadOfCallingProvider` |
| Каждый запрос наружу с таймаутом и без редиректов | У каждого HTTP-запроса модуля задан `timeout` и `max_redirects = 0`: ключ не уходит на чужой адрес по перенаправлению, зависший провайдер не держит ход дольше заданного. Проверка перебирает исходники, новый запрос попадает в неё сам | `tests/SecurityRulesTest.php::testEveryOutgoingRequestHasTimeoutAndNoRedirects` |
| Запрос маршрутизации без хранения | Шлюз посылает `provider.zdr` в запросах чата и осмотра. Значение `true` по умолчанию запрашивает у AITunnel поставщика без хранения. Запрос классификации `/decisions` формируется отдельно, без этого поля. Условия хранения для каждого вида вызова подтверждает владелец интеграции у поставщика. | `tests/AiTunnelGatewayTest.php::testStreamedAnswerReachesListenerAndJournal` проверяет передачу настройки для чата |
| Бюджет закрыт по умолчанию | Пока нет ни одного предела на день, неделю или месяц, вызов не делается: отказ `budget_not_set`, человек получает `fallback` навыка | `tests/AdmissionTest.php::testWithoutBudgetTheCallIsRefusedBeforeProviderAndJournaled`, `tests/AdmissionTest.php::testBudgetWithoutAnyPeriodLimitIsStillNotSet` |
| Остановка по бюджету | Вызов, который не помещается в остаток, не делается. Остановка держится до конца периода или до сохранения бюджета. О пороге модуль пишет в лог и шлёт событие один раз за период | `tests/AdmissionTest.php::testCallThatDoesNotFitIsRefusedBeforeProviderAndAnnouncedOnce`, `tests/AdmissionTest.php::testStopHoldsUntilPeriodEndsEvenWhenReservesComeBack`, `tests/AdmissionTest.php::testBudgetThresholdsAreLoggedByTheModuleOncePerEvent` |
| Последний остаток — одному вызову | Восемь одновременных процессов на MySQL пытаются занять остаток, которого хватает на один вызов: проходит ровно один. Проверка бюджета и открытие строки журнала идут одной транзакцией под замком строки бюджета | `tests/MySql/AdmissionRaceTest.php::testOnlyOneOfParallelCallsGetsTheLastRemainder` (группа `mysql`) |
| Лимиты человека | Сообщений в час и в день, рублей в день, длина сообщения и диалога, рубли на один ход, общий дневной предел гостей, доля навыка | `tests/AdmissionTest.php::testPersonIsLimitedByTurnsPerHourWhateverTheDialog`, `tests/AdmissionTest.php::testDayLimitsCountTurnsAndRoubles`, `tests/AdmissionTest.php::testTooLongMessageAndTooLongDialogDoNotReachModel`, `tests/AdmissionTest.php::testCallThatWouldPushTurnOverItsRubleCapIsRefusedAndJournaled`, `tests/AdmissionTest.php::testAllGuestsTogetherHaveTheirOwnDayLimit`, `tests/AdmissionTest.php::testSkillSpendsOnlyItsShare` |
| Прогон в обход лимитов недоступен | Вызов с признаком эталонной кампании вне `Admission::withEvalBudget()` или под чужой меткой получает отказ `eval_outside_run` | `tests/AdmissionTest.php::testEvalCallsOutsideACampaignOrUnderAForeignLabelAreRefused` |
| Сбой кончается заготовленным текстом | Сбой провайдера и базы при допуске даёт заготовленный текст навыка, сбой поиска — передачу вопроса специалисту, сбой инструмента — карточку с пометкой «не получилось показать», и ни один не выходит исключением. Выключатели проверяются перед каждой попыткой | `tests/TurnRunnerTest.php::testProviderFailureGivesTemplateAndOffersRetry`, `tests/AdmissionTest.php::testDatabaseFailureDuringAdmissionGivesFallbackNotException`, `tests/AiTunnelGatewayTest.php::testSwitchIsCheckedBeforeEveryAttempt` |
| Классификатор не отбирает ответ при сбое | Не пришло решение или классификатор упал: человек получает обычный ответ | `tests/ClassifierTest.php::testBrokenOrSilentClassifierNeverCostsThePersonTheirAnswer` |

### Хранение переписки

Действует, когда задан `conversation_store` ([хранение переписки](conversations.md)).

| Гарантия | Что это значит | Чем доказано |
| --- | --- | --- |
| Без настройки модуль переписку не хранит | При `conversation_store: null` (по умолчанию) в контейнере нет ни фасада `Conversation`, ни хранилища, ни команды очистки | `tests/ConfigKeysTest.php::testEmptyConfigurationHasNoProviderNoQuickActionsAndNoConversationStore` |
| Хранилище выбирает проект | `doctrine` подключает таблицу модуля и команду очистки; id сервиса подключает хранилище проекта, таблица модуля не используется | `tests/ConfigKeysTest.php::testDoctrineStoreBringsFacadeAndPurgeCommand`, `tests/ConfigKeysTest.php::testProjectStoreIsUsedByServiceId` |
| Ход читает историю из хранилища и пишет обе реплики | Второй ход видит первый из хранилища. В хранилище — оригинал текста, модель получает маскированный | `tests/ConversationTest.php::testTurnReadsHistoryFromStoreAndWritesBothMessagesWithRawText` |
| Несостоявшийся ход не попадает к модели | Ходы `failed`, `interrupted`, `cancelled` записываются для людей, но в историю для модели не идут | `tests/ConversationTest.php::testFailedTurnIsStoredForPeopleButHiddenFromTheModel` |
| Сбой чтения — без вызова модели | Хранилище не отдало историю: человек получает `fallback`, модель не вызывается, итог `failed` с причиной `store_unavailable`, в логе нет текста исключения | `tests/ConversationTest.php::testStoreThatCannotLoadStopsTheTurnWithFallbackAndNoCall` |
| Сбой записи не отбирает ответ | Хранилище не приняло запись: ответ возвращается, `Reply::$persisted = false`, сообщения остаются в `Reply::$messages` для повторной записи, в логе нет текста | `tests/ConversationTest.php::testStoreThatCannotAppendStillAnswersAndReportsIt` |
| Сообщение без служебных полей читается | Реплика, записанная в CRM мимо модуля, без `meta`, приходит ходу как обычная | `tests/ConversationTest.php::testMessageWrittenByTheCrmWithoutMetaIsReadable` |
| Формат с версией | `Message::toArray()` и `fromArray()` переводят сообщение туда и обратно без потерь; запись с версией формата новее известной отклоняется | `tests/ConversationTest.php::testFormatRoundTripsAndRejectsNewerVersions` |
| Контракт хранилища | Пустой диалог пуст, порядок и все поля сохраняются, `$limit` даёт последние сообщения, повтор записи с тем же `id` не дублирует, диалоги не смешиваются. Контракт прогоняется на хранилище в памяти, на SQLite и на MySQL | `src/Test/ConversationStoreContractTestCase.php` в `tests/InMemoryConversationStoreTest.php`, `tests/ConversationStoreTest.php`, `tests/MySql/DoctrineConversationStoreTest.php` (группа `mysql`) |
| Удаление и срок хранения | `forget()` удаляет один диалог, `xdep:ai:conversations:purge --older-than-days=N` — сообщения старше срока; без срока команда ничего не удаляет | `tests/ConversationStoreTest.php::testForgetRemovesOneConversationAndPurgeRemovesOldMessages` |

### Страницы настроек, SQL, схема

| Гарантия | Что это значит | Чем доказано |
| --- | --- | --- |
| Каждая страница — только администратору ИИ | Проверка перебирает все маршруты модуля, новый маршрут попадает в неё сам: без входа — 401, без роли модуля — 403 | `tests/AdminSecurityTest.php::testEveryRouteRequiresLogin`, `tests/AdminSecurityTest.php::testEveryRouteRequiresTheModuleRole` |
| Изменение — только с CSRF-токеном | Каждый изменяющий маршрут без верного токена отвечает 403, таблицы модуля не меняются | `tests/AdminSecurityTest.php::testEveryChangingRouteRefusesWithoutCsrfTokenAndChangesNothing` |
| Чужой текст экранирован | Текст из журнала, причин и параметров запроса выводится на каждой странице экранированным. В шаблонах нет `\|raw` и отключения экранирования | `tests/AdminSecurityTest.php::testForeignTextIsEscapedOnEveryPage`, `tests/SecurityRulesTest.php::testTemplatesDoNotSwitchOffEscaping` |
| SQL не собирается из переменных | Значения в SQL модуля передаются параметрами. Исключения — имена и готовые фрагменты из литералов, перечислены в тесте с причиной | `tests/SecurityRulesTest.php::testSqlIsNotAssembledFromVariables` |
| Миграция владеет только своими таблицами и обратима | Миграция создаёт и удаляет только таблицы `xdep_ai_*`; на MySQL установка, откат и повторная установка дают ровно описанную схему | `tests/ModuleContractTest.php::testP8MigrationsAreReversibleAndOwnOnlyPrefixedTables`, `tests/MySql/MigrationTest.php::testUpDownUpLeavesExactlyTheMigrationSchema` (группа `mysql`) |

Одна проверка закрывает сразу несколько строк: «канареечный» тест кладёт в карточку, подпись, идентификатор владельца и текст исключения уникальные метки и ищет их в запросе к провайдеру, журнале, логе и событии (`tests/CanaryTest.php::testP11CanariesNeverReachProviderJournalLogOrEvent`). Запустить его можно в клоне репозитория: `vendor/bin/phpunit --filter Canary` (в вашем проекте эта команда запустит ваши тесты, а не тесты модуля). Проверку на своём пути хода — контроллер, хранилище переписки, логи приложения — повторите своим тестом по той же схеме после каждого изменения этого пути.

### Фото во входе

| Гарантия | Что это значит | Чем доказано |
| --- | --- | --- |
| Чат-модель не получает фото | В запросе чат-модели нет картинок, только текст и пометки проекта к фото — в текущем ходе и в следующих | `tests/ImageTurnTest.php::testAcceptedPhotoReachesTheChatModelAsANoteOnly`, `tests/ImageTurnTest.php::testNextTurnSeesNotesOfAcceptedPhotosButNoPhotos` |
| Ответ осмотра не попадает к человеку | Ответ модели осмотра (JSON) не идёт в ленту человека, а в историю попадают только значения схемы и вердикты | `tests/ImageTurnTest.php::testDocumentOnAnyPhotoRefusesTheMessageWithoutAskingTheProject`, `tests/ImageTurnTest.php::testRefusedPhotoTurnStaysInHistoryAndCountsAsATurn` |
| Документ в кадре — отказ | Если осмотр отметил документ или банковскую карту хотя бы на одном фото, реплика отклоняется, а решение проекта не спрашивается | `tests/ImageTurnTest.php::testDocumentOnAnyPhotoRefusesTheMessageWithoutAskingTheProject`, `tests/ImageTurnTest.php::testDocumentWinsOverAProjectThatWouldFail` |
| Байты фото не выходят из шлюза | Base64 нет в `ChatResponse::$payload`, в журнале вызовов и в событии `TurnFinished` | `tests/AiTunnelGatewayTest.php::testPictureIsReservedByItsTokensNotByBase64LengthAndNeverLeavesTheGateway`, `tests/ImageTurnTest.php::testNoPhotoBytesInJournalOrTurnEvent` |
| Ответ осмотра проверяется | Число наблюдений равно числу фото, значения — по схеме, обрезанный ответ отклоняется | `tests/ImageTurnTest.php::testObservationCountMustMatchThePhotos`, `tests/ImageTurnTest.php::testTruncatedOrOffSchemaObservationIsRejected` |

### Чего модуль не обещает

- **Имена, адреса и всё, что человек сказал словами.** Маскировка узнаёт только данные по формату. Текст человека уходит модели как есть, за вычетом форматных данных. У провайдера может быть своя маскировка на ключе, её стоит включить второй линией.
- **Сырой текст в хранилище переписки.** Хранилище получает оригинал, не маскированный: с `conversation_store: doctrine` персональные данные лежат в `xdep_ai_message`. Срок хранения и удаление — обязанность проекта.
- **Порядок параллельных ходов одного диалога.** Фасад `Conversation` их не упорядочивает: два одновременных хода прочтут одну историю, записи лягут вперемешку. Очередь по номеру диалога ставит проект.
- **Ходы `refused` и `waiting` в хранилище.** По коду фасад записывает при `refused` реплику и заготовленный ответ, при `waiting` — только реплику, и оба видны модели в следующем ходе. Отдельного теста на эти два итога нет.
- **Содержимое сведений.** Текст `Evidence` не маскируется: в сведениях нужны телефоны из базы знаний. Модуль не проверяет, что в них нет данных человека.
- **Текст рядом с карточкой.** Модуль не видит карточку и не сверяет с ней ответ по сведениям: ответ может закончиться фразой «сумму уточнит специалист», хотя сумма в карточке ниже.
- **Точность осмотра фото.** Модель может ошибиться в значениях схемы, пропустить документ в кадре или переставить наблюдения между фото: модуль проверяет только их число и форму. Надпись на фото может повлиять на то, какие значения выберет модель.
- **Фото с документом у провайдера.** Фото уходит провайдеру до того, как осмотр заметит документ: отказ случается после вызова.
- **Каждое слово ответа.** Код проверяет наличие и годность ссылки на сведения, а правило «отвечай только по ним» остаётся для модели.
- **Вызов инструмента.** Модель иногда не вызывает инструмент там, где должна: человек получает передачу специалисту вместо карточки.
- **Адрес провайдера.** Без `base_url` шлюз, по коду, отказывает так же, как без ключа (`no_key`). Тест проверяет только случай без ключа.
- **Сбой получателя `BudgetAlert`.** По коду он пишется в лог по классу, файлу и строке и не мешает вызову. Теста нет.

## Опасные точки

Каждая из них в проекте ломает защиту, которую иначе держит модуль.

### Логировать `TurnResult` или событие целиком

Результат хода содержит данные карточек (`shown[].widget.data`), тело запроса к провайдеру (`response->payload`: история и реплика) и тексты найденных сведений (`evidence`). Модуль убирает данные виджетов и тело запроса только из события `TurnFinished`. То же относится к `Reply` фасада `Conversation`: в нём `TurnResult` и сообщения с сырым текстом.

- В лог и в трассировку берите поля: `turnId`, `skill`, `status`, `reason`, `settingsVersion`, имена инструментов (`shown[].tool`).
- Не пишите в лог `$result`, `$reply`, `print_r()`, `json_encode()`, `serialize()` от них.
- Событие `TurnFinished` тоже целиком не логируйте. В `userText` форматные данные заменены метками, а имена и адреса остаются. Подписчик, который сохраняет текст, отвечает за срок хранения.

### Положить персональные данные в параметры публичного инструмента

Параметры вызова задаёт модель по тексту человека. Они приходят инструменту, записываются в историю (`arguments`), а следующий ход возвращает их модели и провайдеру (`tests/HistoryTest.php::testTurnWrittenByHistoryIsReadByTheNextTurn`).

- Параметры публичного инструмента — это город, режим, категория. ФИО, телефон, адрес, паспорт и подобное параметрами быть не должны.
- Идентификатор заказа допустим как параметр, но он уходит провайдеру и лежит в истории. Ищите его только среди данных владельца и не считайте секретом.
- Личные инструменты (`guests: false`) параметров не принимают, а владельца берут из `Subject`. Это проверяет конструктор `AsAiTool`.

### Отдать персональные сведения через `GroundingProvider` или `KnowledgeSource`

Модуль не маскирует `Evidence::$text` и не знает, чьи это данные. Всё, что вернёт `GroundingProvider::find()`, получит модель, а её ответ по сведениям увидит любой собеседник. Сведения попадают и в `TurnResult::$evidence`, а значит в событие.

- Данные одного человека через поставщика сведений не отдавайте. Они идут только виджетом, с проверкой владельца.
- Для сущностей Doctrine в `rag-bundle` помечайте персональные поля `#[Personal]`: сущность хотя бы с одним таким полем не индексируется вовсе, а поле без `#[Field]` не читается (тесты `EntityReaderTest` в репозитории `rag-bundle`).
- Для собственного `KnowledgeSource` или `GroundingProvider` такой защиты нет: отдавайте только то, что можно показать любому посетителю.

### Хранить переписку без политики хранения

Где бы ни лежала переписка — в `xdep_ai_message` (`conversation_store: doctrine`), в CRM или в таблице проекта, — там сырой текст людей: модуль маскирует данные на пути к модели, в журнал, лог и событие, но не в хранилище. В журнале вызовов, в событии и в запросе к провайдеру сырых данных нет.

- Задайте срок хранения: с `doctrine` — `xdep:ai:conversations:purge --older-than-days=N` по расписанию, в своём хранилище — своим регламентом.
- Удаление по запросу человека: `DoctrineConversationStore::forget($conversationId)` для каждого его диалога. Связь «человек → диалоги» модуль не хранит, её ведёт проект.
- Доступ к переписке — только тем, кому она нужна по работе.

### Вызывать эталонную кампанию на живом трафике

`xdep:ai:eval` ходит к настоящей модели и стоит денег, поэтому у команды есть потолок `--max-rub`. Для вызовов кампании не действуют личные лимиты человека, а общий бюджет ограничивает их, только если он задан. Модуль допускает такие вызовы лишь внутри `Admission::withEvalBudget()` и под меткой прогона (`tests/AdmissionTest.php::testEvalCallsOutsideACampaignOrUnderAForeignLabelAreRefused`).

- Не оборачивайте обработку реального запроса человека в `withEvalBudget()`: лимиты человека на такой ход не действуют.
- Запускайте `xdep:ai:eval` в отдельном тестовом приложении и БД с явно заданным `--max-rub`. Прогон пишет в журнал приложения и расходует бюджет ключа провайдера.
- `TurnRunner::rehearse()` входит в публичный контракт, потому что им пользуется команда `xdep:ai:eval`, но вне кампании вызов получает отказ `eval_outside_run`. Из живого потока его не вызывают.

### Писать в журнал напрямую

Строка журнала вызова и дневной итог (`xdep_ai_day`) правятся одной транзакцией модуля. Бюджет считается по дневным итогам.

- Не добавляйте, не правьте и не удаляйте строки `xdep_ai_call` и `xdep_ai_day` своим SQL или своими сущностями. Методы записи `CallJournal` помечены `@internal`.
- Если журнал всё же правили мимо модуля, итоги за текущие неделю и месяц пересчитывает `php bin/console xdep:ai:reconcile --rebuild-days`.

### Включить профилировщик Symfony на проде

Не проверено: что именно профилировщик сохранит из запросов модуля к провайдеру. У модуля свой HTTP-клиент `xdep_ai.http_client`, потому что общий клиент в режиме отладки записывает запросы вместе с заголовками. Отключайте профилировщик на проде.

## Чек-лист безопасности для проекта

Пункты, которые модуль за вас не сделает.

1. **Личность только из сессии.** `Subject::person($id, $label)` собирайте по серверной сессии. Не берите `$id` из тела запроса, адреса или от модели. Модель назвать владельца не может (`tests/ToolTurnTest.php::testMalformedCallsAndUnexpectedOwnerCannotOpenWidgets`).
2. **Номер диалога только из сессии или своих записей.** Тот, кто подставит чужой номер диалога, прочтёт его историю через ответы модели.
3. **ФИО и телефон только из профиля.** Модель карточек не видит и имени не знает. Обращение по имени и телефон показывайте из профиля: в виджете или подписью над карточкой (`Widget::$caption` идёт только человеку: `tests/CanaryTest.php::testP11CanariesNeverReachProviderJournalLogOrEvent`). Не просите модель назвать их из реплики.
4. **Сумма считается кодом.** Число, которое человек увидит, считает проект и отдаёт готовой фразой через `PersonalCardFacts::fact()` (`tests/PersonalFactsTest.php::testModelSeesOnlyFactKeysAndPersonGetsPhraseOverTheCard`). Не просите модель посчитать или пересказать сумму: текст с цифрами рядом с карточкой человек не увидит (`tests/ToolTurnTest.php::testUncheckedTextNeverComesWithWidget`).
5. **Идентификаторы кнопок ищутся среди данных владельца.** Когда приходит клик, найдите объект по паре «владелец + идентификатор» и отвечайте «не найдено», если пары нет.
6. **Ответы с карточками — `Cache-Control: private, no-store`.** Это относится к JSON с виджетами и к повторному показу ленты. Заголовок задаёт контроллер проекта.
7. **Тесты с двумя клиентами.** Для каждого инструмента с данными напишите тест: клиент A запрашивает данные, клиент B не получает ни их, ни их следов в ответах и кнопках. Образец приёма — `tests/ToolTurnTest.php::testToolWithParametersForKnownClientChecksWhoAsksItself`.
8. **Текст сотрудника — через `Conversation::staffSaid()` или `History::staff()`.** Они маскируют текст на пути к модели. По коду `TurnRunner` маскирует при чтении только реплики с ролью `user`, поэтому реплика помощника, собранная руками, уйдёт модели как есть. Теста на это нет, так что не собирайте такие записи сами.
9. **Метка собеседника постоянная и без персональных данных.** Лимиты человека считаются по метке. Используйте отпечаток внутреннего номера (например, `hash_hmac` с секретом проекта). За обратным прокси назовите доверенные прокси (`trusted_proxies`): иначе адрес у всех гостей один и общий лимит гостей кончится у первого же.
10. **Своё хранилище переписки — с контрактным тестом** (`ConversationStoreContractTestCase`), сроком хранения и удалением по запросу.
11. **Не логируйте результат хода целиком** (см. «Опасные точки»).
