# Daily Pass

Ежедневная подписка с оплатой с мобильного счёта. Основной сервис использует PHP 8.4, Symfony 7.4, Doctrine DBAL и PostgreSQL. Отдельный мок оператора хранит свои списания и SMS в SQLite. Журналы сервиса и оператора можно сравнить.

## Запуск

В корне репозитория выполните:

```sh
docker compose up
```

Нужен Docker с Compose v2 или новее. Для первой сборки нужен доступ к реестру образов, Debian и публичным пакетам Composer. Compose создаёт локальные ключи, БД и таблицы. В соседнем терминале выполните `curl -fsS http://localhost:8090/health`. Ответ `{"ready":true}` означает готовность. Мок доступен на `localhost:8091`. При занятых портах задайте `SERVICE_PORT` и `MOCK_PORT` перед командой запуска. Обычный `docker compose down` сохраняет журналы.

## Миграции и структура сервиса

При запуске Compose контейнер `migrate` выполняет `php bin/console db:migrate` перед стартом приложения. Версии схемы PostgreSQL находятся в `service/migrations/`. Doctrine Migrations хранит историю в `doctrine_migration_versions`. Для существующего тома команда учитывает записи старой таблицы `migrations` и применяет только недостающие версии. В работающем проекте запустить миграции вручную можно так.

```sh
docker compose exec -T service php bin/console db:migrate
```

В `service/src/Controller/` находятся HTTP-контроллеры, в `Request/` — разбор и проверка входных данных, в `Entity/` — подписка, попытка списания и сообщение очереди. Сервисы из `Service/` управляют подписками, списаниями и отправкой SMS. SQL для этих операций находится в `Repository/`. Один запрос на списание проходит через две транзакции. Первая фиксирует попытку, вторая сохраняет ответ оператора и при подтверждённой оплате ставит квитанцию в очередь. Обе используют одно соединение с общей блокировкой абонента.

## Успешная оплата

Команды ниже рассчитаны на POSIX shell. Каждая команда работает из корня репозитория. Повторный запуск в этот же день использует существующий платёж.

```sh
app=http://localhost:8090
mock=http://localhost:8091
post() { curl -fsS -H 'Content-Type: application/json' --data "$2" "$1"; echo; }
bill() { docker compose exec -T service php bin/console billing:run; }

post "$app/subscriptions" '{"msisdn":"tel:1000000001"}'
bill
bill
curl -fsSG "$app/status" --data-urlencode 'subscriberId=tel:1000000001'
curl -fsSG "$app/charges" --data-urlencode 'subscriberId=tel:1000000001'
curl -fsSG "$mock/admin/journal" --data-urlencode 'subscriberId=tel:1000000001'
```

В сервисе появится платёж `PAID` с одной попыткой. В массиве `debits` мока будет одно списание с тем же `referenceId`. Фоновый воркер доставляет приветствие и квитанцию. Для немедленной обработки готовых сообщений можно выполнить `docker compose exec -T service php bin/console sms:send`.

## Недостаточный баланс и постоянный отказ

Задайте последовательность ответов перед расчётом новых абонентов:

```sh
post "$mock/admin/config" '{"subscriberId":"tel:1000000002","codes":["E1326","S1000"]}'
post "$mock/admin/config" '{"subscriberId":"tel:1000000003","codes":["E1308"]}'
post "$app/subscriptions" '{"msisdn":"tel:1000000002"}'
post "$app/subscriptions" '{"msisdn":"tel:1000000003"}'
bill
curl -fsSG "$app/charges" --data-urlencode 'subscriberId=tel:1000000002'
curl -fsSG "$app/status" --data-urlencode 'subscriberId=tel:1000000003'
```

Первый абонент остаётся активным. Воркер повторит попытку по `next_attempt_at` с тем же ключом. Второй перейдёт в `SUSPENDED`. По умолчанию интервалы повторов — 60 и 120 секунд. Для короткой демонстрации начните с `RETRY_BASE_SECONDS=2 docker compose up`. Цена задаётся через `DAILY_FEE`, по умолчанию `5.00` XTS. Первый дневной расчёт запускается вручную. Воркер продолжает начатый расчёт после ограничения частоты или падения и выполняет созревшие повторы.

## Доставка webhook дважды и STOP

```sh
event='{"subscriberId":"alias:Opaque-A","status":"REGISTERED","timeStamp":"2026-01-01T10:00:00Z"}'
post "$mock/admin/notify" "$event"
post "$mock/admin/notify" "$event"
bill
post "$mock/admin/mo" '{"sourceAddress":"alias:Opaque-A","message":"STOP"}'
post "$mock/admin/notify" "$event"
bill
curl -fsSG "$app/status" --data-urlencode 'subscriberId=alias:Opaque-A'
curl -fsSG "$mock/admin/journal" --data-urlencode 'subscriberId=alias:Opaque-A'
```

Мок сам вызывает сервис по HTTP. Для явного подключения по известному alias передайте в `POST /subscriptions` поле `subscriberId` вместо `msisdn`. У абонента останется одно списание, состояние `INACTIVE` и SMS об отключении. Для уведомления об отключении со стороны платформы передайте `"status":"UNREGISTERED"` в `/admin/notify`.

## Потерянное подтверждение

```sh
post "$mock/admin/config" '{"subscriberId":"tel:1000000004","codes":["S1000"],"loseResponse":true}'
post "$app/subscriptions" '{"msisdn":"tel:1000000004"}'
bill
curl -fsSG "$app/charges" --data-urlencode 'subscriberId=tel:1000000004'
curl -fsSG "$mock/admin/journal" --data-urlencode 'subscriberId=tel:1000000004'
```

Мок фиксирует списание и отвечает HTTP 503. В сервисе первая попытка будет иметь результат `UNKNOWN`. При следующей попытке мок вернёт `E1337`, сервис выставит `REVIEW` и прекратит повторы. Отдельно можно задать `codes:["E1337"]` для дубликата без исходного номера или `codes:["E1318","S1000"]` для ограничения частоты. Мок расходует коды по порядку, затем возвращает успех для нового платежа. Параметр `delayMs` от 0 до 30000 задерживает ответ после записи результата.

## Проверка

```sh
./tests/run
```

Сценарий собирает отдельный Compose-проект с временными портами и томами и удаляет только его по завершении. Запускаются проверки контракта мока, валидации, переходов подписки и классификации ответов. Интеграционные тесты запускают параллельные PHP-процессы, проверяют оба порядка гонки с `STOP`, останавливают биллинговый процесс через `SIGKILL` после записи у оператора и сравнивают оба журнала после рестарта контейнеров. В тестах время следующего повтора сдвигается SQL-запросом. Очерёдность гонок устанавливается по журналу оператора и реальным блокировкам PostgreSQL.

Семантика платежей и ограничения контракта описаны в [DECISIONS.md](DECISIONS.md). Требования к сдаче приведены в [исходном ТЗ](docs/ASSIGNMENT.md).

При размещении репозитория в GitHub тот же сценарий запускает workflow `Daily Pass acceptance` на чистом Linux runner.
