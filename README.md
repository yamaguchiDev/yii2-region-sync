# Yii2 Region Sync

Модуль синхронизирует товары, фотографии, цены и наличие с основного сайта Yamaguchi, а также импортирует статьи журнала в региональный проект.

**[Импорт журнала: возможности, настройка проекта и команды](JOURNAL-IMPORT.md)**

**[Удалённая диагностика логов: API, локальный клиент и подключение проектов](docs/remote-logs.md)**

`php yii availability/audit-item-ids [geoCityId]` сверяет локальный каталог и складские
SKU с текущими snapshot наличия без импорта. Без города охватывает тот же список,
что `availability/sync-all`. JSON различает `absent_from_snapshots` (нет данных
в проверенных ответах) и `no_stock_rows` (есть метаданные, но нет остатков).
Опция `--published-only=1` ограничивает аудит вариантами товаров с `goods.published = 1`.

Опция модуля `importAvailabilityPublication` (по умолчанию `false`) переносит
`goods.published = 0/1` по `new_product_variant.itemId` сразу после импорта
положительного остатка из snapshot v3. Без строки положительного остатка,
при старом формате или конфликтующих статусах публикация не меняется.

## Требования

- PHP 7.2+ (основная проверяемая версия проекта: PHP 8.1)
- Yii 2.0.13+
- `ext-curl`, `ext-fileinfo`, `ext-json`
- доступные для записи `@runtime` и `@webroot/images/product`, `@webroot/video`

## Подключение

```php
'modules' => [
    'regionsync' => [
        'class' => yamaguchi\regionsync\RegionSyncModule::class,
        'apiHost' => 'https://www.yamaguchi.ru',
        'apiToken' => getenv('REGION_SYNC_TOKEN'),
        'apiSecret' => getenv('REGION_SYNC_SECRET'),
        'geoCityId' => 71902,
    ],
],
```

Токены и секреты нельзя хранить в репозитории или передавать в логах.

Миграции наличия:

```bash
php yii migrate --migrationPath=@vendor/yamaguchi/yii2-region-sync/src/migrations --interactive=0
```

## Журнал: создание новых статей и восстановление изображений

Скопируйте [examples/journal-project.php](examples/journal-project.php) в `config/regionsync-journal.php` приложения. В **консольную** конфигурацию модуля `regionsync` добавьте `'journalImporter' => require __DIR__.'/regionsync-journal.php'`. Без этой настройки импорт отключён. В профиле задаются каталог изображений, маршрут, тип статьи, тип владельца фото и публикация (по умолчанию черновик). Базовый сервис рассчитан на таблицы `news`, `new_url`, `new_image`, `news_category`, `category_for_news` и учитывает `db.tablePrefix`. Для другой схемы укажите в профиле свой класс-наследник `JournalImporter`. Источник и ключ берутся из `apiHost`/`apiSecret` модуля.

**Уникальность — точный `url.alias` пакета → локальный `new_url.alias`**, включая выключенные адреса. Нет адреса — создать статью, получить новый локальный ID и привязать к нему URL, фото и рубрики. Единственный адрес ожидаемого маршрута, указывающий на статью нужного типа, — `exists`, без перезаписи. Дубли, другой маршрут, регистр, совпавший только по collation БД, или битая связь — конфликт. Заголовок может меняться или повторяться; ID донора нужен только для загрузки. Смена alias считается новым адресом: если это переименование, согласуйте соответствие до запуска. Для конкурентной записи вне импортёра уникальность `new_url.alias` должна обеспечивать БД проекта.

```bash
php yii regionsync/journal/file runtime/article-426.json                # preview
php yii regionsync/journal/file runtime/article-426.json apply new      # добавить, если нет
php yii regionsync/journal/walk preview new 0 first 60 3
php yii regionsync/journal/walk apply new 0 first 60 3
php yii regionsync/journal/walk preview photos 0 first 60 3             # затем apply photos
```

`walk <preview|apply> <new|photos> <cursor> <pass> <delay> <limit>` последовательно получает `get-journal-ids` и `get-journal-snapshot` из `regions/export-data/` по HMAC. По умолчанию 3 статьи, 2 секунды перед HTTP-запросом и 60 секунд между страницами. Пакеты хранятся в `@runtime/regionsync-journal/`; оставьте то же имя прохода для применения проверенных данных или задайте новое для свежей выгрузки. При ошибке команда останавливается; возобновите с последнего выведенного `cursor`. `file` читает доверенный локальный пакет `journal-article/1`; HTML статьи редакционный и не очищается. `photos` восстанавливает недостающие файлы и привязки существующей статьи, пропускает отсутствующую (`missing`) и не заменяет конфликтующие изображения.

## Товары

### Точечная синхронизация фото (контракт region.product-photos/1)

На доноре требуется `modules/regions/services/ProductPhotoManifest.php` и action `get-product-photo-manifest` в `ExportDataController`. `GET /regions/export-data/get-product-photo-manifest?itemId=5823` подписывается тем же HMAC, что и snapshot. Метод отдаёт индекс опубликованного товара с SHA-256, размером и относительным путём оригиналов, без бинарных данных. Несколько владельцев itemId у опубликованных товаров — 409. Пропущенный у донора файл помечается `exists:false`.

В конфигурации `regionsync` конкретного магазина:

```php
'photoGalleries' => ['legacy', 'modern'], // по умолчанию только legacy; modern требует таблицу images
'photoWebroot' => '@app/web',
'importDonorPrices' => false,          // для UZ: PriceImporter не должен писать RUB в UZS
'importPricePublication' => false,     // если импортируете цены, публикацией всё равно управляет сайт
```

