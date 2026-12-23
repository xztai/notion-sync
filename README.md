# База знаний

Русскоязычный портал для опубликованных статей из Notion и GitHub. Поиск, JSON API и фотографии работают с локальной копией. Загрузка из источников идёт через очередь PostgreSQL.

## Быстрый старт

Для чистого клона нужны Docker Engine 25+, Docker Compose 2.20.2+ и Bash. Команды запускают локальный стенд на порту 8088. Если у вас уже есть файл окружения или порт занят, начните с [подробной инструкции](docs/local.md).

```bash
test -e .env || (umask 077 && cp .env.example .env)
docker compose build app
if grep -qx 'APP_KEY=' .env; then
    docker compose run --rm --interactive=false -T --no-deps -v "$PWD/.env:/var/www/html/.env" app php artisan key:generate
fi
docker compose up -d --wait db
docker compose run --rm --interactive=false -T app php artisan migrate
docker compose up -d --wait app worker scheduler caddy
```

Откройте [каталог](http://localhost:8088/), [статус](http://localhost:8088/status) или [JSON API](http://localhost:8088/api/v1/articles). До первого импорта список пуст. Выберите подходящий источник.

| Источник | Команда | Что проверить |
| --- | --- | --- |
| Локальные примеры | `docker compose exec app php artisan db:seed --class=DemoArticleSeeder` | Две видимые статьи и поиск по слову «маяк» |
| GitHub | Войдите через Notion и подключите свой репозиторий в разделе `/github` | Статьи из `kb/` появятся в вашем каталоге |
| Настроенный Notion | Войдите через Notion и выберите источник в [разделе Notion](http://localhost:8088/notion) | Опубликованные страницы и локальные фото в вашем каталоге |

Примеры остаются в БД отдельно от импортированных статей. Для проверки реального источника используйте стенд без сидера.

## Документация

- [Запуск, тесты и остановка](docs/local.md)
- [Формат статей и изображений](docs/contract.md)
- [Импорт и восстановление очереди](docs/sync.md)
- [Выкладка на VPS и резервные копии](docs/deploy.md)
- [HTTP API и настройка GitHub](docs/http.md) · [OpenAPI 3.1](docs/openapi.yaml)
- [Демонстрация за пять минут](docs/demo.md)
- [Задачи, ревью и результаты проверок](https://github.com/xztai/notion-sync/issues/9#issuecomment-7811249720)
