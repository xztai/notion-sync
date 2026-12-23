# Выкладка на VPS

Конфигурация рассчитана на 1 vCPU, 2 ГиБ памяти и 30 ГиБ диска. Нужны Docker Engine 25+, Compose 2.20.2+, Git, Bash и отдельный серверный клон. До начала проверьте `df -h` и `docker system df`. Направьте DNS домена на VPS, откройте для Caddy входящие TCP 80 и 443. У PostgreSQL нет опубликованного порта.

## Окружение

Работайте в корне клона. В каждом новом сеансе задавайте тот же путь к файлу и имя проекта `kb`. От имени проекта зависят имена томов. Пользователь, запускающий Compose, должен иметь доступ к файлу. Функция передаёт одинаковые значения для подстановки в Compose и внутрь PHP-контейнеров.

```bash
set -euo pipefail
umask 077
export APP_ENV_FILE="$HOME/.config/kb/server.env"
portal_compose() {
    docker compose --env-file "$APP_ENV_FILE" --project-name kb "$@"
}
```

Только при первом запуске создайте файл вне клона.

```bash
mkdir -p "$(dirname "$APP_ENV_FILE")"
test -e "$APP_ENV_FILE" || cp .env.example "$APP_ENV_FILE"
chmod 600 "$APP_ENV_FILE"
```

Замените домен в обоих полях и настройте доступ через защищённый редактор. Пример для IPv4 приведён ниже.

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://kb.example.org
CADDY_ADDRESS=kb.example.org
BIND_ADDRESS=0.0.0.0
HTTP_PORT=80
HTTPS_PORT=443
```

- Установите уникальный `DB_PASSWORD` до создания тома PostgreSQL. Сохраните `DB_HOST=db`, `QUEUE_CONNECTION=database` и `CACHE_STORE=database`. Для существующей БД согласуйте смену пароля со сменой пароля роли PostgreSQL.
- Оставьте `APP_KEY=` пустым только на новом стенде. Сохраните ключ и копию файла отдельно от Git в защищённом хранилище. При обновлении и восстановлении нужен тот же ключ.
- Настройте [вход через Notion](sync.md) для личных источников. Не печатайте содержимое файла, переменные контейнеров и вывод `docker compose config` без `-q`.

## Первый выпуск

Получите полный SHA проверенного коммита `main` из истории слияний. Если это обновление работающего стенда, сначала [сохраните его состояние](#резервная-копия-и-обновление).

```bash
git status --short
test -z "$(git status --porcelain)"
git fetch origin
read -r -p 'SHA выпуска: ' RELEASE_SHA
export RELEASE_SHA
[[ "$RELEASE_SHA" =~ ^[0-9a-f]{40}$ ]]
git merge-base --is-ancestor "$RELEASE_SHA" origin/main
git switch --detach "$RELEASE_SHA"
portal_compose config -q
portal_compose build app
```

Только на новом стенде с пустым ключом подключите файл к разовой команде генерации. Проверьте, что значение записано, не выводя его на экран.

```bash
if grep -qx 'APP_KEY=' "$APP_ENV_FILE"; then
    portal_compose run --rm --interactive=false -T --no-deps -v "$APP_ENV_FILE:/var/www/html/.env" \
        app php artisan key:generate --force
fi
grep -q '^APP_KEY=base64:.' "$APP_ENV_FILE"
```

Поднимите БД и дождитесь её готовности. При ошибке любой команды остановите выпуск.

```bash
portal_compose up -d --wait db
portal_compose run --rm --interactive=false -T app php artisan migrate --force
portal_compose up -d --wait --force-recreate app worker scheduler caddy
portal_compose ps
portal_compose exec app php artisan schedule:list
portal_compose exec app php artisan kb:probe
portal_compose exec app php artisan kb:sync --full
```

После обработки заданий сверьте [журнал и очередь](sync.md). Дождитесь выдачи сертификата Caddy, войдите на портал и подключите репозиторий на `/github`. Убедитесь, что GitHub доставил `ping`, и запустите первичный импорт из интерфейса. На сервере не запускайте сидер, `migrate:fresh` и тесты с очисткой БД.

## Проверка выпуска

```bash
BASE=https://kb.example.org
curl -fsS -o /dev/null -w '%{http_code}\n' "$BASE/up"
curl -fsS "$BASE/status"
curl -fsSG "$BASE/api/v1/articles" --data-urlencode 'q=маяк'
portal_compose exec app php artisan queue:failed
portal_compose stats --no-stream
running_sha=$(docker inspect --format '{{ index .Config.Labels "org.opencontainers.image.revision" }}' \
    "$(portal_compose ps -q app)")
