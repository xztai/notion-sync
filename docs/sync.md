# Импорт и восстановление очереди

На VPS используйте функцию `portal_compose` из [инструкции по выкладке](deploy.md). Для [локальной установки](local.md) в Bash определите её в корне клона.

```bash
portal_compose() {
    docker compose "$@"
}
```

## Подключение источников

**Notion.** Предоставьте интеграции доступ к чтению учебной базы. В источнике нужны заголовок и флажок `Published` (checkbox). Используйте `NOTION_TOKEN`, `NOTION_DATA_SOURCE_ID` и версию API из `.env.example`. Нужен ID источника данных внутри базы. `kb:probe` постранично проверяет схему и сообщает число страниц, включая черновики. Данные в каталог команда не записывает.

**GitHub.** В `GITHUB_REPO` укажите `owner/repo`. Задача обходит папку `kb/` из `main` через Git Trees API и проверяет содержимое файлов через Git Blobs API. Допустимый размер Markdown-файла в UTF-8 до 100 КиБ. Для закрытого репозитория потребуется `GITHUB_TOKEN` с правом чтения содержимого. Для доставки создайте в GitHub вебхук на `https://kb.example.org/api/webhooks/github` с вашим доменом, типом `application/json`, событием `push` и проверкой TLS. Значение отдельного секрета должно совпадать с `GITHUB_WEBHOOK_SECRET`. Для `ping` ожидается HTTP 200, для первой доставки `push` в `main` — 202. Повтор с тем же `X-GitHub-Delivery` получит 200 без второй задачи.

Прокси `NOTION_PROXY` и `GITHUB_PROXY` необязательны и действуют только для соответствующих API. Не задавайте общий HTTP-прокси. После изменения файла окружения пересоздайте процессы, чтобы они получили новые значения.

```bash
portal_compose up -d --wait --force-recreate app worker scheduler
```

## Запуск

```bash
portal_compose exec app php artisan kb:probe
portal_compose exec app php artisan kb:sync --full
portal_compose exec app php artisan kb:github
```

Команды импорта ставят работу в очередь PostgreSQL. Дождитесь окончания загрузки в `sync_runs`. Новый ручной запрос Notion во время активной или отложенной синхронизации пропускается. Для проверки следующего изменения выполните `portal_compose exec app php artisan kb:sync`.

| Задание | Когда выполняется | Результат |
| --- | --- | --- |
| `kb:sync` | Каждые 10 минут при наличии настроек Notion | При первом запуске читает весь источник. Дальше запрашивает изменения с перекрытием в две минуты. Если версия и видимость совпали, импорт пропускает блоки и фото. |
| `kb:sync --full` | Ежедневно в 02:05 UTC | Перечитывает все опубликованные страницы и скрывает пропавшие только после успешной сверки. |
| `kb:github` | Вручную или по вебхуку | Обновляет статьи с изменившимся SHA. После полной успешной проверки скрывает статьи, чьи файлы пропали из `kb/`. |
| `WorkerHeartbeat` | Каждую минуту | Воркер записывает Unix-время в общий кеш `worker:heartbeat`. |

Notion может округлять `last_edited_time` до минуты. При двух правках в ту же минуту отметка может совпасть. Для немедленной сверки запросите полный импорт. Снятие `Published` скрывает документ даже при прежнем времени. После сбоя метка `sync_states.checkpoint_at` сохраняет начало последнего успешного обхода в UTC.

## Диагностика

```bash
portal_compose ps
portal_compose exec app php artisan schedule:list
portal_compose exec app php artisan queue:failed
portal_compose exec -T db sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB"' <<'SQL'
SELECT id, source, mode, started_at, finished_at, status,
       seen, updated, skipped, hidden, error_code
FROM sync_runs ORDER BY id DESC LIMIT 10;
SELECT source, checkpoint_at FROM sync_states;
SELECT count(*) AS pending FROM jobs;
SQL
```

В журнале воркера `run_id` соответствует `sync_runs.id`. Каждая попытка получает свой номер. Счётчики обозначают просмотренные, обновлённые, пропущенные и скрытые страницы. Отметка воркера старше 180 секунд или недоступная БД дают HTTP 503 на `/status`. Сначала проверьте состояние PostgreSQL, `scheduler` и `worker`. Если воркер был остановлен, запустите `portal_compose up -d --wait worker` и дождитесь минутной проверки.

| Симптом | Действие |
| --- | --- |
| `access_denied` или `not_configured` | Проверьте настройки и права на источник. Не публикуйте токены и параметры прокси. |
| `unexpected_empty_source` или `incomplete_response` | Проверьте ID источника, доступ и полноту ответа перед повторной полной сверкой. |
| `media_expired`, `media_not_allowed` или `media_too_large` | Проверьте загруженное в Notion изображение. Разрешены PNG, JPEG и WebP до 5 МиБ и 16 млн пикселей с [проверенных хостов](../app/Services/Notion/MediaCache.php). При истёкшей ссылке блок запрашивается заново один раз. |
| Ошибка чтения дерева или файла GitHub | Проверьте доступ к `main`, полноту ответа и размер файла. Прежние статьи остаются на портале. |

## Повтор одной задачи

Временные ошибки сети и HTTP 5xx допускают до трёх попыток с паузами 10 и 30 секунд. Для ограничений частоты учитывается `Retry-After`. Таймаут одной попытки составляет 120 секунд. Очередь выдаёт зависшее задание повторно через 180 секунд (`retry_after`). Ошибка доступа требует исправления до повтора.

Возьмите UUID из `queue:failed`, устраните причину и проверьте, что импорт этого источника завершён. Верните только выбранную задачу.

```bash
read -r -p 'UUID задачи: ' FAILED_UUID
[[ "$FAILED_UUID" =~ ^[0-9a-fA-F]{8}(-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}$ ]] &&
    portal_compose exec app php artisan queue:retry "$FAILED_UUID"
```

Запись уходит из `failed_jobs` сразу после постановки. Подтвердите результат по новой строке `sync_runs` со статусом `success` и проверьте прежний ID статьи в [API](http.md). Для воспроизведения отказа используйте `php artisan test --filter=RetryNotionTest` на отдельной тестовой БД.
