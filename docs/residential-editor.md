# Редактор ЖК и массовое создание квартир

Редактор: `/admin/new-buildings/{id}/edit`. Сначала сохраняется один черновик, затем независимо заполняются семь разделов. Одна операция генерации относится к одному подъезду и создаёт только draft. Шесть позиций на этажах 2–15 дают 84 квартиры; исключение позиции 6 на этаже 15 даёт 83 без сдвига последующих номеров.

## Контракт API

Все пути ниже под `/api/admin`, требуют Sanctum, `new_buildings.manage` и актуальный доступ к ЖК. Bulk price/status сохраняет существующее требование publish.

- `POST /new-building-drafts`: `{title,request_key: UUID}`. Повтор ключа автора возвращает тот же черновик.
- `/new-buildings/{id}/floor-templates`: GET пагинация 100, POST `{name,positions}`; PATCH/DELETE `/{template}` требуют version.
- `POST /new-buildings/{id}/unit-generations/preview`: request_key, building_version, inventory_revision, block_id, entrance_id, entrance_version, floors[], positions[] либо template_id+template_version, numbering, overrides[].
- Позиция: position_on_floor (1–500), layout_id?, rooms (0 означает студию), area, pricing_basis (total/per_sqm), соответствующая цена либо price_on_request; дополнительные площади, потолки, отделка, вид из окна.
- numbering.mode: sequential (+first_number), single_position (+first_number,step), floor_prefix (+prefix,pad), manual (номера в overrides).
- Исключение: row_key `entrance:floor:position`, skip?, number?, значения позиции. Skip не обходит проверки доступа и ссылок.
- Ответ preview: id, request_hash, status=preview/invalid, expires_at, counts, data (100 строк), current_page,last_page,total. Ошибки строк не создают квартир.
- `GET /new-buildings/{id}/unit-generations/{batch}?page=2`: отчёт; GET коллекции — история собственных операций.
- `POST /new-buildings/{id}/unit-generations/{batch}/apply`: `{confirmed:true,request_hash}`. Вся запись атомарна. Повтор возвращает сохранённый receipt; новая версия фонда/структуры, истёкшие 15 минут или чужой batch запрещают запись.
- `GET /new-buildings/{id}/availability-grid`: block_id, entrance_id, floor_from, floor_to (до 20 этажей). Ответ cells, entrance, inventory_revision, incomplete_count, matched_count, window,has_more. Все подъезды загружаются отдельными окнами; фильтры не сдвигают позиции.
- `GET /new-buildings/{id}/readiness`; `POST /new-buildings/{id}/submit-review`: version,inventory_revision,units[{id,version}]. Только draft/rejected переходят в pending, опубликованные квартиры не меняются.
- `POST /new-buildings/{id}/floor-plans/{record}/exception`: floor,version. Диапазон разделяется на непересекающиеся интервалы, изображение сохраняется. position_regions разрешаются в реальные квартиры выбранного этажа; публичный ответ сохраняет unit_regions.
- Existing imports/preview accepts expected_versions matching every selected unit_id, preventing stale selection before preview. CSV remains UTF-8 with the provided strict template, not arbitrary column mapping or XLSX.

## Выпуск и откат

Сначала additive migration backend, затем frontend. Проверить резерв БД штатного deploy и отдельный резерв residential-private/public new-buildings/units/developers; не переносить весь storage в серверный backup без расчёта места. Новые таблицы и inventory_revision не изменяют прежние публикации и цены.

Отключение новых операций: `RESIDENTIAL_GENERATION_ENABLED=false` и штатное обновление config cache. Фонд, шаблоны и receipt сохраняются. При возврате предыдущего frontend additive schema остаётся; down миграции запрещён намеренно, БД поверх новых записей не восстанавливать.

## Проверки

`php -d memory_limit=512M vendor/bin/phpunit --filter Residential`.
`tests/Support/rehearse_residential_mysql.php` требует новый приватный datadir и socket-only MySQL; проверяет конкурирующие apply на независимых соединениях, decimal и идемпотентность. Не принимает production connection.
Frontend: residential component tests, generation/chessboard/building-form/import unit tests, TypeScript, ESLint и production build. Дополнительный residential-editor-api Playwright test работает только с disposable `/tmp/aura-residential-qa.*` fixture и loopback API.
