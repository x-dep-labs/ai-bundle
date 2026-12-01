# Все проверки пакета — здесь; CI только вызывает эти цели, поэтому локально запускается то же самое.
# Нужны php 8.4+ и composer в PATH (или свои команды: make qa PHP_BIN=... COMPOSER_BIN=...).
#
#   make install tools   зависимости пакета и инструменты QA (tools/qa, отдельно от пакета)
#   make qa              QA-гейт: состав composer.json, стиль, PHPStan, зависимости, тесты, состав архива
#   make test-lowest     тесты на нижних версиях зависимостей (меняет vendor; потом make install)
#   make test-mysql      группа mysql на настоящей MySQL: XDEP_TEST_MYSQL_URL=mysql://user:pass@host:3306/db
#   make security        security-гейт: composer audit, публичная проверка данных, приватный словарь, gitleaks
#   make smoke           установка в чистый symfony/skeleton так, как это сделает проект (нужны docker и сеть)
#   make release-check   всё вместе перед выпуском версии

PHP_BIN ?= php
COMPOSER_BIN ?= composer
# Файл Composer для разработки; rag-bundle рядом с неопубликованным ai-bundle берёт composer.dev.json.
COMPOSER_FILE ?= composer.json
SYMFONY ?= 7.4

.PHONY: install tools qa validate cs cs-fix stan deps test test-lowest test-mysql archive security audit public denylist gitleaks smoke release-check

install:
	COMPOSER=$(COMPOSER_FILE) $(COMPOSER_BIN) update --no-interaction --no-progress

tools:
	$(COMPOSER_BIN) install --working-dir=tools/qa --no-interaction --no-progress

qa: validate cs stan deps test archive

validate:
	$(COMPOSER_BIN) validate --strict composer.json
	$(PHP_BIN) -r '$$j = json_decode(file_get_contents("composer.json"), true); $$bad = array_intersect(["repositories", "minimum-stability", "version"], array_keys($$j)); if ($$bad) { fwrite(STDERR, "В опубликованном composer.json не место ключам: ".implode(", ", $$bad)."\n"); exit(1); }'

cs:
	$(PHP_BIN) tools/qa/vendor/bin/php-cs-fixer check --diff --show-progress=none --using-cache=no

cs-fix:
	$(PHP_BIN) tools/qa/vendor/bin/php-cs-fixer fix --show-progress=none

stan:
	$(PHP_BIN) -d memory_limit=1G tools/qa/vendor/bin/phpstan analyse --no-progress

deps:
	$(PHP_BIN) tools/qa/vendor/bin/composer-require-checker check --config-file=tools/qa/require-checker.json $(COMPOSER_FILE)

test:
	$(PHP_BIN) vendor/bin/phpunit

test-lowest:
	COMPOSER=$(COMPOSER_FILE) $(COMPOSER_BIN) update --prefer-lowest --prefer-stable --no-interaction --no-progress --with 'symfony/framework-bundle:$(SYMFONY).*'
	$(PHP_BIN) vendor/bin/phpunit

test-mysql:
	@test -n "$$XDEP_TEST_MYSQL_URL" || { echo "Задайте XDEP_TEST_MYSQL_URL" >&2; exit 1; }
	$(PHP_BIN) vendor/bin/phpunit --testsuite mysql

archive:
	tools/archive-check

security: audit public denylist gitleaks

audit:
	COMPOSER=$(COMPOSER_FILE) $(COMPOSER_BIN) audit --no-interaction

public:
	tools/public-check

# Словарь приватный: в CI — секрет, локально — файл. Без словаря цель не проходит, если не сказано иное.
denylist:
	@if [ -n "$$DENYLIST_FILE" ]; then tools/denylist-check; \
	elif [ "$$DENYLIST_OPTIONAL" = 1 ]; then echo "Словарь не задан: проверка пропущена (DENYLIST_OPTIONAL=1)"; \
	else echo "Задайте DENYLIST_FILE или DENYLIST_OPTIONAL=1" >&2; exit 1; fi

gitleaks:
	tools/gitleaks-check

smoke:
	tools/consumer-smoke $(SYMFONY)

release-check: qa security
	$(MAKE) smoke SYMFONY=7.4
	$(MAKE) smoke SYMFONY=8.1
