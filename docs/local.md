# Локальный запуск

Нужны Docker Engine 25 или новее и Docker Compose 2.20.2 или новее. Команды рассчитаны на Bash в корне клона. При первой сборке нужен доступ к реестру образов и пакетам Composer. Для просмотра локальных статей внешняя сеть не нужна.

## Первый запуск

1. Создайте локальный файл окружения. Если он уже есть, сохраните его и проверьте настройки вручную.

   ```bash
   test -e .env || (umask 077 && cp .env.example .env)
   ```

   Для примеров оставьте `APP_ENV=local`. Значения подключения к БД и пароль в шаблоне подходят только для локального стенда. Для второго клона на том же компьютере задайте отдельный `COMPOSE_PROJECT_NAME`, свободные `HTTP_PORT` и `HTTPS_PORT`, поправьте порт в `APP_URL`. По умолчанию Caddy слушает HTTP на `127.0.0.1:8088`. Порт 8443 зарезервирован для HTTPS.

2. Соберите PHP-образ и один раз запишите ключ приложения в пустое поле `APP_KEY`. Файл подключается только к этой команде. Не отправляйте его в Git.

   ```bash
   docker compose config -q
   docker compose build app
   if grep -qx 'APP_KEY=' .env; then
       docker compose run --rm --interactive=false -T --no-deps -v "$PWD/.env:/var/www/html/.env" app php artisan key:generate
   fi
   ```

3. Дождитесь готовности PostgreSQL, примените миграции и запустите процессы.

   ```bash
   docker compose up -d --wait db
   docker compose run --rm --interactive=false -T app php artisan migrate
   docker compose up -d --wait app worker scheduler caddy
   docker compose ps
   curl -fsS -o /dev/null -w '%{http_code}\n' http://localhost:8088/up
   ```

   Воркер и планировщик стартуют после успешной проверки `/up` и отсутствия неприменённых миграций. База доступна внутри сети Compose как `db`. Медиатека находится в закрытом томе `media`, который используют приложение и воркер. Стили Bootstrap 5 копируются из пакета Composer при сборке, шрифт Golos Text поставляется с [лицензией OFL](../public/fonts/OFL.txt).

## Проверка каталога

Откройте [каталог](http://localhost:8088/). На чистом стенде в нём пока нет статей. Загрузите примеры вручную, если они нужны для проверки.

```bash
docker compose exec app php artisan db:seed --class=DemoArticleSeeder
docker compose exec app php artisan db:seed --class=DemoArticleSeeder
docker compose exec db psql -U knowledge -d knowledge -c \
  "SELECT id, title, published FROM articles WHERE source = 'demo' ORDER BY id"
```

Оба запуска используют одни и те же внешние ключи. В БД останутся три примера. В каталоге видны «Подготовка аудитории» и «График консультаций». «Черновик расписания» скрыт. Источник `demo` отделён от импорта Notion. Вне `local` сидер останавливается до записи.

## Автоматические тесты

Тесты пересоздают таблицы. Используйте отдельную локальную БД с суффиксом `_test`. Для стандартного имени пользователя из шаблона создайте её один раз.

```bash
docker compose exec db createdb -U knowledge knowledge_test
```

Запускайте проверки в образе, собранном с `APP_ENV=local`. В нём есть тестовые зависимости. Подключите шаблон только для чтения и очистите переменные интеграций в тестовом контейнере. Параметры БД по умолчанию берутся из окружения Compose.

```bash
docker compose run --rm --interactive=false -T -e APP_ENV=testing -e DB_DATABASE=knowledge_test \
  -e CACHE_STORE=array -e SESSION_DRIVER=array -e QUEUE_CONNECTION=sync \
  -e NOTION_TOKEN= -e NOTION_DATA_SOURCE_ID= -e GITHUB_TOKEN= -e GITHUB_WEBHOOK_SECRET= \
  -v "$PWD/.env.example:/var/www/html/.env:ro" app php artisan test
docker compose run --rm --interactive=false -T --no-deps app vendor/bin/pint --test
```

## Изменения и остановка

Исходный код копируется в образ. После изменения кода или зависимостей пересоберите его. Сохраните `APP_KEY` и имя проекта, чтобы использовать прежние тома.

```bash
docker compose build app
docker compose up -d --wait db
docker compose run --rm --interactive=false -T app php artisan migrate
docker compose up -d --wait --force-recreate app worker scheduler caddy
docker compose stats --no-stream
```

После правок только в `.env` достаточно пересоздать сервисы, которые читают этот файл. При ошибке проверьте `docker compose ps`, `docker compose logs --tail=50 app worker` и `docker compose exec app php artisan migrate:status`. Для остановки с сохранением данных используйте `docker compose down` без удаления томов.
