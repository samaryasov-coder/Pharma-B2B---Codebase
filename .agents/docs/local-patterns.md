# Локальные паттерны pb2b

Начальная выборка, 2026-11-23: административное редактирование тега и публикация тендера покупателем, маршруты и элементы JS кабинета. Это не полный аудит. Указанные наблюдения подтверждены кодом; предпочтительный стиль новых или спорных участков ещё необходимо уточнять по ближайшему аналогу и у автора.

## Административный тег

`lib/actions/tag/pb2bTagEdit.action.php` создаёт `pb2bTag` по POST id и назначает результат `get()` в view; `templates/actions/tag/TagEdit.html` отправляет `id` и `data[name]` в `?module=tag&action=save`; `pb2bTagSave.controller.php` передаёт `data` в `pb2bTag::save`. `pb2bTag` наследует `pb2bWaproObject`, использует `preSave` и `afterSave`, а `pb2bTagModel` — `pb2bWaproModel`. Практическое правило: при изменении подобной формы проверить базовый объект и обработку результата, не предполагать обычный waModel CRUD. Проверка: создание и редактирование, повтор имени, отображение ошибки.

## Списки Wapro

`lib/actions/tag/pb2bTagList.controller.php` наследует `pb2bWaproDataTableController` и задаёт тип `tag`; `lib/classes/collection/pb2bTagCollection.class.php` наследует `pb2bWaproCollection`. База коллекции в `lib/vendors/pb2bWaproCollection.class.php` содержит hash и pagination. При работе со списками читать реализацию контроллера, коллекции, модели и JS данного списка, включая фактические totals и фильтры. Проверка: несколько страниц и фильтр с разным числом результатов.

## Кабинет и тендер

`lib/config/routing.php` содержит пути buyer/supplier; специфичные пути тендера располагаются перед общим путём с id. `pb2bFrontendApiBuyerTenderPublish.controller.php` проверяет выбранную компанию и вызывает `pb2bTenderService::publishFromBuyer`; сервис проверяет `pb2bTenderPolicy::publish` и использует `pb2bTenderStatusService`. Последний проверяет переход и записывает историю в `pb2bTenderStateLogModel`. При изменении статуса проследить этот путь и побочные эффекты, не заменять операцию прямым обновлением поля. Проверка: допустимый и запрещённый переход, другая компания и запись истории.

## UI кабинета

`themes/default/js/auth.js` и `js/cabinet/{buyer,supplier}.js` используют fSend; `js/cabinet/cabinet.js` обрабатывает события htmx. Перед добавлением обработчика изучить lifecycle конкретного экрана и `themes/default/js/lib/fsend.js`: после замены HTML возможна повторная инициализация. Проверка: первичная загрузка и повторное открытие/обновление фрагмента.