```bash
php yii regionsync/product/photos 5823     # план: files, bytes, insert, update, missing
php yii regionsync/product/photos 5823 0   # применить план для существующего товара
```

Идентификация по положительному `itemId`, проверяются также владельцы остальных вариантов. Файлы запрашиваются отдельно с того же `apiHost`, только при различии хеша либо отсутствии локального оригинала. Позиции обычной галереи обновляются отдельно от файлов. Исходные ID не записываются в качестве локальных. Эта команда не удаляет отсутствующие на RU строки, не переносит позиции смешанной видео/фотогалереи и не сбрасывает производные пресеты сайта. Проверяйте превью витрины после замены оригинала. `missing` означает, что соответствующая запись пропущена; другие полные записи обрабатываются. Запускайте один импорт на товар одновременно. Для проверки пакета: `php tests/ProductPhotoSync.php /path/to/consumer/vendor` (PDO SQLite).

Флаги `importDonorPrices` и `importPricePublication` действуют именно для `PriceImporter`. Полный `sync-one`/`sync-all` имеет другой контракт и **не является** заменой `photos` на сайтах с местными ценами и валютой. В существующих установках оба ценовых флага по умолчанию `true`, чтобы сохранить прежнее поведение.

Админ-страница регионального сайта: `/regionsync/dashboard/index` (для локального
OpenServer с корнем домена вместо webroot: `/web/regionsync/dashboard/index`).
Доступ только администратору; вкладки «Синхронизация наличия», «Синхронизация цен»
и «Импорт товаров» запускают существующие сервисы через POST с CSRF.
Вкладка импорта сравнивает `itemId` только опубликованных товаров донора с
`new_product_variant.position = 0` с основными вариантами региона. Если один
`itemId` встречается дважды, он выводится как конфликт и не импортируется.
Проверка без записи: `php yii regionsync/product/diff`.

Ограничения пилотной версии: импорт использует snapshot API с HMAC, а не Bearer
Agent API. В первом релизе `NewProductImportService` явно отключает категории и
атрибуты через `importCategories=false`, `importAttributes=false`. Пропускаются
`category`, URL категорий, `product_category`, `attribute`, `attribute_group`,
`product_attribute`, а также ID категорий в `goods` (`cat_in_bread_crumbs`,
`category_id_for_compare`, `category_id_for_feed`). Пропуск не удаляет локальные
записи и связи. `tech_params` импортируются; категории нового товара назначаются
вручную. Старые вызовы `FullProductImporter::import()` без опций по-прежнему
импортируют категории и атрибуты. Старый сервис
цен обновляет все варианты по itemId (не только position=0) и может изменять
published. Для синхронизации только основных вариантов нужен отдельный сервис.

Новый товар можно безопасно предварительно проверить командой
`php yii regionsync/product/import-missing 9454 1`; для реального импорта одного
отсутствующего товара используется второй аргумент `0`. При таком импорте уже
категории и атрибуты полностью пропускаются (dry-run показывает их в `skippedCategories`
и `skippedAttributes`). Сначала
товар остаётся неопубликованным; публикация включается после сохранения связей
и файлов. Для полного переноса нужны миграции пакета (`tech_params`,
`price_items_sets`, расширение `product_category.position` до INT).

На локальном `yamaguchi-region.loc` соседний checkout пакета подключается напрямую
через автозагрузку и Yii alias; `apiHost` указывает на `http://yamaguchi.loc`.
Если checkout отсутствует, действует прежний Composer vendor и прежний `apiHost`.

```bash
# Один товар по itemId
php yii regionsync/product/sync-one 8790

# Один товар по goods.id основного сайта
php yii regionsync/product/sync-product 894

# Проверка всего каталога без записи (dry-run включён по умолчанию)
php yii regionsync/product/sync-all 100 "" 1

# Реальный инкрементальный импорт
php yii regionsync/product/sync-all 100 "2026-08-01 00:00:00" 0
```

Snapshot v1 переносит все реальные колонки `goods`, варианты, SEO, категории,
атрибуты, изображения, видео, связи, badges, search, QR, multigallery,
feed overrides и комплекты. Файлы проверяются по размеру и SHA-256, пути
ограничены каталогами конкретного товара. Необязательные таблицы старого
регионального проекта пропускаются с warning; отсутствие основных таблиц
откатывает импорт.

Web endpoint `/regionsync/import/sync-one` сохранён для существующей интеграции.
Он использует snapshot v1, а legacy-формат применяется только если донор отвечает
HTTP 404 на новый endpoint.

## Проверка

### Наличие: контракт v2

Донор отдаёт свежие остатки, `storage_city.loc_city_id` и `availability_flags`
для всего каталога (включая товары без остатков): `discontinued`, `is_preorder`,
`low_stock_as_available`. Перед использованием применить миграцию
`m261029_140000_availability_source_metadata` и выполнить `availability/sync <geoCityId>`.
Модуль хранит эти признаки в `new_storage_item`, не перезаписывая `goods`.
`AvailabilityResult::getCityTitle()` возвращает только городское наличие;
`getTitle()` также учитывает доставку из Москвы. `quantity` и `moscowQuantity`
содержат раздельные остатки. Региональный `check` — ровно 2 шт. с исключениями
категорий донора; 1 шт. отображается как «Есть в наличии». Кэш `availability:v4`.
Для сайта с `site_key=spb` используется город донора `system_name=piter`
через `RegionSyncModule::$siteCityAliases`.

Интеграционные проверки находятся в региональном проекте, `tests/suites/availability`,
и запускаются через `php tests/run.php availability` (Codeception на PHP 8.1,
изолированные сценарии регионального Yii на PHP 7.2).

```bash
php tests/run.php
php tests/ImportOptions.php
composer validate --strict
```
