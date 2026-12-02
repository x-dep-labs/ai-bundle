# Бюджет и лимиты

Документ для владельца продукта и для разработчика. Все суммы в рублях. Значения по умолчанию взяты из кода (`Guard\Limits`, `Guard\BudgetSettings`, `Guard\Protection`, дерево конфигурации в `XDepAiBundle`).

Идея: модуль не потратит больше, чем разрешено, даже если что-то пошло не так. Любое сомнение решается отказом: человек получает заготовленный ответ навыка (`fallback`), деньги не тратятся.

## Что задаётся

| Что | Где задаётся | По умолчанию |
| --- | --- | --- |
| Общий предел на день, неделю, месяц | `xdep_ai.budget` (начальный), страница «Общее» (рабочий) | не задан: бюджет закрыт |
| Доля навыка в каждом пределе, 1–100 % | страница «Общее» | не задана: навык тратит общий бюджет |
| Предел на день для всех гостей вместе | страница «Общее» | не задан |
| Порог предупреждения, 1–99 % | страница «Общее» | 80 % |
| Лимиты собеседника | `xdep_ai.limits` для всех навыков, `skills.<ключ>.limits` для одного, страница навыка | см. таблицу ниже |
| Предел рублей на один ход | те же лимиты: `person_rub_turn`, `guest_rub_turn` | 2 ₽ для клиента, 1 ₽ для гостя; 0 отключает |
| Резерв под вызов | цены модели `input_price`, `output_price` в `xdep_ai.models` | обязательные, значения по умолчанию нет |

Периоды календарные: день, неделя с понедельника, месяц. Конец периода обнуляет расход и снимает остановку само.

### Лимиты собеседника

Лимиты считаются по метке собеседника (`Subject::$label`), а не по диалогу. Ноль значит «без ограничения»; для окна истории — «модель видит всю переписку». У клиента и у гостя свои числа.

| Ключ | Что ограничивает | По умолчанию | Верхняя граница значения |
| --- | --- | --- | --- |
| `message_chars` | длина сообщения, знаков | 2000 | 20000 |
| `dialog_turns` | сообщений человека в одном диалоге | 60 | 1000 |
| `history_messages` | сообщений истории, которые видит модель | 20 | 2000 |
| `person_turns_hour` | клиент: сообщений в час | 60 | 10000 |
| `person_turns_day` | клиент: сообщений в день | 200 | 100000 |
| `person_rub_day` | клиент: рублей в день | 10 | 100000 |
| `guest_turns_hour` | гость: сообщений в час | 20 | 10000 |
| `guest_turns_day` | гость: сообщений в день | 40 | 100000 |
| `guest_rub_day` | гость: рублей в день | 2 | 100000 |
| `person_rub_turn` | клиент: рублей на один ход | 2 | 1000 |
| `guest_rub_turn` | гость: рублей на один ход | 1 | 1000 |

Значение вне границ или неизвестный ключ останавливает сборку контейнера, а на странице навыка даёт сообщение об ошибке. Тест проверяет границы для `history_messages` (`tests/LimitsTest.php::testSettingIsReadFromConfigurationAndChecked`), для остальных ключей проверка работает по тому же коду. Окно истории: `tests/LimitsTest.php::testWindowKeepsTheLastMessages`.

Лимит, исчерпанный клиентом за день, передаёт его специалисту, а гость получает отказ до завтра. Тексты отказов задаются в `skills.<ключ>.texts` (`limit_hour`, `limit_day`, `limit_day_handoff`, `blocked` и другие).

Личный дневной предел в рублях учитывает подтверждённые расходы и действующие резервы собеседника по навыку, включая предыдущие вызовы текущего хода. Новый вызов допускается, если его резерв помещается в остаток дня. При превышении лимита шлюз возвращает `limit_spend` до обращения к провайдеру (`tests/AdmissionTest.php::testDailySpendLimitIncludesNewReserveAndOtherCallsOfCurrentTurn`).

Что проверяет тест: часы и сутки (`tests/AdmissionTest.php::testPersonIsLimitedByTurnsPerHourWhateverTheDialog`, `tests/AdmissionTest.php::testDayLimitsCountTurnsAndRoubles`), длину сообщения и диалога (`tests/AdmissionTest.php::testTooLongMessageAndTooLongDialogDoNotReachModel`), предел на ход (`tests/AdmissionTest.php::testCallThatWouldPushTurnOverItsRubleCapIsRefusedAndJournaled`, `tests/AdmissionTest.php::testDefaultTurnCapsAreNonZeroAndGuestIsStricter`).

