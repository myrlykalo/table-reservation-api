# Серверная часть сервиса резервирования столиков

Веб-приложение одного ресторана на PHP 8, SQLite (PDO) и HTML5/CSS3/JS в архитектуре Clean Architecture. Гость проверяет наличие мест, оформляет бронь, переносит или отменяет визит через веб-интерфейс или HTTP API. Сотрудник просматривает дневной журнал бронирований и добавляет столики в зал.

## Требования

- PHP 8.3 или новее с включёнными расширениями `pdo_sqlite` и `mbstring` (проверено на PHP 8.4.28 и SQLite 3.54.1)
- Git и PowerShell (Windows) либо стандартная оболочка Linux/macOS
- Опционально: Docker Compose для запуска в контейнере без локальной установки PHP

## Запуск с нуля (Windows PowerShell)

```powershell
git clone https://github.com/myrlykalo/table-reservation-api.git
cd table-reservation-api
$env:BOOKING_ADMIN_KEY = [guid]::NewGuid().ToString()
php -S 127.0.0.1:8000 -t public public/router.php
```

Если в новой установке Windows-сборки PHP расширения SQLite и `mbstring` ещё не включены в `php.ini`, используйте явные флаги:

```powershell
php -d extension_dir=ext -d extension=pdo_sqlite -d extension=mbstring -S 127.0.0.1:8000 -t public public/router.php
```

При первом обращении сервер создаёт файл `.data/restaurant.sqlite3`, таблицы схемы и шесть исходных столиков (`T01`–`T06` вместимостью 2, 2, 4, 4, 6 и 8 мест).

После запуска откройте в браузере:
- `http://127.0.0.1:8000/` — подбор столика и оформление брони
- `http://127.0.0.1:8000/manage` — просмотр, перенос и отмена брони по ключу
- `http://127.0.0.1:8000/admin` — панель сотрудника (вход по `BOOKING_ADMIN_KEY`)

Запуск через Docker:

```powershell
docker compose up --build
```

## Проверка и автотесты

Во втором окне терминала из папки `table-reservation-api`:

```powershell
Invoke-RestMethod http://127.0.0.1:8000/health
php demo.php
php tests/run_tests.php
```

- `/health` возвращает `{"status":"ok"}`.
- `demo.php` на свежей базе бронирует `T06` на завтра в 19:00 МСК, повторяет исходную заявку с тем же UUIDv4-ключом, переносит визит на 19:15, при заданном `BOOKING_ADMIN_KEY` читает журнал и отменяет бронь с проверкой освобождения столика.
- `tests/run_tests.php` выполняет 20 автоматических тестов в изолированных временных базах SQLite, включая проверку 8 одновременных процессов на один столик и 4 параллельных повторов одной заявки.

Если порт 8000 занят, укажите другой порт (например, `8010`):

```powershell
php -S 127.0.0.1:8010 -t public public/router.php
php demo.php --port 8010
```

## Структура проекта

- `src/Domain/` — модель визита (`Visit`), сущности (`Table`, `Reservation`), часы и доменные исключения
- `src/Application/` — порты (`BookingStore`, `BookingSession`) и сценарии (`BookingService`)
- `src/Infrastructure/` — схема БД (`schema.sql`) и адаптеры SQLite (`SQLiteStore`, `SQLiteSession`)
- `src/Presentation/` — HTTP-контроллер (`ApiController`), валидатор (`Validator`) и фабрика (`AppFactory`)
- `public/` — точка входа (`router.php`) и клиентские страницы HTML5/CSS3/JS (`index.html`, `manage.html`, `admin.html`, `assets/`)
- `tests/` — набор автотестов (`run_tests.php`, `concurrency_worker.php`)