test "$running_sha" = "$RELEASE_SHA"
```

Проверяйте `/status` после первого минутного задания воркера. Войдите на портал и проверьте результаты личного импорта на страницах `/notion` и `/github`. Откройте статью и локальное фото. Сверьте SHA и расход памяти под импортом и при поиске.

| Сервис | Лимит памяти | Данные |
| --- | ---: | --- |
| app | 384 МиБ | Читает закрытый том `media` |
| worker | 256 МиБ | Записывает файлы в `media` |
| scheduler | 128 МиБ | Ставит задания в очередь |
| db | 448 МиБ | Том `postgres` |
| caddy | 96 МиБ | Сертификаты в `caddy-data` и настройки в `caddy-config` |

Итого 1312 МиБ. Для каждого контейнера заданы `restart: unless-stopped` и ротация до трёх файлов журнала по 10 МиБ. Том медиа растёт по мере изменения фотографий. Контролируйте свободное место перед новыми сборками.

## Резервная копия и обновление

Выполняйте до переключения SHA. Выберите окно обслуживания. Остановка Caddy временно прервёт доступ и доставку вебхуков. Остановите планировщик, дайте воркеру закончить активное задание и сохраните БД вместе с медиа.

```bash
backup_dir="$HOME/kb-backups/$(date -u +%Y%m%dT%H%M%SZ)"
mkdir -p "$backup_dir"
docker inspect --format '{{ index .Config.Labels "org.opencontainers.image.revision" }}' \
    "$(portal_compose ps -q app)" >"$backup_dir/previous.sha"
if ! grep -Eq '^[0-9a-f]{40}$' "$backup_dir/previous.sha"; then
    read -r -p 'Подтверждённый SHA текущей сборки: ' previous_sha
    [[ "$previous_sha" =~ ^[0-9a-f]{40}$ ]]
    printf '%s\n' "$previous_sha" >"$backup_dir/previous.sha"
fi
portal_compose stop caddy scheduler
portal_compose stop worker
portal_compose exec -T db sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Fc' \
    >"$backup_dir/database.dump"
portal_compose exec -T app tar -C storage/app/private -cf - . >"$backup_dir/media.tar"
portal_compose exec -T db pg_restore -l <"$backup_dir/database.dump" >/dev/null
tar -tf "$backup_dir/media.tar" >/dev/null
(cd "$backup_dir" && sha256sum previous.sha database.dump media.tar >SHA256SUMS)
portal_compose stop app
```

Храните зашифрованную копию резервного каталога за пределами VPS. Повторите выбор SHA, сборку, миграции, запуск и проверку из раздела «Первый выпуск». Пропустите создание окружения и генерацию ключа. Пропущенные вебхуки повторите через GitHub после восстановления HTTPS.

## Возврат на рабочую версию

1. Остановите Caddy, планировщик и воркер. Сохраните состояние неудачного выпуска отдельно. Сверьте `(cd "$backup_dir" && sha256sum -c SHA256SUMS)`, историю миграций и совместимость ожидающих заданий с прежним кодом.
2. Если схема совместима, выберите SHA из `previous.sha`, пересоберите образ и пересоздайте сервисы с теми же томами и ключом. Проверьте `/up`, `/status`, выдачу, фото и очередь. При необходимости повторите импорт.
3. При несовместимой схеме сначала [восстановите копию в отдельном проекте](#проверка-копии). Сверьте ID статей и хеши фотографий. Учтите новые данные после резервирования до переключения пользователей на восстановленную версию.

Не удаляйте рабочие тома и не выполняйте автоматический откат миграций с потерей данных.

## Проверка копии

Выберите новое имя проекта с пустыми томами. Укажите в `backup_dir` путь к проверенной копии. В отдельном клоне той же версии используйте прежний ключ и настройки БД с `DB_HOST=db`. Запускайте только БД и разовую команду распаковки. Это исключит автоматические импорты в ходе проверки.

```bash
restore_compose() {
    docker compose --env-file "$APP_ENV_FILE" --project-name kb-restore "$@"
}
(cd "$backup_dir" && sha256sum -c SHA256SUMS)
restore_compose build app
restore_compose up -d --wait db
restore_compose exec -T db sh -c \
    'pg_restore --exit-on-error --no-owner -U "$POSTGRES_USER" -d "$POSTGRES_DB"' \
    <"$backup_dir/database.dump"
restore_compose run --rm -T --no-deps worker tar -C storage/app/private -xf - \
    <"$backup_dir/media.tar"
restore_compose exec -T db sh -c \
    'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "SELECT id,source,published FROM articles ORDER BY id"'
```