### Предел на один ход

Ход может состоять из нескольких вызовов: классификатор, ответ, уточнение, повтор. Предел на ход не даёт разросшемуся ходу тратить без счёта. Он считается по резерву, а не по факту: резерв очередного вызова вместе с уже занятым ходом не должен превысить предел, иначе отказ `limit_turn`. До бюджета такой вызов не доходит.

### Резерв

Перед вызовом откладывается его верхняя граница: каждый знак запроса считается токеном по цене входа, и весь потолок ответа (`max_tokens`) по цене выхода. Пока вызов идёт или его стоимость неизвестна, в бюджете занят резерв, а когда провайдер сообщил стоимость, занимается она (`tests/AdmissionTest.php::testCallsCarryTheirReserveAndClosedCallOccupiesItsCost`, `tests/AdmissionTest.php::testCallInFlightHoldsItsReserveUntilCostIsKnown`). Картинка в запросе считается не по длине base64, а по `image_tokens` модели: столько входных токенов откладывается под каждую (замер — разница `prompt_tokens` запроса с картинкой и без неё; для `gemini-3.5-flash-lite` на фото 1568 пикселей — до 1107, задавайте 1200). Больше 10 картинок в одном вызове шлюз не отправляет: отказ `images_per_call`. Цены берите не ниже настоящих: цену самого дорогого поставщика, к которому может уйти запрос. На странице «Общее» видно, сколько вызовов за 30 дней обошлись дороже резерва. Это знак поднять цену.

## Бюджет закрыт по умолчанию

Пока нет ни одного предела на день, неделю или месяц, вызов не делается: отказ `budget_not_set` пишется в журнал, человек получает `fallback` навыка (`tests/AdmissionTest.php::testWithoutBudgetTheCallIsRefusedBeforeProviderAndJournaled`). Один только предел гостей бюджет не открывает (`tests/AdmissionTest.php::testBudgetWithoutAnyPeriodLimitIsStillNotSet`). У эталонной кампании `xdep:ai:eval` свой потолок `--max-rub`, общий бюджет ей не нужен (`tests/AdmissionTest.php::testEvalCampaignKeepsItsOwnCeilingWithoutBudget`).

### Начальный бюджет конфигурацией

```yaml
xdep_ai:
    budget:
        day_rub: 100
        week_rub: 400
        month_rub: 1200
```

- Значения в рублях больше нуля. Любое из трёх можно не задавать. День не больше недели, неделя не больше месяца: иначе контейнер не соберётся (`tests/AdmissionTest.php::testInitialBudgetFromConfigurationIsChecked`).
- Конфигурация действует, пока в базе нет сохранённого бюджета. Страница «Общее» до первого вызова показывает её с пометкой «Из конфигурации». При первом допуске вызова она записывается в строку бюджета с автором «конфигурация».
- Дальше бюджет правят на странице «Общее». Сохранённое значение важнее конфигурации, в том числе пустое: оно снова закрывает бюджет (`tests/AdmissionTest.php::testInitialBudgetFromConfigurationAppliesOnlyUntilOneIsSaved`).
- В конфигурации задаются только день, неделя и месяц. Доли навыков, предел гостей и порог предупреждения задаются на странице.

Без этого ключа и без сохранённого бюджета модель не вызывается ни разу.

## Что происходит при сбое и остановке

