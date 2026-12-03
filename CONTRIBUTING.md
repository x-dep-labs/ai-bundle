# Участие в разработке

Спасибо, что хотите помочь. Правила и причины, по которым они такие, — в [docs/bundle-development.md](docs/bundle-development.md): принципы модуля, типичные ошибки разработчиков бандлов Symfony и проверка, которая не даёт каждую из них допустить.

Границы модуля, обязанности приложения и практики работы с контрактом описаны в [руководстве разработчика](docs/development.md).

## Рабочее место

Нужны PHP 8.4+, Composer, `make` и Docker (Docker — только для `make smoke` и `make gitleaks`).

```bash
git clone https://github.com/x-dep-labs/ai-bundle.git
cd ai-bundle
make install tools   # зависимости пакета и инструменты QA (tools/qa)
make qa              # то же, что проверяет CI
```

Без PHP на машине подставьте свои команды: `make qa PHP_BIN="docker run ... php" COMPOSER_BIN="docker run ... composer"`.

## Что запускать

| Когда | Команда |
| --- | --- |
| Правка одного класса | `vendor/bin/phpunit --filter ИмяТеста` |
| Перед коммитом | `make qa` |
| Правка SQL, миграции, блокировок | `make test-mysql` с `XDEP_TEST_MYSQL_URL=mysql://user:pass@host:3306/db` |
| Правка установки, конфигурации, маршрутов | `make smoke SYMFONY=7.4` и `make smoke SYMFONY=8.1` |
| Перед выпуском версии | `make release-check` |

Обычный набор `make test` работает с локальной SQLite без сети и запущенного приложения. Пропущенный тест, предупреждение и депрекация считаются провалом.

Список публичных типов `tests/fixtures/public-api.txt` ведётся вручную. Для согласованного изменения регенерируйте `contract.txt` и `model-text.txt` командой `XDEP_UPDATE_SNAPSHOTS=1 vendor/bin/phpunit --filter 'ModuleContractTest|ModelTextTest'` и проверьте diff. Изменения `contract.txt` опишите в CHANGELOG.md и UPGRADE.md. Для изменения `model-text.txt` приложите к PR прогон `xdep:ai:eval` до и после.

## Pull request

Один PR — одна причина изменения. Шаблон PR содержит чек-лист ревью; пункты, которые нельзя проверить автоматически, отметьте сами. О найденной уязвимости пишите не в issue, а по [SECURITY.md](SECURITY.md).