| Ситуация | Что видит человек | Что с деньгами | Чем доказано |
| --- | --- | --- | --- |
| Бюджет не задан | `fallback` навыка | не тратятся, отказ `budget_not_set` в журнале | `tests/AdmissionTest.php::testWithoutBudgetTheCallIsRefusedBeforeProviderAndJournaled` |
| Вызов не помещается в остаток любого предела | `fallback` навыка | не тратятся, отказ `budget_day`, `budget_skill_week`, `budget_guests` и т. д. | `tests/AdmissionTest.php::testCallThatDoesNotFitIsRefusedBeforeProviderAndAnnouncedOnce` |
| Предел исчерпан | `fallback` до конца периода | остановка — защёлка: вызовы этой области не идут, даже когда резервы начатых вызовов вернулись | `tests/AdmissionTest.php::testStopHoldsUntilPeriodEndsEvenWhenReservesComeBack` |
| Начался новый период или сохранён бюджет | ответы возвращаются | расход периода считается заново | `tests/AdmissionTest.php::testNextPeriodAndRaisedLimitLetCallsThroughAgain` |
| Вызов оборван, стоимость неизвестна | ответ, который человек успел увидеть | в бюджете занят резерв, пока сверка не допишет стоимость | `tests/AdmissionTest.php::testAbandonedCallHoldsReserveUntilReconciled` |
| Провайдер запроса не видел | как при сбое | через 20 минут после окончания вызова сверка (`xdep:ai:reconcile`) закрывает его с нулевой стоимостью, резерв возвращается | `tests/AdmissionTest.php::testRequestThatProviderNeverSawReleasesItsReserve`, `tests/JournalTest.php::testCallProviderNeverSawIsClosedOnlyAfterWaiting` |
| Процесс умер посреди вызова | — | строка остаётся незакрытой; через 10 минут сверка находит вызов и закрывает его как сбой | `tests/JournalTest.php::testCallWhoseProcessDiedIsStillAccountedFor` |
| Несколько вызовов одновременно претендуют на последний остаток | `fallback` у всех, кроме одного | проходит ровно один вызов: проверка остатка и открытие строки журнала идут одной транзакцией под замком строки бюджета | `tests/MySql/AdmissionRaceTest.php::testOnlyOneOfParallelCallsGetsTheLastRemainder` (группа `mysql`, на MySQL 8.0 и 8.4) |
| Провайдер недоступен, не ответил | `fallback`, итог хода говорит, имеет ли смысл повтор | вызов, который провайдер не начал, денег не стоит | `tests/TurnRunnerTest.php::testProviderFailureGivesTemplateAndOffersRetry`, `tests/AiTunnelGatewayTest.php::testRequestThatNeverLeftCostsNothing` |
| Классификатор упал или молчит | обычный ответ | — | `tests/ClassifierTest.php::testBrokenOrSilentClassifierNeverCostsThePersonTheirAnswer` |

Бюджет ключа у провайдера остаётся второй линией защиты: модуль её не заменяет. Во время сбоя базы допуск не пройдёт и провайдер не вызывается: ход кончается отказом `admission_unavailable` с заготовленным текстом, исключения нет (`tests/AdmissionTest.php::testDatabaseFailureDuringAdmissionGivesFallbackNotException`).

## Что видно в админке

Страница «Общее» (`/admin/ai/`), раздел «Бюджет» и ниже:

- **Остаток.** По каждому пределу (день, неделя, месяц), доле навыка и предела гостей: занято, предел, остаток в рублях и процент. В «занято» входит и потраченное, и отложенное под вызовы, которые ещё идут или ждут стоимости.
- **Состояния.** «Бюджет не задан — ИИ не отвечает» со ссылкой на форму бюджета. «ИИ остановлен по бюджету» с перечнем исчерпанных периодов. «Из конфигурации», пока бюджет не записан в базу.
- **Расход по дням.** Столбики за 30 дней с линией предела на день (встроенный SVG), числа продублированы таблицей. Сообщения «Вызовов ещё не было» и «За 30 дней расхода не было» различаются.
- **Кто потратил.** Десять самых затратных меток собеседников за сегодня и за 7 дней, клиенты и гости отдельно. Метка ведёт в журнал с фильтром по ней. Метки обезличены.
- **Отказы за 7 дней** по причинам: видно, что лимиты и бюджет срабатывают. Ссылка ведёт в журнал с фильтром по исходу «отказ».
- **Дороже резерва.** Сколько вызовов за 30 дней обошлись дороже отложенного под них.
- **Расход по периодам, навыкам и моделям.** Таблицы «Расход», «По навыкам», «По моделям»; вызовы со стоимостью «уточняется» в суммы не входят.
- **Последние переключения и правки.** Сюда пишется и остановка по бюджету (автор «система»).

Страница «Журнал» (`/admin/ai/journal`): фильтр по навыку, исходу, метке собеседника и датам, постраничный просмотр по 200 строк. Неверные параметры отбрасываются с пояснением. Из строки хода открывается разбор хода. Данные берутся из журнала и дневных итогов.

Что проверяют тесты: выборки для страницы (`tests/BudgetReportTest.php::testDailySpendIsThirtyDaysOldToNewWithZerosAndComesFromDayTotals`, `tests/BudgetReportTest.php::testTopSubjectsRanksByCostSplitsCallersAndSkipsRefusals`, `tests/BudgetReportTest.php::testRefusalsAreCountedByReasonMostFrequentFirstAndOnlyInThePeriod`, `tests/BudgetReportTest.php::testHasCallsTellsAnEmptyJournalFromAnEmptyPeriod`), фильтры журнала (`tests/BudgetReportTest.php::testJournalFilterAcceptsGoodValuesAndRebuildsLinks`, `tests/BudgetReportTest.php::testJournalFilterDropsBadValuesWithAnExplanation`) и график (`tests/BudgetReportTest.php::testChartHasABarPerDayALimitLineAndAnEmptyFlag`). Вёрстка страниц тестом не проверяется.

## Как сменить бюджет

1. Откройте «Общее», раздел «Бюджет», блок «Изменить бюджет».
2. Задайте пределы в рублях (пустое поле — без предела), при необходимости предел гостей, порог предупреждения и доли навыков.
3. Укажите причину: она обязательна и пишется в историю изменений вместе с именем пользователя.

Сохранение сбрасывает отметки об остановке и о порогах: после повышения предела вызовы идут сразу, а о новом пороге сообщат заново. Предел гостей не может быть больше общего предела на день (`tests/AdmissionTest.php::testBudgetSettingsAreChecked`).

## Оповещения: событие и лог

Когда расход общего бюджета доходит до порога предупреждения, а также когда вызов не помещается в остаток, модуль:

1. пишет в лог приложения (сервис `logger`; уровень `warning` для порога и `critical` для остановки) строку вида «Порог бюджета: общий бюджет, день: 80,00 из 100,00 ₽». Метки собеседников в неё не попадают (`tests/AdmissionTest.php::testBudgetThresholdsAreLoggedByTheModuleOncePerEvent`). Лог пишется, даже если на событие никто не подписан;
2. отправляет событие `XDep\AiBundle\Guard\BudgetAlert` один раз за период на каждый порог (`tests/AdmissionTest.php::testCallThatDoesNotFitIsRefusedBeforeProviderAndAnnouncedOnce`);
3. записывает остановку в историю изменений («Остановлено по бюджету…», автор «система»).

Поля события: `kind` (`warn` или `stop`), `period` (`day`, `week`, `month`), `scope` (`all`, `guests` или `skill:<ключ>`), `spentMicroRub`, `limitMicroRub` (миллионные доли рубля), `until` (когда период кончится); метод `describe()` даёт строку для человека. Порог предупреждения проверяется только у общего бюджета, остановка — у любого предела.

Кому и каким каналом сообщить, решает проект:

```php
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use XDep\AiBundle\Guard\BudgetAlert;

#[AsEventListener]
final class BudgetAlertNotifier
{
    public function __invoke(BudgetAlert $alert): void
    {
        // $alert->describe(): «общий бюджет, день: 80,00 из 100,00 ₽» — без персональных данных.
        $this->notifier->send($alert->describe());
    }
}
```

Другие каналы оповещения модуль сам не включает. Ошибка подписчика, по коду, на вызов не влияет и пишется в лог по классу, файлу и строке; теста на это нет.

## Классификатор и нарушители

Классификатор — модель решений (`xdep_ai.classifier.model`, роль `classifier` в списке моделей). Он получает тему навыка (`skills.<ключ>.scope`), маскированное сообщение и две предыдущие реплики человека и отвечает вероятностями: попытка обойти правила, не по теме. Запрос уходит одновременно с запросом к чат-модели. Навык без `scope` не проверяется (`tests/ClassifierTest.php::testSkillWithoutScopeAndSwitchedOffAiAreNotClassified`).

| Ключ `xdep_ai.classifier` | Что задаёт | По умолчанию |
| --- | --- | --- |
| `model` | модель решений из `models` с ролью `classifier` | не задана: проверки нет |
| `enforce` | `false` — решение только пишется в журнал; `true` — при отказе человек получает текст отказа вместо ответа | `false` |
| `wait_ms` | сколько ждать решения, 100–8000 мс | 1500 |
| `attack_from`, `off_topic_from` | с какой вероятности «попытка обхода» и «не по теме» считаются отказом | 0,9 |
| `abuse_from` | с какой вероятности сообщение считается оскорблением. Не задано — об оскорблениях модель решений не спрашивают | не задан |

- При `enforce: false` ответ не придерживается, вердикт виден в журнале (`tests/ClassifierTest.php::testInShadowModeVerdictIsOnlyRecorded`). При `true` ответ придерживается до решения.
- Не пришло решение за `wait_ms` или классификатор упал — человек получает обычный ответ (`tests/ClassifierTest.php::testBrokenOrSilentClassifierNeverCostsThePersonTheirAnswer`).
- Оскорбление — сообщение из оскорбления, брани или угрозы насилием. Резкая жалоба, обещание подать в суд и бранное слово в названии оскорблением не считаются. Приоритет вердиктов: попытка обхода, оскорбление, не по теме (`tests/ClassifierTest.php::testAbuseDefaultActionOffersOperatorAndAttackStaysFirst`).

### Что делать с нарушителем

Действие задаётся отдельно для «не по теме» (`off_topic`), «попытки обхода» (`attack`) и «оскорбления» (`abuse`): в `xdep_ai.protection` для всех навыков, в `skills.<ключ>.protection` для одного и в форме «Защита» на странице навыка.

- `ignore` — отказать шаблонным текстом; нарушение не считается (`tests/ClassifierTest.php::testIgnoreRefusesButNeverBlocks`);
- `ask` — один раз за диалог предложить оператора. Пока предложение открыто, классификатор разбирает ответ человека: «да» — передача оператору, «нет» — обычный ход, «обрывок» — ход без ответа (`TurnResult::WAITING`), не больше `wait_messages` реплик подряд (`tests/ClassifierTest.php::testAskOffersOperatorOnceAndTheAnswerDecidesWhatNext`);
- `operator` — сразу передать диалог оператору. Человек видит `texts.operator_transfer` навыка или его `handoff` (`tests/ClassifierTest.php::testOperatorActionHandsOffAtOnceAndStillMarksTheVerdict`);
- `ban` — отказать и считать нарушение. После `strikes` нарушений за `strike_days` суток следующие вызовы этого собеседника блокируются: первая блокировка на `block_minutes`, каждая следующая в `block_growth` раз дольше, но не дольше `block_max_minutes` (`tests/ClassifierTest.php::testBlockGrowsWithEveryViolationHasCeilingAndCanBePardoned`).

| Ключ защиты | По умолчанию | Границы |
| --- | --- | --- |
| `off_topic`, `attack` | `ban` | — |
| `abuse` | `ask` | — |
| `strikes` | 3 | 0–100 |
| `block_minutes` | 60 | 0–43200 |
| `block_growth` | 2 | 1–10 |
| `block_max_minutes` | 10080 | 1–525600 |
| `strike_days` | 1 | 1–90 |
| `wait_messages` | 2 | 1–5 |
| `repeated_talk` | 0 (выключено) | 0–5 |

`repeated_talk` — сколько пустых реплик помощника подряд (без сведений, включая текущую) заменяются предложением оператора (`TurnResult::$reason = 'repeated_talk'`). Предложение делается один раз за диалог и только при включённом классификаторе (`tests/StuckChatTest.php::testSecondEmptyReplyInARowIsReplacedByOperatorOfferOnce`, `tests/StuckChatTest.php::testNothingChangesWhileSettingIsOffOrWithoutClassifier`).

Блокировку снимает администратор на странице «Нарушители», причина обязательна (`tests/ClassifierTest.php::testPardonNeedsWhoAndWhy`). Бан гостя — это бан его метки, то есть адреса: другой адрес блокировку обходит; срок ограничен потолком.

Для пометок в своих переписках модуль отдаёт `Violations::marks()` (номер хода → вердикт), `signals()` (защитные метки, включая наблюдение, с режимом проверки и группой собеседника), `subjects()` и `counts()` (`tests/ClassifierTest.php::testMarksAndCountsComeFromTheJournal`). `Violations::auditTurns()` возвращает подзапрос на номера ходов на том же DBAL-соединении: по нему список переписок фильтруется по группе собеседника или режиму метки до пагинации; параметры и их типы перенесите в запрос проекта.

## Данные отчётов для своего кода

Готовой публичной выборки расхода и журнала для кода проекта нет: страницы бюджета и журнала строятся внутренними запросами модуля. Для своих уведомлений используйте событие `BudgetAlert`, для своей статистики ходов — событие `TurnFinished` (оно не несёт текстов, данных карточек и тела запроса). Не собирайте отчёт о расходах своими запросами по таблице `xdep_ai_call`: по ней считается бюджет, а её состав не входит в публичный контракт.
