<?php

// Defaults are used for migration and for compatibility with an older database.
// Runtime changes live on roles; editing this file must never reset saved grants.
$permissions = [
    'roles.view' => [
        'group' => 'Администрирование', 'name' => 'Просмотр списка ролей',
        'description' => 'Загрузка ролей для фильтров и формы назначения сотруднику: названия, описания, выданные права и число пользователей. Не разрешает создавать или изменять роли, открывать редактор прав или назначать роль сотруднику. Управление ролями уже включает этот просмотр.',
        'roles' => array_values(array_diff([...array_column((require __DIR__.'/roles.php')['system'], 'slug'), 'owner'], ['client', 'external_agent'])),
    ],
    'roles.manage' => [
        'group' => 'Администрирование', 'name' => 'Управление ролями и правами',
        'description' => 'Создание ролей, изменение их разрешений и назначение прав управления доступом. Даёт возможность расширять права других ролей.',
        'roles' => ['admin', 'superadmin'], 'sensitive' => true,
    ],
    'catalogs.manage' => [
        'group' => 'Справочники', 'name' => 'Управление справочниками',
        'description' => 'Просмотр связей, объединение и удаление записей общих справочников. Системные записи и используемые записи защищены от прямого удаления.',
        'roles' => ['admin', 'superadmin'], 'sensitive' => true,
    ],
    'catalogs.clients.view' => [
        'group' => 'Справочники', 'name' => 'Просмотр клиентских справочников на сайте',
        'description' => 'Открывает типы клиентов, типы и статусы потребностей и источники клиентов. Изменение требует прав управления справочниками и справочниками контактов.',
        'roles' => ['admin', 'superadmin', 'marketing'],
    ],
    'catalogs.new_buildings.manage' => [
        'group' => 'Справочники', 'name' => 'Справочники новостроек',
        'description' => 'Управление застройщиками, стадиями строительства, материалами, особенностями и локациями через раздел справочников.',
        'roles' => ['admin', 'superadmin', 'owner', 'agent', 'mop'],
    ],
    'properties.analytics.view' => [
        'group' => 'Недвижимость', 'name' => 'Аналитика просмотров и обращений',
        'description' => 'Просмотр статистики просмотров объявлений всех филиалов и нажатий на телефон, чат и WhatsApp с фильтрами по сотруднику, филиалу и группе. Для РОП строки и варианты фильтров ограничены закреплёнными группами. Не выдаёт доступ к контактам собственников.',
        'roles' => ['admin', 'superadmin', 'marketing'],
    ],
    'crm.task_types.view' => [
        'group' => 'CRM', 'name' => 'Просмотр типов задач',
        'description' => 'Получение списка типов CRM-задач, включая группы и признаки участия в KPI. Не разрешает изменять сами задачи.',
        'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'mop', 'agent'],
    ],
    'properties.create' => [
        'group' => 'Недвижимость',
        'name' => 'Создание объявлений',
        'description' => 'Создание нового объекта и отправка на модерацию. Проверки обязательных полей, ответственного и группы сохраняются.',
        'roles_config' => 'property-moderation.creator_roles',
    ],
    'properties.edit' => [
        'group' => 'Недвижимость',
        'name' => 'Редактирование объявлений',
        'description' => 'Редактирование объектов, где сотрудник является автором, агентом или совладельцем. Права редактирования своей группы, своего филиала и всех филиалов расширяют эту область. Закреплённые группы РОП остаются обязательной границей. Не разрешает утверждать изменения.',
        'roles_config' => 'property-moderation.creator_roles',
    ],
    'properties.deal.manage' => [
        'group' => 'Недвижимость',
        'name' => 'Залог и результат сделки',
        'description' => 'Фиксация залога и результата сделки по объявлениям, доступным для редактирования. Право «Сделка по объекту коллеги» отдельно разрешает работать с чужими объектами; назначение сотрудников также регулируется отдельным правом.',
        'roles_config' => 'property-moderation.creator_roles',
    ],
    'properties.duplicates.view' => [
        'group' => 'Недвижимость', 'name' => 'Просмотр результата проверки дублей',
        'description' => 'Просмотр результата проверки дублей в пределах доступных объявлений.',
        'roles_config' => 'property-moderation.creator_roles',
    ],
    'properties.duplicates.appeal' => [
        'group' => 'Недвижимость', 'name' => 'Обжалование решения о дубле',
        'description' => 'Обжалование решения о дубле в пределах доступных объявлений.',
        'roles_config' => 'property-moderation.creator_roles',
    ],
    'properties.duplicates.resolve' => [
        'group' => 'Недвижимость', 'name' => 'Решения по дублям',
        'description' => 'Решения по дублям в пределах доступных объявлений.',
        'roles_config' => 'property-moderation.global_moderator_roles',
        'sensitive' => true,
    ],
    'properties.duplicates.override' => [
        'group' => 'Недвижимость', 'name' => 'Пересмотр решений по дублям',
        'description' => 'Пересмотр решений по дублям в пределах доступных объявлений.',
        'roles_config' => 'property-moderation.global_moderator_roles',
        'sensitive' => true,
    ],
    'properties.duplicates.merge' => [
        'group' => 'Недвижимость', 'name' => 'Объединение дублей',
        'description' => 'Объединение дублей в пределах доступных объявлений.',
        'roles_config' => 'property-moderation.global_moderator_roles',
        'sensitive' => true,
    ],
    'properties.duplicates.manage_settings' => [
        'group' => 'Недвижимость', 'name' => 'Настройки проверки дублей',
        'description' => 'Настройки проверки дублей в пределах доступных объявлений.',
        'roles_config' => 'property-moderation.global_moderator_roles',
        'sensitive' => true,
    ],
    'properties.moderate' => [
        'group' => 'Недвижимость',
        'name' => 'Модерация объявлений',
        'description' => 'Проверка заявок, принятие решений, работа с обычными апелляциями и продвижением в доступном филиале или закреплённых группах.',
        'roles_config' => 'property-moderation.moderator_roles',
    ],
    'properties.manage_all' => [
        'group' => 'Недвижимость',
        'name' => 'Объявления всех филиалов',
        'description' => 'Расширяет область редактирования и модерации до всех филиалов. Для действий нужны отдельные разрешения. Ограничения закреплённых групп РОП сохраняются.',
        'roles_config' => 'property-moderation.global_moderator_roles',
        'sensitive' => true,
    ],
    'properties.break_glass' => [
        'group' => 'Недвижимость',
        'name' => 'Аварийное вмешательство',
        'description' => 'Исключительное вмешательство в процесс модерации с обязательной причиной и записью в журнале.',
        'roles' => ['superadmin'],
        'sensitive' => true,
    ],
    'attendance.table.view' => [
        'group' => 'Посещаемость',
        'name' => 'Таблица посещаемости',
        'description' => 'Просмотр таблицы, детализации и доступных сотрудников.',
        'roles_config' => 'attendance.table_roles',
    ],
    'attendance.devices.manage' => [
        'group' => 'Посещаемость',
        'name' => 'Управление терминалами',
        'description' => 'Добавление, настройка и обслуживание устройств учёта посещаемости.',
        'roles_config' => 'attendance.administrator_roles',
    ],
    'attendance.devices.view' => [
        'group' => 'Посещаемость',
        'name' => 'Просмотр терминалов',
        'description' => 'Просмотр устройств и их состояния без права настройки.',
        'roles_config' => 'attendance.device_viewer_roles',
    ],
    'attendance.mappings.manage' => [
        'group' => 'Посещаемость',
        'name' => 'Сопоставления сотрудников',
        'description' => 'Связывание учётных записей терминалов с сотрудниками в доступной области.',
        'roles_config' => 'attendance.mapping_roles',
    ],
    'attendance.mappings.scope.branch' => [
        'group' => 'Посещаемость',
        'name' => 'Синхронизация своего филиала',
        'description' => 'Ограничивает синхронизацию сотрудниками и терминалами своего филиала, включая списки, создание, изменение и удаление сопоставлений. Без назначенного филиала синхронизация недоступна. Доступ ко всем филиалам в таблице посещаемости не снимает это ограничение. Право сопоставления сотрудников выдаётся отдельно; ограничения закреплённых групп сохраняются.',
        'roles' => ['branch_director'],
    ],
    'attendance.hr_report.view' => [
        'group' => 'Посещаемость',
        'name' => 'HR-отчёт посещаемости',
        'description' => 'Просмотр HR-отчёта по доступным сотрудникам.',
        'roles_config' => 'attendance.hr_report_roles',
    ],
    'attendance.comments.manage' => [
        'group' => 'Посещаемость',
        'name' => 'Комментарии HR',
        'description' => 'Добавление и изменение HR-комментариев к дням посещаемости.',
        'roles_config' => 'attendance.comment_roles',
    ],
    'attendance.schedules.manage' => [
        'group' => 'Посещаемость',
        'name' => 'Рабочие графики',
        'description' => 'Настройка рабочих графиков сотрудников.',
        'roles_config' => 'attendance.schedule_roles',
    ],
    'attendance.leaves.manage' => [
        'group' => 'Посещаемость',
        'name' => 'Отпуска и отсутствия',
        'description' => 'Назначение и изменение отпусков и периодов отсутствия.',
        'roles_config' => 'attendance.leave_roles',
    ],
    'attendance.duties.manage' => [
        'group' => 'Посещаемость',
        'name' => 'Дежурства',
        'description' => 'Назначение и изменение дежурств сотрудников.',
        'roles_config' => 'attendance.duty_roles',
    ],
    'attendance.holidays.manage' => [
        'group' => 'Посещаемость',
        'name' => 'Праздничные дни',
        'description' => 'Настройка календаря праздничных и нерабочих дней.',
        'roles_config' => 'attendance.holiday_roles',
    ],
    'attendance.scope.assigned_branches' => [
        'group' => 'Посещаемость', 'name' => 'Посещаемость назначенных филиалов',
        'description' => 'Включает выборку по списку филиалов в карточке сотрудника (прежний режим СБ). Пустой список закрывает выборку, отсутствие списка использует основной филиал. Список назначает сотрудник с отдельным правом назначения филиалов посещаемости. История отметок дополнительно ограничивается филиалом события. Просмотр таблицы и действия выдаются отдельно; право всех филиалов расширяет список сотрудников, но не снимает ограничение истории событий.',
        'roles' => ['security'],
    ],
    'attendance.scope.branch' => [
        'group' => 'Посещаемость', 'name' => 'Посещаемость своего филиала',
        'description' => 'Расширяет доступ к посещаемости на сотрудников своего филиала. Если филиал не назначен, доступны только собственные данные. Для таблицы, HR-отчёта и изменений нужны отдельные права. Все филиалы имеют приоритет; закреплённые группы РОП и режим назначенных филиалов сохраняют свои ограничения.',
        'roles' => ['branch_director'],
    ],
    'attendance.scope.group' => [
        'group' => 'Посещаемость', 'name' => 'Посещаемость своей группы',
        'description' => 'Открывает собственные данные и сотрудников своей группы с настройкой «Сотрудник в посещаемости группы». Без назначенной группы доступны только собственные данные. Просмотр и изменения требуют отдельных прав. Области всех филиалов и своего филиала имеют приоритет; ограничения РОП и режима назначенных филиалов сохраняются.',
        'roles' => ['mop'],
    ],
    'attendance.subject.group' => [
        'group' => 'Посещаемость', 'name' => 'Сотрудник в посещаемости группы',
        'description' => 'Включает сотрудников этой роли в выборку наблюдателей с областью посещаемости своей группы. Не предоставляет самой роли право просмотра и не меняет учёт отметок терминала. По умолчанию включено у агентов и стажёров.',
        'roles' => ['agent', 'intern'],
    ],
    'attendance.all_branches.view' => [
        'group' => 'Посещаемость',
        'name' => 'Посещаемость всех филиалов',
        'description' => 'Расширяет выборку посещаемости на сотрудников всех филиалов. Для отчётов и изменений нужны отдельные права.',
        'roles_config' => 'attendance.all_branch_viewer_roles',
        'sensitive' => true,
    ],
    'attendance.presence.view' => [
        'group' => 'Посещаемость',
        'name' => 'Присутствие сотрудников',
        'description' => 'Просмотр информации о присутствии сотрудников в пределах доступной области.',
        'roles' => ['rop', 'branch_director', 'admin', 'superadmin', 'owner'],
    ],
    'locations.transmit' => [
        'group' => 'Местоположение',
        'name' => 'Передача местоположения',
        'description' => 'Разрешает устройству отправлять координаты сотрудника с учётом его графика и настроек отслеживания.',
        'roles_config' => 'location_tracking.tracked_roles',
    ],
    'locations.subject.branch' => [
        'group' => 'Местоположение', 'name' => 'Сотрудник на карте филиала', 'description' => 'Включает сотрудников этой роли в список карты для наблюдателей их филиала и в список всех филиалов, даже до первой точки. Наблюдателю по-прежнему нужны права просмотра и соответствующая область. Для РОП сохраняются закреплённые группы. Не разрешает отправку координат; в режиме всех филиалов пользователи с ранее записанной текущей точкой остаются видимыми независимо от этой настройки.', 'roles' => ['agent', 'mop'],
    ],
    'locations.subject.group' => [
        'group' => 'Местоположение', 'name' => 'Сотрудник на карте своей группы', 'description' => 'Включает сотрудников этой роли в карту наблюдателей из той же группы. Наблюдателю нужны просмотр местоположения и область своей группы. Не меняет просмотр собственных координат и не разрешает передачу координат.', 'roles' => ['agent'],
    ],
    'locations.view' => [
        'group' => 'Местоположение',
        'name' => 'Просмотр местоположения',
        'description' => 'Открывает модуль местоположения. Список сотрудников и исторические координаты ограничены текущей областью видимости.',
        'roles_config' => 'location_tracking.viewer_roles',
    ],
    'new_buildings.manage' => [
        'group' => 'Новостройки',
        'name' => 'Работа с жилыми комплексами',
        'description' => 'Создание и редактирование ЖК в выбранной области доступа. Дополнительно выберите свои ЖК, свой филиал или все филиалы. Учётная запись должна быть активна.',
        'roles' => ['superadmin', 'admin', 'owner', 'branch_director', 'agent', 'mop'],
    ],
    'new_buildings.manage_all' => [
        'group' => 'Новостройки',
        'name' => 'ЖК всех филиалов',
        'description' => 'Расширяет область управления жилыми комплексами до всех филиалов. Требуется право работы с ЖК.',
        'roles' => ['superadmin', 'admin', 'owner'],
        'sensitive' => true,
    ],
    'new_buildings.publish' => [
        'group' => 'Новостройки',
        'name' => 'Публикация жилых комплексов',
        'description' => 'Публикация, архивирование и импорт данных доступного жилого комплекса.',
        'roles' => ['superadmin', 'admin', 'owner', 'branch_director'],
    ],
    'clients.create' => [
        'group' => 'Контакты', 'name' => 'Создание контактов', 'description' => 'Создание контакта в доступной области. Для типа покупатель, продавец или оба типа требуется соответствующее разрешение.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'marketing', 'mop', 'agent', 'manager', 'operator', 'intern'],
    ],
    'clients.update' => [
        'group' => 'Контакты', 'name' => 'Изменение контактов', 'description' => 'Изменение доступных контактов с сохранением ограничений филиала, группы, владельца и участников.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'marketing', 'mop', 'agent', 'manager', 'operator', 'intern'],
    ],
    'clients.delete' => [
        'group' => 'Контакты', 'name' => 'Удаление контактов', 'description' => 'Удаление доступных контактов; ограничения связанных данных сохраняются.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'marketing', 'mop', 'agent', 'manager', 'operator', 'intern'],
    ],
    'clients.buyer.create' => [
        'group' => 'Контакты', 'name' => 'Создание покупателей', 'description' => 'Создание контактов покупателей при наличии общего права создания контактов.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'marketing', 'mop', 'agent', 'manager', 'operator', 'intern'],
    ],
    'clients.seller.create' => [
        'group' => 'Контакты', 'name' => 'Создание продавцов', 'description' => 'Создание контактов продавцов при наличии общего права создания контактов.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'marketing', 'mop', 'agent', 'manager', 'operator', 'intern'],
    ],
    'clients.both.create' => [
        'group' => 'Контакты', 'name' => 'Совмещение покупателя и продавца', 'description' => 'Создание контакта, который является одновременно покупателем и продавцом.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'marketing', 'mop', 'agent', 'manager', 'operator', 'intern'],
    ],
    'clients.collaborators.create' => [
        'group' => 'Контакты', 'name' => 'Добавление участников контакта', 'description' => 'Предоставление сотрудникам совместного доступа к контакту. Проверки владельца и доступной области сохраняются.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'marketing', 'mop', 'agent', 'manager', 'operator', 'intern'],
    ],
    'clients.collaborators.delete' => [
        'group' => 'Контакты', 'name' => 'Удаление участников контакта', 'description' => 'Удаление совместного доступа участника контакта в пределах прав управления этим контактом.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'marketing', 'mop', 'agent', 'manager', 'operator', 'intern'],
    ],
    'client_needs.create' => [
        'group' => 'Контакты', 'name' => 'Создание потребностей', 'description' => 'Добавление потребностей доступного клиента.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'marketing', 'mop', 'agent', 'manager', 'operator', 'intern'],
    ],
    'client_needs.update' => [
        'group' => 'Контакты', 'name' => 'Изменение потребностей', 'description' => 'Изменение потребностей доступного клиента.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'marketing', 'mop', 'agent', 'manager', 'operator', 'intern'],
    ],
    'client_needs.delete' => [
        'group' => 'Контакты', 'name' => 'Удаление потребностей', 'description' => 'Удаление потребностей доступного клиента.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'marketing', 'mop', 'agent', 'manager', 'operator', 'intern'],
    ],
    'clients.catalog.view' => [
        'group' => 'Контакты', 'name' => 'Каталог свободных клиентов', 'description' => 'Просмотр общего каталога свободных клиентов и счётчиков. Во «Все клиенты» доступны телефоны. Требуется хотя бы одна доступная подборка. Закрепление и просмотр своих полученных клиентов требуют отдельного права.', 'roles' => ['admin', 'superadmin', 'intern', 'agent', 'rop', 'mop'],
    ],
    'clients.catalog.list.agents' => [
        'group' => 'Контакты', 'name' => 'Общий каталог: от миллиона', 'description' => 'Подборка свободных клиентов с открытыми потребностями и суммой на руках от 1 000 000 сомони. Требуется просмотр общего каталога. Телефоны скрыты до закрепления; обычная область CRM не расширяется.', 'roles' => ['admin', 'superadmin', 'agent', 'rop', 'mop'],
    ],
    'clients.catalog.list.interns' => [
        'group' => 'Контакты', 'name' => 'Общий каталог: 300–800 тысяч', 'description' => 'Подборка свободных клиентов с открытыми потребностями и суммой на руках 300 000–800 000 сомони. Требуется просмотр общего каталога. Телефоны скрыты до закрепления; сначала показываются давно добавленные клиенты.', 'roles' => ['admin', 'superadmin', 'intern', 'agent', 'rop', 'mop'],
    ],
    'clients.catalog.list.unattended' => [
        'group' => 'Контакты', 'name' => 'Общий каталог: все клиенты без потребностей', 'description' => 'Активные покупатели без добавленных потребностей независимо от даты и активности. Продавцы без роли покупателя исключены. Номера телефонов видны сразу. Заполнение потребности закрепляет клиента за сотрудником.', 'roles' => ['admin', 'superadmin', 'intern', 'agent', 'rop', 'mop'],
    ],
    'clients.catalog.claim' => [
        'group' => 'Контакты', 'name' => 'Взять клиента из каталога', 'description' => 'Закрепление свободного клиента за собой. Без дневного лимита. Сохраняются проверка филиала и защита от одновременного получения.', 'roles' => ['agent', 'intern'],
    ],
    'clients.dictionaries.manage' => [
        'group' => 'Контакты', 'name' => 'Справочники контактов и потребностей', 'description' => 'Изменение типов клиентов, типов и статусов потребностей.', 'roles' => ['admin', 'superadmin', 'marketing'],
    ],
    'audit.api.view' => [
        'group' => 'Администрирование', 'name' => 'Журнал API-запросов', 'description' => 'Просмотр запросов, ошибок и деталей обращений к API. Может содержать служебную информацию.', 'roles' => ['admin', 'superadmin'], 'sensitive' => true,
    ],
    'kpi.plans.manage' => [
        'group' => 'KPI', 'name' => 'Управление планами', 'description' => 'Создание и изменение KPI-планов в разрешённой области. Проверки периода и подчинённости сохраняются.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'mop'],
    ],
    'kpi.operations.manage' => [
        'group' => 'KPI', 'name' => 'Настройки операций KPI', 'description' => 'Изменение расписания Telegram-отчётов и доступ к подбору текущих сотрудников для корректировок. Внесение корректировок, история и блокировки периодов разрешаются отдельными правами. Глобальные настройки остаются недоступными РОП.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director'],
    ],
    'kpi.inactive.view' => [
        'group' => 'KPI', 'name' => 'Неактивные сотрудники в KPI', 'description' => 'Разрешает включать неактивных сотрудников в выборки KPI внутри текущей области.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'owner'],
    ],
    'daily_reports.own.view' => [
        'group' => 'Ежедневные отчёты', 'name' => 'Просмотр своего отчёта', 'description' => 'Чтение личного ежедневного отчёта и доступных периодов.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'agent', 'mop', 'intern', 'owner'],
    ],
    'daily_reports.own.edit' => [
        'group' => 'Ежедневные отчёты', 'name' => 'Изменение своего отчёта', 'description' => 'Заполнение личного ежедневного отчёта. Дедлайн, блокировки периодов и ограничения полей сохраняются.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'agent', 'mop', 'intern', 'owner'],
    ],
    'motivation.manage' => [
        'group' => 'Мотивация', 'name' => 'Управление мотивацией', 'description' => 'Настройка наград, достижений и выдачи вознаграждений в доступной области.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'owner'],
    ],
    'motivation.own.view' => [
        'group' => 'Мотивация', 'name' => 'Личные достижения', 'description' => 'Просмотр личной мотивации и достижений сотрудника.', 'roles' => ['agent', 'mop'],
    ],
    'properties.control_report.view' => [
        'group' => 'Недвижимость', 'name' => 'Отчёт контроля объектов', 'description' => 'Просмотр сводки контроля закрытых объектов, справочников её фильтров и экспорт CSV. Сделки в сводке и экспорте ограничены областью видимости сделок. Режим контроля на сайте включается отдельным правом.', 'roles' => ['admin', 'superadmin', 'security'],
    ],
    'liquidity.view' => [
        'group' => 'Ликвидность', 'name' => 'Оценка ликвидности', 'description' => 'Просмотр оценки и факторов ликвидности доступных объявлений.', 'roles' => ['admin', 'superadmin', 'agent', 'intern', 'mop', 'rop', 'branch_director', 'marketing', 'reels_manager'],
    ],
    'liquidity.promotion.manage' => [
        'group' => 'Ликвидность', 'name' => 'Маркетинговое продвижение', 'description' => 'Запись плана, публикации, пропуска и показателей продвижения объекта в разрешённой области ликвидности. Требует отдельной области объектов; обязательные группы РОП сохраняются. Режим и кнопка на сайте настраиваются отдельно.', 'roles' => ['admin', 'superadmin', 'marketing', 'reels_manager'],
    ],
    'liquidity.priority.manage' => [
        'group' => 'Ликвидность', 'name' => 'Приоритет объектов', 'description' => 'Настройка бизнес-приоритета доступных объектов.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'mop'],
    ],
    'liquidity.queue.view' => [
        'group' => 'Ликвидность', 'name' => 'Очередь ликвидности', 'description' => 'Просмотр рабочей очереди объектов в доступной области.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'mop', 'marketing', 'reels_manager'],
    ],
    'liquidity.settings.manage' => [
        'group' => 'Ликвидность', 'name' => 'Запуск пересчёта ликвидности', 'description' => 'Ставит в очередь пересчёт оценки конкретного объекта в разрешённой области ликвидности. Не изменяет формулу расчёта или параметры рынка. Требует отдельной области объектов; обязательные группы РОП сохраняются.', 'roles' => ['admin', 'superadmin'], 'sensitive' => true,
    ],
    'leads.scope.all' => [
        'exclusive_group' => 'leads.scope',
        'group' => 'CRM · Лиды', 'name' => 'Лиды всех филиалов', 'description' => 'Просмотр лидов всех филиалов. Для РОП сохраняется обязательная граница закреплённых групп. Действия с лидами выдаются отдельно.', 'roles' => ['superadmin', 'admin', 'owner', 'marketing'], 'sensitive' => true,
    ],
    'leads.scope.branch' => [
        'exclusive_group' => 'leads.scope',
        'group' => 'CRM · Лиды', 'name' => 'Лиды своего филиала', 'description' => 'Просмотр всех лидов своего филиала. РОП видит только лиды закреплённых за ним групп.', 'roles' => ['branch_director', 'rop', 'operator', 'manager'],
    ],
    'leads.scope.own' => [
        'exclusive_group' => 'leads.scope',
        'group' => 'CRM · Лиды', 'name' => 'Свои лиды', 'description' => 'Просмотр созданных вами или назначенных вам лидов внутри вашего филиала. Доступ ко всему филиалу имеет приоритет над этим разрешением.', 'roles' => ['agent', 'mop'],
    ],
    'deals.defaults.assign_creator' => [
        'group' => 'CRM · Сделки', 'name' => 'Текущий пользователь — ответственный сделки по умолчанию',
        'description' => 'При сохранении сделки с пустым ответственным назначает текущего пользователя. Явно выбранный ответственный сохраняется. По умолчанию: агент, менеджер и оператор. Права действий, область данных и допустимость ответственного проверяются отдельно.',
        'roles' => ['agent', 'manager', 'operator'],
    ],
    'leads.defaults.assign_creator' => [
        'group' => 'CRM · Лиды', 'name' => 'Создатель лида — ответственный по умолчанию',
        'description' => 'При создании лида без выбранного ответственного назначает текущего пользователя. Явно выбранный ответственный сохраняется. По умолчанию: агент, МОП, менеджер и оператор. Права создания, область данных и допустимость ответственного проверяются отдельно.',
        'roles' => ['agent', 'mop', 'manager', 'operator'],
    ],
    'leads.create' => [
        'group' => 'CRM · Лиды', 'name' => 'Создание лидов', 'description' => 'Создание лида внутри разрешённой области данных.', 'roles' => ['superadmin', 'admin', 'owner', 'marketing', 'branch_director', 'rop', 'operator', 'manager', 'agent', 'mop'],
    ],
    'leads.update' => [
        'group' => 'CRM · Лиды', 'name' => 'Изменение лидов', 'description' => 'Редактирование контактов, статуса и ответственного доступного лида.', 'roles' => ['superadmin', 'admin', 'owner', 'marketing', 'branch_director', 'rop', 'operator', 'manager', 'agent', 'mop'],
    ],
    'leads.delete' => [
        'group' => 'CRM · Лиды', 'name' => 'Удаление лидов', 'description' => 'Удаление доступных лидов с записью действия в журнале.', 'roles' => ['superadmin', 'admin', 'owner', 'marketing', 'branch_director', 'rop', 'operator', 'manager', 'agent', 'mop'], 'sensitive' => true,
    ],
    'leads.convert' => [
        'group' => 'CRM · Лиды', 'name' => 'Преобразование лида', 'description' => 'Преобразование доступного лида в контакт и сделку. Это разрешение включает создание связанных записей в рамках преобразования.', 'roles' => ['superadmin', 'admin', 'owner', 'marketing', 'branch_director', 'rop', 'operator', 'manager', 'agent', 'mop'],
    ],
    'deals.scope.all' => [
        'group' => 'CRM · Сделки', 'name' => 'Все сделки', 'description' => 'Сделки всех филиалов. Действия с данными разрешаются отдельно; обязательные ограничения закреплённых групп сохраняются.', 'roles' => ['admin', 'superadmin', 'marketing'], 'exclusive_group' => 'deals.scope', 'sensitive' => true,
    ],
    'deals.scope.branch' => [
        'group' => 'CRM · Сделки', 'name' => 'Сделки своего филиала', 'description' => 'Все сделки своего филиала; РОП ограничен закреплёнными группами. Действия с данными разрешаются отдельно; обязательные ограничения закреплённых групп сохраняются.', 'roles' => ['branch_director', 'rop', 'manager'], 'exclusive_group' => 'deals.scope',
    ],
    'deals.scope.own' => [
        'group' => 'CRM · Сделки', 'name' => 'Свои сделки', 'description' => 'Созданные вами и назначенные вам сделки своего филиала. Действия с данными разрешаются отдельно; обязательные ограничения закреплённых групп сохраняются.', 'roles' => ['agent', 'operator'], 'exclusive_group' => 'deals.scope',
    ],
    'deals.scope.hr' => [
        'group' => 'CRM · Сделки', 'name' => 'Только найм', 'description' => 'Сделки только в HR-воронке найма. Действия с данными разрешаются отдельно; обязательные ограничения закреплённых групп сохраняются.', 'roles' => ['hr'], 'exclusive_group' => 'deals.scope',
    ],
    'deals.site.control' => [
        'group' => 'CRM · Сделки', 'name' => 'Режим контроля объектов на сайте', 'description' => 'Открывает сделки в режиме контроля объектов: список вместо канбана, фильтры этапов проверки и дат событий. Не меняет область видимости сделок и не даёт права на действия. Для сводки, справочников контроля и экспорта дополнительно нужен доступ к отчёту контроля объектов.', 'roles' => ['security'],
    ],
    'deals.scope.control' => [
        'group' => 'CRM · Сделки', 'name' => 'Только контроль объектов', 'description' => 'Карточки только в активной воронке контроля объектов. Действия с данными разрешаются отдельно; обязательные ограничения закреплённых групп сохраняются.', 'roles' => ['security'], 'exclusive_group' => 'deals.scope',
    ],
    'pipelines.scope.all' => [
        'group' => 'CRM · Воронки', 'name' => 'Все воронки', 'description' => 'Доступ к воронкам всех филиалов. Действия с данными разрешаются отдельно; обязательные ограничения закреплённых групп сохраняются.', 'roles' => ['admin', 'superadmin', 'marketing'], 'exclusive_group' => 'pipelines.scope', 'sensitive' => true,
    ],
    'pipelines.scope.branch' => [
        'group' => 'CRM · Воронки', 'name' => 'Воронки своего филиала', 'description' => 'Воронки своего филиала и общие воронки без филиала. Действия с данными разрешаются отдельно; обязательные ограничения закреплённых групп сохраняются.', 'roles' => ['branch_director', 'rop', 'manager', 'agent', 'operator'], 'exclusive_group' => 'pipelines.scope',
    ],
    'pipelines.scope.hr' => [
        'group' => 'CRM · Воронки', 'name' => 'Воронка найма', 'description' => 'Доступ только к HR-воронке найма. Действия с данными разрешаются отдельно; обязательные ограничения закреплённых групп сохраняются.', 'roles' => ['hr'], 'exclusive_group' => 'pipelines.scope',
    ],
    'pipelines.scope.control' => [
        'group' => 'CRM · Воронки', 'name' => 'Воронка контроля', 'description' => 'Доступ только к активной воронке контроля объектов. Действия с данными разрешаются отдельно; обязательные ограничения закреплённых групп сохраняются.', 'roles' => ['security'], 'exclusive_group' => 'pipelines.scope',
    ],
    'deals.create' => [
        'group' => 'CRM · Сделки', 'name' => 'Создание сделок', 'description' => 'Создание сделки в доступной воронке и области данных.', 'roles' => ['admin', 'superadmin', 'marketing', 'branch_director', 'rop', 'manager', 'agent', 'operator', 'hr'],
    ],
    'deals.update' => [
        'group' => 'CRM · Сделки', 'name' => 'Редактирование сделок', 'description' => 'Изменение доступных сделок. Системные карточки контроля требуют отдельного права редактирования.', 'roles' => ['admin', 'superadmin', 'marketing', 'branch_director', 'rop', 'manager', 'agent', 'operator', 'hr'],
    ],
    'deals.delete' => [
        'group' => 'CRM · Сделки', 'name' => 'Удаление сделок', 'description' => 'Удаление доступных сделок. Для карточек контроля требуется отдельное право.', 'roles' => ['admin', 'superadmin', 'marketing', 'branch_director', 'rop', 'manager', 'agent', 'operator', 'hr'], 'sensitive' => true,
    ],
    'deals.move' => [
        'group' => 'CRM · Сделки', 'name' => 'Перемещение сделок', 'description' => 'Перемещение доступных сделок между этапами. Переходы карточек контроля дополнительно ограничены правилами процесса.', 'roles' => ['admin', 'superadmin', 'marketing', 'branch_director', 'rop', 'manager', 'agent', 'operator', 'hr', 'security'],
    ],
    'deals.activities.create' => [
        'group' => 'CRM · Сделки', 'name' => 'Действия и комментарии по сделке', 'description' => 'Запись звонков, комментариев, меток и дат контакта по доступной сделке. Смена этапа требует права перемещения, а назначение ответственного — редактирования сделки.', 'roles' => ['admin', 'superadmin', 'marketing', 'branch_director', 'rop', 'manager', 'agent', 'operator', 'hr', 'security'],
    ],
    'deals.related_control.view' => [
        'group' => 'CRM · Сделки', 'name' => 'Контроль своих объектов', 'description' => 'Включает в выборку своих сделок карточки контроля по вашим объявлениям.', 'roles' => ['agent', 'intern'],
    ],
    'deals.control.delete' => [
        'group' => 'CRM · Сделки', 'name' => 'Удаление карточек контроля', 'description' => 'Удаление доступных карточек контроля объектов с сохранением аудита. Требуется общее право удаления сделок.', 'roles' => ['admin', 'superadmin'], 'sensitive' => true,
    ],
    'deals.control.edit' => [
        'group' => 'CRM · Сделки', 'name' => 'Редактирование данных карточки контроля', 'description' => 'Изменение основных данных системной карточки контроля. Требуется общее право редактирования сделок.', 'roles' => ['admin', 'superadmin'], 'sensitive' => true,
    ],
    'deals.control.claim' => [
        'group' => 'CRM · Сделки', 'name' => 'Взять карточку контроля', 'description' => 'Назначить себя ответственным за свободную новую карточку контроля.', 'roles' => ['security'],
    ],
    'deals.control.deadline' => [
        'group' => 'CRM · Сделки', 'name' => 'Срок проверки карточки', 'description' => 'Изменение срока следующего действия по карточке контроля.', 'roles' => ['admin', 'superadmin', 'security'],
    ],
    'deals.control.review' => [
        'group' => 'CRM · Сделки', 'name' => 'Проверка службой безопасности', 'description' => 'Переходы проверки СБ по доступным карточкам контроля с соблюдением обязательных комментариев.', 'roles' => ['admin', 'superadmin', 'security'],
    ],
    'deals.control.correct' => [
        'group' => 'CRM · Сделки', 'name' => 'Исправления филиала', 'description' => 'Переходы уточнения и исправления по карточкам своего филиала.', 'roles' => ['admin', 'superadmin', 'branch_director', 'rop', 'manager', 'agent', 'operator'],
    ],
    'deals.control.manage_all' => [
        'group' => 'CRM · Сделки', 'name' => 'Все переходы контроля', 'description' => 'Позволяет выполнять переходы СБ и филиала для любой доступной карточки контроля.', 'roles' => ['admin', 'superadmin'], 'sensitive' => true,
    ],
    'pipelines.manage' => [
        'group' => 'CRM · Воронки', 'name' => 'Настройка воронок', 'description' => 'Создание и изменение воронок и этапов внутри выбранной области. Для области найма доступно изменение существующей HR-воронки.', 'roles' => ['admin', 'superadmin', 'marketing', 'branch_director', 'hr'],
    ],
    'deals.properties.all' => [
        'group' => 'CRM · Сделки', 'name' => 'Привязка: Объекты всех филиалов', 'description' => 'Определяет, какие объявления можно прикреплять к доступным сделкам. Само изменение сделки требует отдельного разрешения.', 'exclusive_group' => 'deals.properties', 'roles' => ['admin', 'superadmin', 'marketing'],
    ],
    'deals.properties.branch' => [
        'group' => 'CRM · Сделки', 'name' => 'Привязка: Объекты своего филиала', 'description' => 'Определяет, какие объявления можно прикреплять к доступным сделкам. Само изменение сделки требует отдельного разрешения.', 'exclusive_group' => 'deals.properties', 'roles' => ['branch_director', 'rop', 'manager', 'operator'],
    ],
    'deals.properties.group' => [
        'group' => 'CRM · Сделки', 'name' => 'Привязка: Объекты своей группы', 'description' => 'Определяет, какие объявления можно прикреплять к доступным сделкам. Само изменение сделки требует отдельного разрешения.', 'exclusive_group' => 'deals.properties', 'roles' => ['mop'],
    ],
    'deals.properties.own' => [
        'group' => 'CRM · Сделки', 'name' => 'Привязка: Свои объекты', 'description' => 'Определяет, какие объявления можно прикреплять к доступным сделкам. Само изменение сделки требует отдельного разрешения.', 'exclusive_group' => 'deals.properties', 'roles' => ['agent', 'intern'],
    ],
    'clients.scope.all' => [
        'group' => 'CRM · Клиенты', 'name' => 'Клиенты всех филиалов', 'description' => 'Просмотр всех клиентов. Изменение клиентов требует отдельных разрешений. Закреплённые группы РОП остаются обязательным ограничением.', 'roles' => ['admin', 'superadmin', 'marketing'], 'exclusive_group' => 'clients.scope',
    ],
    'clients.scope.branch' => [
        'group' => 'CRM · Клиенты', 'name' => 'Клиенты своего филиала', 'description' => 'Просмотр клиентов своего филиала без ограничений по типу контакта. Для РОП — только закреплённые группы.', 'roles' => ['branch_director', 'rop'], 'exclusive_group' => 'clients.scope',
    ],
    'clients.scope.own' => [
        'group' => 'CRM · Клиенты', 'name' => 'Свои клиенты', 'description' => 'Просмотр клиентов своего филиала, которых сотрудник создал или за которых отвечает. При создании сотрудник назначается автором и ответственным.', 'roles' => ['intern'], 'exclusive_group' => 'clients.scope',
    ],
    'clients.scope.agent_policy' => [
        'group' => 'CRM · Клиенты', 'name' => 'Клиенты по настройкам агентов', 'description' => 'Применяет настройки видимости клиентов и продавцов, а также режим видимости контактов группы. Сохраняет действующие правила агента, менеджера и оператора.', 'roles' => ['agent', 'manager', 'operator'], 'exclusive_group' => 'clients.scope',
    ],
    'clients.scope.group_policy' => [
        'group' => 'CRM · Клиенты', 'name' => 'Клиенты по настройкам группы', 'description' => 'Применяет режим видимости контактов группы. Без собственной группы доступ закрыт; ограничения видимости продавцов для агентов не применяются.', 'roles' => ['mop'], 'exclusive_group' => 'clients.scope',
    ],
    'clients.shared.view' => [
        'group' => 'CRM · Клиенты', 'name' => 'Клиенты совместной работы', 'description' => 'Дополнительно показывает клиентов, к которым сотрудник добавлен как участник совместной работы. Ограничения закреплённых групп РОП сохраняются.', 'roles' => ['agent', 'manager', 'operator', 'mop', 'hr', 'security', 'reels_manager', 'owner'],
    ],
    'clients.collaborators.manage_all' => [
        'group' => 'CRM · Клиенты', 'name' => 'Участники доступных клиентов', 'description' => 'Разрешает управлять участниками любого доступного клиента. Без этого права — только у клиентов, за которых сотрудник отвечает. Добавление и удаление требуют отдельных разрешений.', 'roles' => ['admin', 'superadmin', 'marketing', 'branch_director', 'rop'],
    ],
    'clients.settings.manage' => [
        'group' => 'CRM · Клиенты', 'name' => 'Настройки видимости клиентов', 'description' => 'Изменение общих настроек видимости клиентов и продавцов для ролей с областью «Клиенты по настройкам агентов».', 'roles' => ['admin', 'superadmin', 'marketing'],
    ],
    'clients.properties.all' => [
        'group' => 'CRM · Клиенты', 'name' => 'Связь клиентов с любыми объектами', 'description' => 'Разрешает прикреплять существующего клиента к объектам всех филиалов.', 'roles' => ['admin', 'superadmin', 'marketing'], 'exclusive_group' => 'clients.properties',
    ],
    'clients.properties.branch' => [
        'group' => 'CRM · Клиенты', 'name' => 'Связь клиентов с объектами филиала', 'description' => 'Разрешает прикреплять клиента к объектам своего филиала. Для РОП сохраняется ограничение закреплённых групп.', 'roles' => ['branch_director', 'rop', 'manager', 'operator'], 'exclusive_group' => 'clients.properties',
    ],
    'clients.properties.own' => [
        'group' => 'CRM · Клиенты', 'name' => 'Связь клиентов со своими объектами', 'description' => 'Разрешает прикреплять клиента к своим объектам в своём филиале.', 'roles' => ['agent', 'mop', 'intern'], 'exclusive_group' => 'clients.properties',
    ],
    'clients.attach' => [
        'group' => 'CRM · Клиенты', 'name' => 'Использование существующего клиента',
        'description' => 'Прикрепление существующего контакта к доступному контексту CRM и включение в совместную работу. Сохраняются проверки филиала, группы и доступа к связанному объекту.',
        'roles' => ['admin', 'superadmin', 'marketing', 'hr', 'security', 'branch_director', 'rop', 'mop', 'agent', 'intern', 'manager', 'operator', 'reels_manager', 'owner'],
    ],
    'clients.duplicates.search' => [
        'group' => 'CRM · Клиенты', 'name' => 'Поиск дубликатов клиентов',
        'description' => 'Проверка совпадений по телефону, имени и почте. Недоступные контакты показываются с маскировкой личных данных.',
        'roles' => ['admin', 'superadmin', 'marketing', 'hr', 'security', 'branch_director', 'rop', 'mop', 'agent', 'intern', 'manager', 'operator', 'reels_manager', 'owner'],
    ],
    'bookings.scope.all' => [
        'group' => 'Показы и бронирования', 'name' => 'Все показы', 'description' => 'Просмотр показов всех филиалов. Для РОП сохраняется ограничение закреплённых групп.', 'roles' => ['admin', 'superadmin', 'marketing', 'hr', 'accountant', 'security', 'manager', 'operator', 'reels_manager', 'intern', 'external_agent', 'owner'], 'exclusive_group' => 'bookings.scope',
    ],
    'bookings.scope.agent' => [
        'group' => 'Показы и бронирования', 'name' => 'Назначенные показы', 'description' => 'Просмотр показов, в которых сотрудник указан агентом.', 'roles' => ['agent'], 'exclusive_group' => 'bookings.scope',
    ],
    'bookings.scope.client' => [
        'group' => 'Показы и бронирования', 'name' => 'Показы клиента', 'description' => 'Просмотр показов, привязанных к аккаунту клиента.', 'roles' => ['client'], 'exclusive_group' => 'bookings.scope',
    ],
    'bookings.scope.branch' => [
        'group' => 'Показы и бронирования', 'name' => 'Показы своего филиала', 'description' => 'Просмотр показов агентов своего филиала. Для РОП выборка строится по закреплённым группам записей.', 'roles' => ['rop', 'branch_director'], 'exclusive_group' => 'bookings.scope',
    ],
    'bookings.scope.group' => [
        'group' => 'Показы и бронирования', 'name' => 'Показы своей группы', 'description' => 'Просмотр показов агентов своей группы. Без назначенной группы доступ закрыт.', 'roles' => ['mop'], 'exclusive_group' => 'bookings.scope',
    ],
    'bookings.create' => [
        'group' => 'Показы и бронирования', 'name' => 'Создание показов', 'description' => 'Создание показа с действующим агентом, объектом и клиентом. Сохраняются проверки времени, связанных записей и групп.', 'roles' => ['admin', 'superadmin', 'marketing', 'hr', 'security', 'manager', 'operator', 'reels_manager', 'intern', 'rop', 'branch_director', 'mop', 'agent', 'owner'],
    ],
    'bookings.update.own' => [
        'group' => 'Показы и бронирования', 'name' => 'Изменение назначенных показов', 'description' => 'Изменение времени, заметки и клиента показа, в котором сотрудник указан агентом.', 'roles' => ['admin', 'superadmin', 'marketing', 'hr', 'security', 'manager', 'operator', 'reels_manager', 'intern', 'rop', 'branch_director', 'mop', 'agent', 'owner'],
    ],
    'bookings.update.all' => [
        'group' => 'Показы и бронирования', 'name' => 'Изменение любых показов', 'description' => 'Изменение времени, заметки и клиента любого показа. Для РОП сохраняются закреплённые группы.', 'roles' => ['admin', 'superadmin', 'marketing'],
    ],
    'bookings.agent.assign' => [
        'group' => 'Показы и бронирования', 'name' => 'Смена агента показа', 'description' => 'Назначение другого действующего агента при редактировании показа. Требуется право изменения самого показа.', 'roles' => ['admin', 'superadmin', 'marketing'],
    ],
    'bookings.reports.view' => [
        'group' => 'Показы и бронирования', 'name' => 'Отчёт по показам', 'description' => 'Просмотр отчёта по агентам в пределах области видимости показов.', 'roles' => ['admin', 'superadmin', 'hr', 'security', 'manager', 'operator', 'reels_manager', 'intern', 'rop', 'branch_director', 'mop', 'agent', 'owner'],
    ],
    'users.scope.all' => [
        'group' => 'Сотрудники', 'name' => 'Пользователи всех филиалов', 'description' => 'Просмотр пользователей всех филиалов. Изменение учётных записей требует отдельных прав.', 'roles' => ['admin', 'superadmin', 'marketing', 'hr'], 'exclusive_group' => 'users.scope', 'sensitive' => true,
    ],
    'users.scope.branch' => [
        'group' => 'Сотрудники', 'name' => 'Пользователи своего филиала', 'description' => 'Просмотр пользователей своего филиала. Для РОП дополнительно действуют закреплённые группы и допустимые роли сотрудников.', 'roles' => ['branch_director', 'rop', 'mop', 'agent'], 'exclusive_group' => 'users.scope',
    ],
    'users.agents.directory' => [
        'group' => 'Сотрудники', 'name' => 'Краткий каталог ответственных',
        'description' => 'Возвращает минимальные данные агентов и МОП для выбора ответственного: идентификатор, имя, телефон, фото, публичную роль, статус и идентификаторы филиала и группы. Доступ ограничен своим филиалом, а в режиме закреплённых групп — только назначенными группами. Не открывает полные профили сотрудников, их почту, дату рождения, способ входа или Telegram-данные.',
        'roles' => array_values(array_diff([...array_column((require __DIR__.'/roles.php')['system'], 'slug'), 'owner'], ['client', 'external_agent'])), 'sensitive' => true,
    ],
    'users.clients.view' => [
        'group' => 'Сотрудники', 'name' => 'Просмотр клиентских аккаунтов', 'description' => 'Дополнительно показывает клиентские аккаунты без привязки к филиалу. Для РОП сохраняются групповые ограничения.', 'roles' => ['branch_director'],
    ],
    'users.ungrouped.view' => [
        'group' => 'Сотрудники', 'name' => 'Просмотр сотрудников без группы своего филиала',
        'description' => 'В режиме закреплённых групп показывает действующих сотрудников команды без основной группы в своём филиале. Не открывает их рабочие записи. Редактирование аккаунта требует права редактирования сотрудников; назначение группы требует отдельного права.',
        'roles' => ['rop'], 'sensitive' => true,
    ],
    'users.ungrouped.assign' => [
        'group' => 'Сотрудники', 'name' => 'Назначение сотрудников без группы в свои группы',
        'description' => 'Разрешает назначить действующему сотруднику без группы своего филиала одну из закреплённых за руководителем групп через проверяемый план передачи активных записей. Требует права просмотра сотрудников без группы. Не разрешает менять роль, пароль, филиал или сотрудников чужих групп.',
        'roles' => [], 'sensitive' => true,
    ],
    'users.unassigned.view' => [
        'group' => 'Сотрудники', 'name' => 'Сотрудники без филиала', 'description' => 'Разрешает включать сотрудников без назначенного филиала в списки своего филиала.', 'roles' => ['branch_director'],
    ],
    'users.create' => [
        'group' => 'Сотрудники', 'name' => 'Создание сотрудников', 'description' => 'Создание учётных записей в пределах правил назначения ролей и филиала.', 'roles' => ['admin', 'superadmin', 'marketing', 'hr', 'branch_director', 'rop'], 'sensitive' => true,
    ],
    'users.update' => [
        'group' => 'Сотрудники', 'name' => 'Редактирование сотрудников', 'description' => 'Действие с доступной учётной записью в пределах политики управления ролями. Редактирование включает контактные данные и сброс пароля; увольнение сохраняет обязательное перераспределение записей.', 'roles' => ['admin', 'superadmin', 'marketing', 'hr', 'branch_director', 'rop', 'mop', 'agent'], 'sensitive' => true,
    ],
    'users.dismiss' => [
        'group' => 'Сотрудники', 'name' => 'Увольнение сотрудников', 'description' => 'Действие с доступной учётной записью в пределах политики управления ролями. Редактирование включает контактные данные и сброс пароля; увольнение сохраняет обязательное перераспределение записей.', 'roles' => ['admin', 'superadmin', 'marketing', 'hr', 'branch_director', 'rop', 'mop', 'agent'], 'sensitive' => true,
    ],
    'users.restore' => [
        'group' => 'Сотрудники', 'name' => 'Восстановление сотрудников', 'description' => 'Восстановление уволенных сотрудников в пределах области и политики управления.', 'roles' => ['admin', 'superadmin', 'hr', 'branch_director'], 'sensitive' => true,
    ],
    'users.manage_all_roles' => [
        'group' => 'Сотрудники', 'name' => 'Управление аккаунтами любых ролей', 'description' => 'Разрешает действия с аккаунтами любых ролей, включая администраторов, в доступной области. Требуются отдельные права изменения или увольнения. Это чувствительное право позволяет влиять на доступ других пользователей.', 'roles' => ['admin', 'superadmin', 'marketing', 'mop', 'agent'], 'exclusive_group' => 'users.management_policy', 'sensitive' => true,
    ],
    'users.manage_hr_roles' => [
        'group' => 'Сотрудники', 'name' => 'Кадровая политика управления', 'description' => 'Разрешает кадровые действия с ролями, у которых включены соответствующие настройки участия: создание, редактирование, увольнение и восстановление. Нужны отдельные права действия и назначения роли; область доступа сохраняется. По умолчанию воспроизводит прежние кадровые ограничения.', 'roles' => ['hr'], 'exclusive_group' => 'users.management_policy',
    ],
    'users.manage_branch_roles' => [
        'group' => 'Сотрудники', 'name' => 'Политика руководителя филиала', 'description' => 'Разрешает действия с ролями, у которых включена настройка управления через ограниченный набор ролей филиала. Нужны отдельные права действия и доступ к пользователю. В режиме закреплённых групп действует настройка участия сотрудника в команде.', 'roles' => ['branch_director', 'rop'], 'exclusive_group' => 'users.management_policy',
    ],
    'users.security_attendance.assign' => [
        'group' => 'Сотрудники', 'name' => 'Назначение филиалов посещаемости', 'description' => 'Назначение филиалов посещаемости сотруднику, у роли которого включён режим назначенных филиалов. Не изменяет его роль и основной филиал. Создание и редактирование сотрудника требуют отдельных прав.', 'roles' => ['admin', 'superadmin'], 'sensitive' => true,
    ],
    'users.report_agents.view_all' => [
        'group' => 'Сотрудники', 'name' => 'Список агентов для отчёта по объектам', 'description' => 'Просмотр краткого списка агентов для фильтров отчёта по объектам без общего доступа к карточкам сотрудников.', 'roles' => ['accountant'],
    ],
];


$permissions['public_team.subject.profile'] = [
    'group' => 'Публичная команда', 'name' => 'Публикация сотрудников этой роли',
    'description' => 'Публикует активных сотрудников этой роли в команде и рейтингах сайта, открывает публичный профиль и работу с отзывами. Без входа доступны имя, фотография, телефон, описание, должность и опубликованные отзывы. По умолчанию: агент и МОП. Не меняет модерацию отзывов, активность сотрудника или формулы рейтинга. Снятие закрывает новые обращения к профилю и отзывам.',
    'roles' => ['agent', 'mop'], 'sensitive' => true, 'subject_policy' => true,
];

$permissions['users.hr.convert_employee_to_client'] = [
    'group' => 'Сотрудники', 'name' => 'Перевод сотрудника в клиентский аккаунт кадровым менеджером',
    'description' => 'Снимает отдельный запрет кадрового управления на замену роли сотрудника ролью клиента. По умолчанию выключено. Требует редактирования сотрудника и права назначения роли клиента; защита дополнительных привилегий сохраняется. Филиал и основная группа очищаются только после проверки отсутствия рабочих записей, требующих передачи.',
    'roles' => [], 'sensitive' => true,
];

$permissions['users.directory.view'] = [
    'group' => 'Сотрудники', 'name' => 'Раздел управления сотрудниками',
    'description' => 'Открывает раздел сотрудников на сайте. Состав списка определяется областью видимости; изменение аккаунтов требует отдельных прав. Краткие списки сотрудников в других формах сохраняют свои правила.',
    'roles' => ['admin', 'superadmin', 'marketing', 'hr', 'branch_director', 'rop'],
];

$permissions['users.record_counts.view'] = ['group' => 'Перенос записей', 'name' => 'Счётчики записей сотрудников', 'description' => 'Показывает количество объектов, клиентов, сделок и показов на сотруднике.', 'roles' => ['admin', 'superadmin', 'hr', 'marketing', 'branch_director', 'rop']];
$permissions['users.record_counts.all_branches'] = ['group' => 'Перенос записей', 'name' => 'Счётчики записей всех филиалов', 'description' => 'Считает записи сотрудников по всем филиалам. Без права — только свой филиал; закреплённые группы РОП остаются обязательными.', 'roles' => ['admin', 'superadmin', 'hr', 'marketing']];
$permissions['users.dismissal.all_branches'] = ['group' => 'Перенос записей', 'name' => 'Перераспределение при увольнении между филиалами', 'description' => 'Разрешает обрабатывать записи и получателей разных филиалов при увольнении. Для смены группы требуются дополнительные права переноса записей.', 'roles' => ['admin', 'superadmin', 'hr', 'marketing', 'mop', 'agent']];
$permissions['records.transfer'] = ['group' => 'Перенос записей', 'name' => 'Перенос записей между группами', 'description' => 'Перенос доступной записи к активному ответственному в другую группу с проверкой версии и обязательной причиной. Действуют дополнительные права соответствующего раздела и ограничения связанных записей.', 'roles' => ['admin', 'superadmin', 'branch_director', 'rop']];
$permissions['records.transfer.all_branches'] = ['group' => 'Перенос записей', 'name' => 'Перенос записей между филиалами', 'description' => 'Расширяет разрешённые исходные и целевые группы переноса на все филиалы. Для РОП закреплённые группы остаются обязательными.', 'roles' => ['admin', 'superadmin']];
$permissions['users.dismissal.employee_records'] = ['group' => 'Перенос записей', 'name' => 'Передача всех записей своего сотрудника при увольнении', 'description' => 'Для РОП и директора филиала: включает записи без группы и из других филиалов только в плане увольнения своего сотрудника. Получатели остаются в доступной области: свои группы для РОП, свой филиал для директора. Не открывает общий доступ к чужим записям.', 'roles' => ['rop', 'branch_director']];
$permissions['users.dismissal.change_group'] = ['group' => 'Перенос записей', 'name' => 'Смена группы записей при увольнении', 'description' => 'Разрешает включать смену группы в план увольнения. Для РОП перенос объектов сохраняет отдельные ограничения; связанные задачи следуют за родительской записью.', 'roles' => ['admin', 'superadmin', 'branch_director', 'rop']];

$permissions['users.group_transfer'] = ['group' => 'Перенос записей', 'name' => 'Перевод сотрудника в другую группу', 'description' => 'Перевод агента, стажёра или МОП с явным планом обработки каждой активной записи. Перенос записей требует соответствующих разрешений. Групповые ограничения РОП сохраняются.', 'roles' => ['admin', 'superadmin', 'branch_director', 'rop']];
$permissions['users.group_transfer.all_branches'] = ['group' => 'Перенос записей', 'name' => 'Перевод сотрудника между филиалами', 'description' => 'Разрешает выбирать исходного сотрудника и целевую группу в других филиалах. Для переноса записей между филиалами требуется отдельное право.', 'roles' => ['admin', 'superadmin'], 'sensitive' => true];

$taskRoles = [...array_column((require __DIR__.'/roles.php')['system'], 'slug'), 'owner'];
$taskOwnRoles = array_values(array_diff($taskRoles, ['admin', 'superadmin', 'rop', 'branch_director', 'mop']));
$taskGlobalAssignees = array_values(array_diff($taskRoles, ['rop', 'branch_director']));
$permissions['tasks.scope.all'] = ['group' => 'CRM · Задачи', 'name' => 'Все задачи', 'description' => 'Просмотр задач всех сотрудников. Для РОП сохраняются закреплённые группы.', 'roles' => ['admin', 'superadmin'], 'exclusive_group' => 'tasks.scope'];
$permissions['tasks.scope.branch'] = ['group' => 'CRM · Задачи', 'name' => 'Задачи своего филиала', 'description' => 'Просмотр задач исполнителей своего филиала. Для РОП — задачи закреплённых групп.', 'roles' => ['branch_director', 'rop'], 'exclusive_group' => 'tasks.scope'];
$permissions['tasks.scope.group'] = ['group' => 'CRM · Задачи', 'name' => 'Задачи своей группы', 'description' => 'Просмотр задач исполнителей своей группы.', 'roles' => ['mop'], 'exclusive_group' => 'tasks.scope'];
$permissions['tasks.scope.own'] = ['group' => 'CRM · Задачи', 'name' => 'Назначенные задачи', 'description' => 'Просмотр задач, в которых сотрудник указан исполнителем.', 'roles' => $taskOwnRoles, 'exclusive_group' => 'tasks.scope'];
$permissions['tasks.create'] = ['group' => 'CRM · Задачи', 'name' => 'Создание задач', 'description' => 'Создание задач с проверкой типа, результата звонка, исполнителя и связанных записей.', 'roles' => $taskRoles];
$permissions['tasks.update'] = ['group' => 'CRM · Задачи', 'name' => 'Изменение и выполнение задач', 'description' => 'Изменение доступных задач, завершение и возврат в работу. Связанные задачи сохраняют группу родительской записи.', 'roles' => $taskRoles];
$permissions['tasks.assign.all'] = ['group' => 'CRM · Задачи', 'name' => 'Исполнители задач всех филиалов', 'description' => 'Разрешает назначать создаваемую задачу исполнителю из любого филиала. Групповые проверки РОП и связи с родительской записью сохраняются.', 'roles' => $taskGlobalAssignees, 'exclusive_group' => 'tasks.assign'];
$permissions['tasks.assign.branch'] = ['group' => 'CRM · Задачи', 'name' => 'Исполнители задач своего филиала', 'description' => 'Разрешает назначать создаваемые задачи исполнителям своего филиала. Для РОП сохраняются закреплённые группы.', 'roles' => ['branch_director', 'rop'], 'exclusive_group' => 'tasks.assign'];
$permissions['tasks.module.view'] = ['group' => 'CRM · Задачи', 'name' => 'Раздел задач на сайте', 'description' => 'Открывает раздел задач CRM на сайте. Нужна также область видимости задач; действия разрешаются отдельно.', 'roles' => ['admin', 'superadmin', 'marketing', 'agent', 'mop', 'manager', 'operator', 'rop', 'branch_director']];

$permissions['crm_reports.scope.all'] = ['group' => 'CRM · Отчёты', 'name' => 'Отчёты всех филиалов', 'description' => 'Показатели операторов и менеджеров всех филиалов с выбором сотрудника и периода. Для режима закреплённых групп требуется отдельное право отчёта своих групп.', 'roles' => ['admin', 'superadmin'], 'exclusive_group' => 'crm_reports.scope'];
$permissions['crm_reports.scope.branch'] = ['group' => 'CRM · Отчёты', 'name' => 'Отчёты своего филиала', 'description' => 'Показатели операторов и менеджеров своего филиала. Требуется назначенный филиал; ограничение РОП сохраняется.', 'roles' => ['branch_director'], 'exclusive_group' => 'crm_reports.scope'];
$permissions['crm_reports.scope.assigned_groups'] = ['group' => 'CRM · Отчёты', 'name' => 'Отчёты закреплённых групп', 'description' => 'Показатели операторов и менеджеров только закреплённых групп: ограничивает сотрудников, заявки и сделки. Требуется режим доступа только к закреплённым группам и назначенный филиал.', 'roles' => ['rop'], 'exclusive_group' => 'crm_reports.scope'];
$permissions['crm_reports.scope.own_operator'] = ['group' => 'CRM · Отчёты', 'name' => 'Личные показатели оператора', 'description' => 'Только собственные показатели обработки заявок. Строка отчёта формируется для сотрудника с ролью оператора.', 'roles' => ['operator'], 'exclusive_group' => 'crm_reports.scope'];
$permissions['crm_reports.scope.own_manager'] = ['group' => 'CRM · Отчёты', 'name' => 'Личные показатели менеджера', 'description' => 'Только собственные показатели контроля объектов. Строка отчёта формируется для сотрудника с ролью менеджера.', 'roles' => ['manager'], 'exclusive_group' => 'crm_reports.scope'];

$catalogWriters = array_values(array_diff([...array_column((require __DIR__.'/roles.php')['system'], 'slug'), 'owner'], ['client', 'external_agent', 'accountant']));
foreach (require __DIR__.'/catalog_permissions.php' as $catalog => $definition) {
    $permissions['catalogs.entries.'.$catalog.'.manage'] = [
        'group' => 'Изменение справочников', 'name' => $definition['name'],
        'description' => 'Создание, изменение и удаление записей справочника «'.$definition['name'].'». Доступ к странице управления и объединение используемых записей требуют отдельных прав управления справочниками.',
        'roles' => $catalogWriters,
    ];
}

$permissions['branch_groups.scope.all'] = ['group' => 'Группы сотрудников', 'name' => 'Группы всех филиалов', 'description' => 'Просмотр групп, настроек видимости контактов и количества связанных записей всех филиалов. Для РОП сохраняются закреплённые группы.', 'roles' => ['admin', 'superadmin', 'marketing'], 'exclusive_group' => 'branch_groups.scope'];
$permissions['branch_groups.scope.branch'] = ['group' => 'Группы сотрудников', 'name' => 'Группы своего филиала', 'description' => 'Просмотр групп и связанных счётчиков своего филиала. РОП видит только закреплённые группы.', 'roles' => ['branch_director', 'rop', 'agent', 'manager', 'operator'], 'exclusive_group' => 'branch_groups.scope'];
$permissions['branch_groups.labels.list'] = ['group' => 'Группы сотрудников', 'name' => 'Названия групп для выбора', 'description' => 'Список названий и филиалов групп для табеля и назначения сотрудников, без CRM-счётчиков и настроек. Полная область просмотра имеет приоритет.', 'roles' => ['hr', 'accountant']];
$permissions['branch_groups.labels.show'] = ['group' => 'Группы сотрудников', 'name' => 'Название отдельной группы', 'description' => 'Получение названия и филиала выбранной группы без настроек и связанных данных.', 'roles' => ['hr']];
$permissions['branch_groups.merge'] = ['group' => 'Группы сотрудников', 'name' => 'Объединение групп', 'description' => 'Перенос действующих сотрудников и активных записей между группами одного филиала. История, уволенные сотрудники, настройки и закрепления РОП сохраняются. Требуются права просмотра и изменения обеих групп. Недоступно в режиме закреплённых групп.', 'roles' => [], 'sensitive' => true];
$permissions['branch_groups.manage.all'] = ['group' => 'Группы сотрудников', 'name' => 'Изменение групп всех филиалов', 'description' => 'Создание групп, изменение настроек и удаление пустых групп во всех филиалах. Для существующих групп требуется область просмотра. РОП не меняет структуру групп.', 'roles' => ['admin', 'superadmin', 'marketing'], 'exclusive_group' => 'branch_groups.manage'];
$permissions['branch_groups.manage.branch'] = ['group' => 'Группы сотрудников', 'name' => 'Изменение групп своего филиала', 'description' => 'Создание, изменение и удаление пустых групп своего филиала. Для существующих групп требуется область просмотра. Защита связанных записей сохраняется; РОП не меняет структуру групп.', 'roles' => ['branch_director'], 'exclusive_group' => 'branch_groups.manage'];
$permissions['branch_groups.module.view'] = ['group' => 'Группы сотрудников', 'name' => 'Раздел управления группами на сайте', 'description' => 'Открывает страницу групп. Область просмотра и изменение структуры назначаются отдельно.', 'roles' => ['admin', 'superadmin', 'marketing', 'rop', 'branch_director']];

$permissions['catalogs.entries.branches.manage']['roles'] = array_values(array_diff($catalogWriters, ['rop']));
$permissions['catalogs.entries.branches.manage']['description'] = 'Создание филиалов, изменение названия, координат и фотографии, удаление пустых филиалов. Связанные сотрудники и групповые данные защищены от удаления. РОП не меняет структуру филиалов.';
$permissions['branches.module.view'] = ['group' => 'Структура компании', 'name' => 'Раздел филиалов на сайте', 'description' => 'Открывает страницу управления филиалами. Для изменения данных нужно отдельное право изменения справочника филиалов. Публичный список филиалов доступен без этого права.', 'roles' => ['admin', 'superadmin', 'marketing']];

$permissions['rop_groups.scope.all'] = ['group' => 'Закреплённые группы', 'name' => 'Закреплённые группы всех филиалов', 'description' => 'Просмотр закреплённых групп сотрудников всех филиалов. Для изменения нужно отдельное право.', 'roles' => ['admin', 'superadmin'], 'exclusive_group' => 'rop_groups.scope'];
$permissions['rop_groups.scope.branch'] = ['group' => 'Закреплённые группы', 'name' => 'Закреплённые группы своего филиала', 'description' => 'Просмотр закреплённых групп сотрудников своего филиала. Для изменения нужно отдельное право.', 'roles' => ['branch_director'], 'exclusive_group' => 'rop_groups.scope'];
$permissions['rop_groups.scope.self'] = ['group' => 'Закреплённые группы', 'name' => 'Просмотр своих закреплённых групп', 'description' => 'Просмотр собственных групп при включённом режиме «Доступ только к закреплённым группам». Не позволяет самостоятельно расширять доступ.', 'roles' => ['rop'], 'exclusive_group' => 'rop_groups.scope'];
$permissions['rop_groups.manage'] = ['group' => 'Закреплённые группы', 'name' => 'Изменение закреплённых групп', 'description' => 'Назначение и снятие групп у сотрудников с режимом «Доступ только к закреплённым группам» в разрешённой области. Группы должны относиться к филиалу сотрудника. Изменения версионируются и записываются в журнал. Сотрудник с этим режимом не может менять назначения, даже при наличии данного права.', 'roles' => ['admin', 'superadmin', 'branch_director'], 'sensitive' => true];
$permissions['group_access_review.scope.all'] = ['group' => 'Группы сотрудников', 'name' => 'Разбор групповой принадлежности всех филиалов', 'description' => 'Просмотр очереди записей с неопределённой или противоречивой группой во всех филиалах. Не даёт доступа к содержимому исходных карточек. Недоступно РОП: группа записей ещё не установлена.', 'roles' => ['admin', 'superadmin'], 'exclusive_group' => 'group_access_review.scope'];
$permissions['group_access_review.scope.branch'] = ['group' => 'Группы сотрудников', 'name' => 'Разбор групповой принадлежности своего филиала', 'description' => 'Просмотр очереди проблем групповой принадлежности только своего филиала. Требуется назначенный филиал; исходные карточки проверяются отдельно. Недоступно РОП.', 'roles' => ['branch_director'], 'exclusive_group' => 'group_access_review.scope'];

$permissions['payment_programs.global.manage'] = ['group' => 'Условия покупки', 'name' => 'Общие ипотечные программы', 'description' => 'Просмотр и изменение общих ипотечных программ, не привязанных к конкретному ЖК. Требуется активная учётная запись; публикация разрешается отдельно.', 'roles' => ['admin', 'superadmin', 'owner']];
$permissions['payment_programs.building.manage'] = ['group' => 'Условия покупки', 'name' => 'Программы покупки доступных ЖК', 'description' => 'Просмотр и изменение условий покупки в доступном жилом комплексе. Дополнительно требуется право управления этим ЖК; доступ к чужим ЖК не расширяется.', 'roles' => ['admin', 'superadmin', 'owner', 'branch_director', 'agent', 'mop']];
$permissions['payment_programs.publish'] = ['group' => 'Условия покупки', 'name' => 'Подтверждение и публикация программ', 'description' => 'Публикация, отклонение и архивирование доступных программ покупки. Подтверждающие данные, срок действия и проверка версии обязательны. Без этого права изменения опубликованных условий отправляются на модерацию.', 'roles' => ['admin', 'superadmin', 'owner', 'branch_director'], 'sensitive' => true];

$permissions['new_buildings.manage_all']['exclusive_group'] = 'new_buildings.scope';
$permissions['new_buildings.scope.branch'] = ['group' => 'Новостройки', 'name' => 'ЖК своего филиала', 'description' => 'Область управления ЖК своего филиала. Требуется право работы с ЖК и назначенный филиал.', 'roles' => ['branch_director'], 'exclusive_group' => 'new_buildings.scope'];
$permissions['new_buildings.scope.own'] = ['group' => 'Новостройки', 'name' => 'Свои и назначенные ЖК', 'description' => 'Область управления ЖК, где сотрудник является автором или ответственным. При создании и смене филиала сохраняется ограничение своим филиалом.', 'roles' => ['agent', 'mop'], 'exclusive_group' => 'new_buildings.scope'];
$permissions['new_buildings.assign'] = ['group' => 'Новостройки', 'name' => 'Назначение консультанта ЖК', 'description' => 'Выбор другого активного сотрудника с правом работы с ЖК в филиале комплекса. Для изменения самого ЖК нужны права управления; публикация разрешается отдельно.', 'roles' => ['admin', 'superadmin', 'owner', 'branch_director']];

$reelRoles = ['admin', 'superadmin', 'marketing', 'reels_manager', 'rop', 'branch_director'];
$permissions['reels.scope.all'] = ['group' => 'Ролики', 'name' => 'Ролики всех филиалов', 'description' => 'Область управления роликами всех филиалов. Для РОП сохраняются закреплённые группы.', 'roles' => ['admin', 'superadmin', 'marketing', 'reels_manager'], 'exclusive_group' => 'reels.scope'];
$permissions['reels.scope.branch'] = ['group' => 'Ролики', 'name' => 'Ролики своего филиала', 'description' => 'Ролики объектов сотрудников своего филиала и отдельные ролики авторов своего филиала. Для РОП — только закреплённые группы.', 'roles' => ['rop', 'branch_director'], 'exclusive_group' => 'reels.scope'];
foreach (['view' => ['Просмотр и раздел управления', 'Просмотр неопубликованных роликов и доступ к управлению в выбранной области. Публичная лента доступна отдельно.'], 'create' => ['Загрузка роликов', 'Создание роликов и завершение прямой загрузки. Нужны просмотр и область управления.'], 'update' => ['Редактирование роликов', 'Изменение видео, обложки, текста и привязки к объекту в доступной области. Замена видео запускает обработку заново.'], 'publish' => ['Публикация и архивирование', 'Публикация готового ролика, возврат в черновик и архивирование в доступной области.'], 'delete' => ['Удаление роликов', 'Удаление доступного ролика и его медиафайлов.']] as $action => [$name, $description]) {
    $permissions['reels.'.$action] = ['group' => 'Ролики', 'name' => $name, 'description' => $description, 'roles' => $reelRoles];
}

$storyRoles = [...array_column((require __DIR__.'/roles.php')['system'], 'slug'), 'owner'];
$storyWriters = array_values(array_diff($storyRoles, ['client']));
$permissions['stories.own.view'] = ['group' => 'Истории', 'name' => 'Просмотр своих историй', 'description' => 'Список своих историй, включая черновики, архив и удалённые записи. Публичная лента доступна отдельно. Для РОП внутренний раздел историй закрыт до появления надёжной групповой принадлежности.', 'roles' => $storyRoles];
foreach (['create' => ['Создание историй', 'Создание своих историй из медиа, объекта или опубликованного ролика. Для немедленной публикации нужно право изменения статуса своих историй.'], 'update' => ['Редактирование своих историй', 'Изменение текста, времени начала и медиа своих историй.'], 'delete' => ['Удаление своих историй', 'Перевод своих историй в удалённые с сохранением записи в истории.'], 'status' => ['Публикация и скрытие своих историй', 'Публикация, повторная публикация, архивирование и скрытие своих историй. Лимиты активных историй сохраняются.']] as $action => [$name, $description]) {
    $permissions['stories.'.$action] = ['group' => 'Истории', 'name' => $name, 'description' => $description.' Для РОП внутренние операции с историями закрыты.', 'roles' => $storyWriters];
}
$permissions['stories.manage_all'] = ['group' => 'Истории', 'name' => 'Редактирование и удаление чужих историй', 'description' => 'Расширяет права редактирования и удаления на истории любых авторов. Для каждой операции требуется соответствующее право. Не открывает список модерации; для РОП внутренние операции закрыты.', 'roles' => ['admin', 'superadmin'], 'sensitive' => true];
foreach (['all' => ['Все истории для модерации', 'Истории авторов всех филиалов.', ['admin', 'superadmin']], 'branch' => ['Модерация своего филиала', 'Истории авторов своего филиала. Требуется назначенный филиал.', ['rop', 'branch_director']], 'group' => ['Модерация своей группы', 'Истории авторов своей группы. Требуется назначенная группа.', ['mop']]] as $scope => [$name, $description, $roles]) {
    $permissions['stories.moderation.scope.'.$scope] = ['group' => 'Истории', 'name' => $name, 'description' => $description.' Просмотр и изменение статуса разрешаются отдельно. Для РОП внутренний раздел историй закрыт до появления надёжной групповой принадлежности.', 'roles' => $roles, 'exclusive_group' => 'stories.moderation.scope'];
}
$permissions['stories.moderation.view'] = ['group' => 'Истории', 'name' => 'Просмотр очереди модерации', 'description' => 'Список историй в выбранной области модерации, включая черновики и скрытые записи. Для РОП раздел закрыт.', 'roles' => ['admin', 'superadmin', 'mop', 'rop', 'branch_director']];
$permissions['stories.moderation.status'] = ['group' => 'Истории', 'name' => 'Изменение статуса чужих историй', 'description' => 'Публикация, повторная публикация, скрытие и архивирование историй в области модерации. Лимиты активных историй сохраняются. Для РОП операция закрыта.', 'roles' => ['admin', 'superadmin', 'mop', 'rop', 'branch_director']];

$groupChatRoles = ['admin', 'superadmin', 'marketing', 'rop', 'branch_director', 'manager', 'operator', 'agent', 'reels_manager'];
$permissions['messaging.groups.join'] = ['group' => 'Групповые чаты', 'name' => 'Приглашение в групповые чаты', 'description' => 'Пользователя с этим правом можно включать в новые групповые чаты и приглашать в существующие. Существующее участие и история переписки сохраняются при отзыве. Для создания группы нужно отдельное право.', 'roles' => $groupChatRoles];
$permissions['messaging.groups.create'] = ['group' => 'Групповые чаты', 'name' => 'Создание групповых чатов', 'description' => 'Создание группы с выбранными участниками. Создателю и приглашённым нужно право приглашения в групповые чаты. Не открывает чужую переписку.', 'roles' => $groupChatRoles];
$permissions['messaging.groups.manage_own'] = ['group' => 'Групповые чаты', 'name' => 'Управление участниками своей группы', 'description' => 'Добавление и удаление участников, если пользователь является владельцем или администратором конкретного чата. Ограничения филиала при добавлении сохраняются; владельца чата удалить нельзя.', 'roles' => [...array_column((require __DIR__.'/roles.php')['system'], 'slug'), 'owner']];
$permissions['messaging.groups.manage_all'] = ['group' => 'Групповые чаты', 'name' => 'Управление участниками любых групп', 'description' => 'Добавление и удаление участников групповых чатов без роли администратора конкретного чата. Ограничения филиала при добавлении сохраняются; владельца удалить нельзя. Само по себе не даёт чтения переписки.', 'roles' => ['admin', 'superadmin', 'manager', 'operator'], 'sensitive' => true];

$personalStaffRoles = [...array_values(array_diff(array_column((require __DIR__.'/roles.php')['system'], 'slug'), ['client', 'external_agent'])), 'owner'];
$permissions['messaging.personal.staff'] = ['group' => 'Личные чаты', 'name' => 'Переписка с сотрудниками', 'description' => 'Создание личного диалога и отправка сообщений другим пользователям с этим правом. По умолчанию — в одном филиале; межфилиальный доступ выдаётся отдельно. История доступна только участникам.', 'roles' => $personalStaffRoles];
$permissions['messaging.personal.global'] = ['group' => 'Личные чаты', 'name' => 'Переписка между филиалами', 'description' => 'Разрешает общение с сотрудниками других филиалов в обоих направлениях, если обе стороны имеют право переписки с сотрудниками. Также снимает ограничение филиала при приглашении в групповой чат. Не открывает чужую переписку.', 'roles' => ['admin', 'superadmin', 'owner', 'marketing', 'hr', 'accountant', 'reels_manager']];
$permissions['messaging.personal.to_agents'] = ['group' => 'Личные чаты', 'name' => 'Клиентская сторона диалога', 'description' => 'Позволяет выбирать пользователей с правом «Обслуживание клиентов в личных чатах» и переписываться с ними без ограничения филиала. По умолчанию назначено клиентам; роль аккаунта не меняется.', 'roles' => ['client']];
$permissions['messaging.personal.to_clients'] = ['group' => 'Личные чаты', 'name' => 'Обслуживание клиентов в личных чатах', 'description' => 'Переписка с пользователями, имеющими право «Клиентская сторона диалога», без ограничения филиала. Такой сотрудник появляется в их списке собеседников. По умолчанию назначено агентам.', 'roles' => ['agent']];
$permissions['messaging.personal.site'] = ['group' => 'Личные чаты', 'name' => 'Выбор собеседников на сайте', 'description' => 'Открывает выбор собеседников на сайте и позволяет другим пользователям сайта выбирать этот аккаунт. Сам диалог дополнительно проверяется по правам переписки и области филиалов.', 'roles' => [...$groupChatRoles, 'client']];

$permissions['messaging.support.receive'] = ['group' => 'Поддержка', 'name' => 'Получение новых обращений', 'description' => 'Автоматически подключает сотрудника к новым обращениям пользователей и гостей как участника поддержки. Даёт доступ к этим диалогам и уведомлениям. Отзыв прекращает новые подключения; участие в уже назначенных диалогах сохраняется, как при прежней смене роли.', 'roles' => ['admin', 'superadmin', 'manager', 'operator'], 'sensitive' => true];

$permissions['bookings.site.edit'] = ['group' => 'Бронирования', 'name' => 'Редактирование бронирований на сайте', 'description' => 'Включает форму редактирования бронирования в отчёте на сайте. Дополнительно требуется право изменения своих или любых бронирований. По умолчанию выключено у всех ролей: до RBAC эта форма была недоступна. Не меняет права мобильного приложения и API.', 'roles' => []];

$permissions['users.site.mutate'] = ['group' => 'Сотрудники', 'name' => 'Изменение пользователей на сайте', 'description' => 'Показывает действия редактирования и увольнения в интерфейсе сайта. Для операции нужны соответствующие серверные права и доступ к пользователю. Сохраняет прежнее отсутствие этих кнопок у агентов и МОП.', 'roles' => ['admin', 'superadmin', 'marketing', 'hr', 'rop', 'branch_director']];
$permissions['users.site.admin_targets'] = ['group' => 'Сотрудники', 'name' => 'Изменение администраторов на сайте', 'description' => 'Разрешает действия сайта с аккаунтами администраторов и суперадминистраторов при наличии остальных прав управления пользователями. По умолчанию маркетологу не выдано, как в прежнем интерфейсе.', 'roles' => ['admin', 'superadmin'], 'sensitive' => true];
$permissions['users.site.dismiss_clients'] = ['group' => 'Сотрудники', 'name' => 'Отключение клиентских аккаунтов на сайте', 'description' => 'Открывает действие увольнения/отключения для клиентского аккаунта при наличии серверного права и доступа к этому клиенту. Редактирование контактных данных клиента этим правом не регулируется.', 'roles' => ['admin', 'superadmin', 'marketing'], 'sensitive' => true];

$permissions['daily_reports.finalized.edit'] = ['group' => 'Ежедневные отчёты', 'name' => 'Изменение финализированного отчёта', 'description' => 'Разрешает изменение отчёта с отметкой финализации при наличии права редактирования самого отчёта. Не отменяет запрет повторной отправки, дедлайн и блокировку периода.', 'roles' => ['admin', 'superadmin', 'owner', 'rop', 'branch_director'], 'sensitive' => true];
$permissions['daily_reports.submission.required'] = ['group' => 'Ежедневные отчёты', 'name' => 'Обязательная сдача ежедневного отчёта', 'description' => 'Обязывает сотрудников роли сдавать отчёт за предыдущий день. После установленного времени несданный отчёт отмечается как обязательный; если включена общая блокировка до сдачи, сохраняется доступ к профилю, выходу и разрешённым маршрутам отчёта. Не даёт права заполнять отчёт: его нужно назначить отдельно. Начальные роли берутся из действующей настройки обязательной сдачи.', 'roles_config' => 'kpi.daily_report.enforced_roles'];
$permissions['daily_reports.locked_period.override'] = ['group' => 'Ежедневные отчёты', 'name' => 'Исключение для заблокированного периода', 'description' => 'Разрешает менять доступные ежедневные отчёты в заблокированном периоде через личную форму и общий API отчётов. В форме правки отчёта сотрудника проверки блокировки и дедлайна остаются обязательными. Остальные права редактирования необходимы.', 'roles' => [...array_values(array_diff(array_column((require __DIR__.'/roles.php')['system'], 'slug'), ['agent', 'mop', 'intern'])), 'owner'], 'sensitive' => true];

foreach (['all' => ['Карточки отчётов всех филиалов', 'Просмотр карточек ежедневных отчётов агентов и МОП любых филиалов.', ['admin', 'superadmin', 'owner']], 'branch' => ['Карточки отчётов своего филиала', 'Просмотр карточек ежедневных отчётов агентов и МОП своего филиала. Требуется назначенный филиал.', ['rop', 'branch_director']], 'own' => ['Только своя карточка отчёта', 'Просмотр только собственной карточки ежедневного отчёта сотрудника.', ['agent', 'mop', 'intern']]] as $scope => [$name, $description, $roles]) {
    $permissions['daily_reports.employee.scope.'.$scope] = ['group' => 'Ежедневные отчёты', 'name' => $name, 'description' => $description.' Для РОП сохраняются закреплённые группы и историческая принадлежность отчёта. Изменение требует отдельного права; доступ к спискам и личной форме настраивается отдельно.', 'roles' => $roles, 'exclusive_group' => 'daily_reports.employee.scope'];
}
$permissions['daily_reports.employee.edit'] = ['group' => 'Ежедневные отчёты', 'name' => 'Изменение карточки отчёта сотрудника', 'description' => 'Изменение ручных показателей в доступной карточке отчёта сотрудника. Нужна область доступа к карточкам. Блокировки, дедлайн, финализация и ограничения повторной отправки проверяются отдельно.', 'roles' => ['admin', 'superadmin', 'owner', 'rop', 'branch_director', 'agent', 'mop', 'intern']];

$dailyOwnListRoles = array_values(array_diff(array_column((require __DIR__.'/roles.php')['system'], 'slug'), ['admin', 'superadmin', 'rop', 'branch_director', 'mop']));
foreach (['all' => ['Список отчётов всех филиалов', 'Просмотр всех ежедневных отчётов.', ['admin', 'superadmin', 'owner']], 'branch' => ['Список отчётов своего филиала', 'Просмотр отчётов сотрудников своего филиала. Требуется назначенный филиал.', ['rop', 'branch_director']], 'own' => ['Список своих отчётов', 'Просмотр списка только собственных ежедневных отчётов.', $dailyOwnListRoles], 'own_group' => ['Свои отчёты с фильтрами своей группы', 'Просмотр только своих отчётов; фильтры сотрудников, группы и филиала ограничены своей группой. Сохраняет прежние ограничения МОП.', ['mop']]] as $scope => [$name, $description, $roles]) {
    $permissions['daily_reports.list.scope.'.$scope] = ['group' => 'Ежедневные отчёты', 'name' => $name, 'description' => $description.' Для РОП остаётся проверка закреплённых групп и исторической принадлежности. Доступ к карточке сотрудника задаётся отдельно.', 'roles' => $roles, 'exclusive_group' => 'daily_reports.list.scope'];
}
$permissions['daily_reports.list.edit'] = ['group' => 'Ежедневные отчёты', 'name' => 'Правка отчёта через общий API', 'description' => 'Изменение доступного отчёта через общий API ежедневных отчётов. Требуется область списка отчётов. Ограничения финализации, отправки и периода сохраняются; карточка отчёта сотрудника имеет отдельное право редактирования.', 'roles' => ['admin', 'superadmin', 'owner', 'rop', 'branch_director']];

$permissions['daily_reports.site.submission'] = ['group' => 'Ежедневные отчёты', 'name' => 'Страница сдачи ежедневного отчёта', 'description' => 'Открывает отдельную страницу сдачи отчёта. Для выбранной даты требуется просмотр своего отчёта, для текущего статуса — чтение собственной истории. Сохранение и отправка требуют изменения своего отчёта; дедлайн, закрытые периоды и финализация сохраняются.', 'roles' => ['agent', 'mop']];
$permissions['daily_reports.site.view'] = ['group' => 'Ежедневные отчёты', 'name' => 'Страница отчётов на сайте', 'description' => 'Открывает страницу ежедневных отчётов и пункт меню сайта. Личный и командный блоки включаются отдельно; серверные права просмотра и изменения обязательны.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'mop', 'agent', 'owner']];
$permissions['daily_reports.site.own'] = ['group' => 'Ежедневные отчёты', 'name' => 'Личный блок на сайте', 'description' => 'Показывает личную форму и историю отчётов на странице сайта. Требуется право просмотра своего отчёта; сохранение требует права изменения.', 'roles' => ['agent', 'mop', 'intern']];
$permissions['daily_reports.site.team'] = ['group' => 'Ежедневные отчёты', 'name' => 'Командный блок на сайте', 'description' => 'Показывает список отчётов с фильтрами на странице сайта. Нужна область доступа к списку; редактирование использует отдельные права карточки сотрудника.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'mop', 'owner']];

$dailyLegacyRoles = [...array_column((require __DIR__.'/roles.php')['system'], 'slug'), 'owner'];
$permissions['daily_reports.self_history.view'] = ['group' => 'Ежедневные отчёты', 'name' => 'Статус и история своих отчётов', 'description' => 'Просмотр статуса отправки, списка своих отчётов и отчёта за дату через общий API. Личная KPI-форма имеет отдельное право просмотра. По умолчанию доступ сохранён для всех прежних ролей.', 'roles' => $dailyLegacyRoles];
$permissions['daily_reports.self_submit.create'] = ['group' => 'Ежедневные отчёты', 'name' => 'Отправка своего отчёта через общий API', 'description' => 'Сохранение собственного отчёта через общий API ежедневных отчётов. Новая личная KPI-форма регулируется отдельным правом изменения. Периоды, финализация и повторная отправка проверяются отдельно.', 'roles' => $dailyLegacyRoles];
$permissions['daily_reports.submitted.override'] = ['group' => 'Ежедневные отчёты', 'name' => 'Повторная правка отправленного отчёта', 'description' => 'Разрешает правку уже отправленного отчёта через общий API и карточку сотрудника без персонального разрешения повторной правки. Требуются права самой операции. Дедлайн, финализация и блокировка периода сохраняются; новая личная KPI-форма остаётся закрыта после отправки.', 'roles' => ['admin', 'superadmin', 'owner', 'rop', 'branch_director'], 'sensitive' => true];

$kpiPlanManagers = ['admin', 'superadmin', 'owner', 'rop', 'branch_director', 'mop'];
$kpiPlanAllRoles = [...array_column((require __DIR__.'/roles.php')['system'], 'slug'), 'owner'];
foreach (['all' => ['Планы KPI всех филиалов', 'Область доступа к планам всех филиалов.', ['admin', 'superadmin', 'owner']], 'branch' => ['Планы KPI своего филиала', 'Область доступа к планам своего филиала и его групп.', ['rop', 'branch_director']], 'group' => ['Планы KPI своей группы', 'Планы своей группы; общие и массовые планы для роли РОП недоступны.', ['mop']], 'own' => ['Свой персональный план KPI', 'Область доступа только к собственному персональному плану.', array_values(array_diff($kpiPlanAllRoles, $kpiPlanManagers))]] as $scope => [$name, $description, $roles]) {
    $permissions['kpi.plans.scope.'.$scope] = ['group' => 'KPI', 'name' => $name, 'description' => $description.' Для РОП сохраняются закреплённые группы. Просмотр и изменение разрешаются отдельно.', 'roles' => $roles, 'exclusive_group' => 'kpi.plans.scope'];
}
foreach (['common.view' => ['Просмотр общих планов', 'Просмотр общих планов в выбранной области.', $kpiPlanManagers], 'common.manage' => ['Изменение общих планов', 'Изменение общих планов в выбранной области. Требуется также право управления планами.', array_values(array_diff($kpiPlanManagers, ['mop']))], 'bulk.manage' => ['Массовое назначение планов', 'Назначение планов нескольким сотрудникам выбранной области с проверкой каждого получателя. Требуется право управления планами.', $kpiPlanManagers], 'user.view' => ['Просмотр персональных планов', 'Просмотр персонального и действующего плана сотрудника в выбранной области.', $kpiPlanAllRoles], 'user.manage' => ['Изменение персональных планов', 'Изменение персональных планов в выбранной области. Требуется также право управления планами.', $kpiPlanManagers]] as $action => [$name, $description, $roles]) {
    $permissions['kpi.plans.'.$action] = ['group' => 'KPI', 'name' => $name, 'description' => $description.' Проверки периодов, конфликтов и состава показателей сохраняются.', 'roles' => $roles];
}

$permissions['kpi.plans.common.global.view'] = ['group' => 'KPI', 'name' => 'Просмотр общего шаблона компании', 'description' => 'Позволяет явно открыть общий план без филиала и группы при ограниченной области KPI. Требуется просмотр общих планов. Наследование общего шаблона внутри доступного филиала сохраняется.', 'roles' => ['rop', 'branch_director', 'mop']];
$permissions['kpi.plans.common.global.manage'] = ['group' => 'KPI', 'name' => 'Изменение общего шаблона компании', 'description' => 'Позволяет изменять общий план без филиала и группы при ограниченной области KPI. Требуются управление планами и изменение общих планов. Сохраняет прежнюю возможность директора филиала; закреплённые группы РОП остаются обязательными.', 'roles' => ['rop', 'branch_director'], 'sensitive' => true];

$permissions['kpi.plans.list.view'] = ['group' => 'KPI', 'name' => 'История планов KPI', 'description' => 'Просмотр списка сохранённых общих и персональных планов с датами и количеством показателей. Область истории задаётся отдельно; открытие карточек требует соответствующих прав просмотра.', 'roles' => $kpiPlanAllRoles];
foreach (['all' => ['История планов всех филиалов', 'Список истории всех филиалов.', array_values(array_diff($kpiPlanAllRoles, ['rop', 'branch_director', 'mop']))], 'branch' => ['История планов своего филиала', 'Персональные планы сотрудников своего филиала, общие планы филиала и общие шаблоны без филиала.', ['rop', 'branch_director']], 'group' => ['История планов своей группы', 'Персональные планы сотрудников своей группы, общие планы группы и шаблоны без группы.', ['mop']]] as $scope => [$name, $description, $roles]) {
    $permissions['kpi.plans.list.scope.'.$scope] = ['group' => 'KPI', 'name' => $name, 'description' => $description.' Требуется просмотр истории. Для РОП сохраняется историческая принадлежность плана к закреплённым группам.', 'roles' => $roles, 'exclusive_group' => 'kpi.plans.list.scope'];
}

$permissions['kpi.plans.site.view'] = ['group' => 'KPI', 'name' => 'Страница планов на сайте', 'description' => 'Открывает страницу персональных, общих и массовых планов KPI. Просмотр данных, область доступа и действия на странице разрешаются отдельно.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'mop']];
$permissions['kpi.plans.site.menu'] = ['group' => 'KPI', 'name' => 'Планы KPI в основном меню', 'description' => 'Показывает пункт «Планы KPI» в основном меню сайта. Требуется доступ к странице планов. Сохраняет прежнюю видимость меню отдельно от доступа по ссылке.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director']];

$permissions['kpi.daily.input.manage'] = ['group' => 'KPI', 'name' => 'Сохранение ежедневного ввода KPI', 'description' => 'Сохраняет показатели сотрудников через таблицу ежедневного ввода KPI v2. Требуется область ввода. Права на планы KPI, личную форму отчёта и карточку отчёта сотрудника задаются отдельно. Ограничения исторических групп и блокировок РОП сохраняются.', 'roles' => $kpiPlanManagers];
foreach (['all' => ['Ежедневный ввод всех филиалов', 'Изменение показателей сотрудников всех филиалов.', ['admin', 'superadmin', 'owner']], 'branch' => ['Ежедневный ввод своего филиала', 'Изменение показателей сотрудников своего филиала.', ['rop', 'branch_director']], 'group' => ['Ежедневный ввод своей группы', 'Изменение показателей сотрудников своей группы.', ['mop']], 'own' => ['Ежедневный ввод только за себя', 'Изменение только собственных показателей.', []]] as $scope => [$name, $description, $roles]) {
    $permissions['kpi.daily.input.scope.'.$scope] = ['group' => 'KPI', 'name' => $name, 'description' => $description.' Требуется сохранение ежедневного ввода. РОП ограничен закреплёнными группами; для старых отчётов используется историческая группа.', 'roles' => $roles, 'exclusive_group' => 'kpi.daily.input.scope'];
}

$permissions['kpi.daily.site.edit'] = ['group' => 'KPI', 'name' => 'Заполнение личной формы ежедневного KPI на сайте', 'description' => 'Включает поля, сохранение черновика и отправку на странице «Ежедневный KPI». Нужны доступ к странице показателей, просмотр и изменение своего ежедневного отчёта. Дедлайн, закрытые периоды и запрет повторной отправки сохраняются.', 'roles' => ['agent', 'mop']];
$permissions['kpi.monthly.site.banner'] = ['group' => 'KPI', 'name' => 'Личный месячный KPI в шапке сайта', 'description' => 'Показывает блок «Мой KPI за месяц» на страницах сайта. Загружает только показатели текущего сотрудника за текущий месяц. Требуются просмотр показателей KPI и область доступа; ссылка на подробности доступна только с правом открытия страниц KPI. Не меняет расчёт показателей и должности участников KPI.', 'roles' => ['agent', 'mop']];
$permissions['kpi.progress.site.card'] = ['group' => 'KPI', 'name' => 'Личная карточка прогресса на сайте', 'description' => 'Разрешает показ карточки «Мой KPI за сегодня» там, где она размещена на сайте. Требуется просмотр показателей KPI; отметка сдачи ежедневки дополнительно требует чтения собственной истории отчётов.', 'roles' => ['agent', 'mop']];
$permissions['kpi.reports.view'] = ['group' => 'KPI', 'name' => 'Просмотр показателей KPI', 'description' => 'Чтение дневных и сводных показателей KPI, связанных задач и личного прогресса, включая прежние сводки ежедневных отчётов. Для чужого прогресса и сводных отчётов требуется область просмотра; собственный прогресс доступен и без назначенного филиала. Состав показателей и целевые должности сотрудников сохраняются. Доступ к странице сайта задаётся отдельно.', 'roles' => $kpiPlanAllRoles];
foreach (['all' => ['Показатели всех филиалов', 'Просмотр показателей всех филиалов.', ['admin', 'superadmin', 'owner']], 'branch' => ['Показатели своего филиала', 'Просмотр показателей сотрудников своего филиала.', ['rop', 'branch_director']], 'group' => ['Показатели своей группы', 'Просмотр показателей сотрудников своей группы.', ['mop']], 'own' => ['Только свои показатели', 'Просмотр только собственных показателей и задач.', array_values(array_diff($kpiPlanAllRoles, $kpiPlanManagers))]] as $scope => [$name, $description, $roles]) {
    $permissions['kpi.reports.scope.'.$scope] = ['group' => 'KPI', 'name' => $name, 'description' => $description.' Требуется просмотр показателей. РОП ограничен закреплёнными группами; для истории сохраняется принадлежность отчётов на дату записи.', 'roles' => $roles, 'exclusive_group' => 'kpi.reports.scope'];
}

$kpiFilteredReportRoles = array_values(array_diff([...array_column((require __DIR__.'/roles.php')['system'], 'slug'), 'owner'], ['intern']));
$permissions['kpi.reports.site.restrict_rows'] = ['group' => 'KPI · Отображение', 'name' => 'Фильтр должностей в таблицах KPI', 'description' => 'На недельной, дневной сводной и месячной страницах показываются только строки ролей с настройкой «Роль в таблицах KPI». Сохраняет прежний фильтр агент/МОП. Отключение показывает все строки, разрешённые серверной областью. Не даёт права чтения данных.', 'roles' => $kpiFilteredReportRoles];
foreach (['dashboard' => ['Дашборд', ['agent' => ['agent'], 'mop' => ['mop'], 'rop' => ['admin', 'superadmin', 'owner', 'rop', 'branch_director']]]] as $view => [$label, $roleDefaults]) {
    foreach ($roleDefaults as $slug => $roles) {
        $permissions['kpi.reports.'.$view.'.role.'.$slug] = ['group' => 'KPI · Фильтр роли: '.$label, 'name' => $label.': роль «'.(['agent' => 'Агент', 'mop' => 'МОП', 'rop' => 'РОП'][$slug]).'»', 'description' => 'Фильтр роли на дашборде KPI и в дневной, недельной и сводной выгрузке страницы операций KPI. Можно выбрать одну роль; без выбранной настройки фильтр роли не передаётся. Область данных и право просмотра проверяются отдельно.', 'roles' => $roles, 'exclusive_group' => 'kpi.reports.'.$view.'.role'];
    }
}
$permissions['kpi.reports.site.view'] = ['group' => 'KPI', 'name' => 'Страницы показателей KPI на сайте', 'description' => 'Открывает дашборд, дневные, недельные и месячные страницы KPI и их пункты меню. Серверный просмотр показателей, область доступа и ввод собственного отчёта разрешаются отдельно.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'mop']];

foreach (['kpi.periods.lock' => ['Блокировка периода KPI', 'Блокирует день, неделю или месяц в выбранной области. Формат периода и исторические группы РОП проверяются отдельно.'], 'kpi.adjustments.manage' => ['Внесение корректировки KPI', 'Изменяет показатели сотрудника в уже заблокированном периоде с обязательной причиной и записью истории. Для РОП сохраняется доступ только к отчётам закреплённых групп.'], 'kpi.adjustments.view' => ['История корректировок KPI', 'Просмотр журнала корректировок с фильтрами периода и сотрудника. Для РОП журнал ограничен закреплёнными группами.'], 'kpi.adjustments.entities.view' => ['Сотрудники исторической корректировки РОП', 'Выбор сотрудников по историческим отчётам в закреплённой группе РОП и выбранном периоде. Не разрешает саму корректировку.']] as $key => [$name, $description]) {
    $permissions[$key] = ['group' => 'KPI', 'name' => $name, 'description' => $description, 'roles' => ['admin', 'superadmin', 'rop', 'branch_director'], 'sensitive' => in_array($key, ['kpi.periods.lock', 'kpi.adjustments.manage'], true)];
}
$permissions['kpi.adjustments.users.view'] = ['group' => 'KPI', 'name' => 'Список сотрудников для корректировок', 'description' => 'Показывает краткий список активных сотрудников для выбора и фильтрации корректировок вне режима закреплённых групп. Нужна отдельная область списка. Не открывает карточки сотрудников и не разрешает корректировки. В режиме закреплённых групп используется исторический список за период.', 'roles' => ['admin', 'superadmin', 'branch_director']];
foreach (['all' => ['Все филиалы', ['admin', 'superadmin']], 'branch' => ['Свой филиал', ['branch_director']], 'group' => ['Своя группа', []], 'own' => ['Только себя', []]] as $scope => [$name, $roles]) {
    $permissions['kpi.adjustments.users.scope.'.$scope] = ['group' => 'KPI', 'name' => 'Список корректировок: '.$name, 'description' => 'Область краткого списка сотрудников для формы и фильтров корректировок. Требует права просмотра списка. Не меняет права на запись корректировки и просмотр её истории.', 'roles' => $roles, 'exclusive_group' => 'kpi.adjustments.users.scope'];
}
$permissions['kpi.periods.scope.all'] = ['group' => 'KPI', 'name' => 'Блокировки всех филиалов', 'description' => 'Область блокировки периодов всех филиалов, включая общий период без филиала. Требуется право блокировки; закреплённые группы РОП сохраняются.', 'roles' => ['admin', 'superadmin'], 'exclusive_group' => 'kpi.periods.scope'];
$permissions['kpi.periods.scope.branch'] = ['group' => 'KPI', 'name' => 'Блокировки своего филиала', 'description' => 'Блокировка периодов своего филиала и его групп. Общий период без филиала разрешается отдельно; РОП всегда выбирает закреплённую группу.', 'roles' => ['rop', 'branch_director'], 'exclusive_group' => 'kpi.periods.scope'];
$permissions['kpi.periods.global.lock'] = ['group' => 'KPI', 'name' => 'Общий период при доступе к филиалу', 'description' => 'Позволяет блокировать общий период без филиала и группы. Требуется блокировка периодов. Сохраняет прежнюю возможность директора филиала; РОП по-прежнему работает только с закреплёнными группами.', 'roles' => ['branch_director'], 'sensitive' => true];

$permissions['kpi.adjustments.site.view'] = ['group' => 'KPI', 'name' => 'Страница корректировок KPI', 'description' => 'Открывает страницу корректировок и её пункт меню. История отображается только при праве просмотра корректировок; форма добавления — только при праве внесения корректировки. Закрытые периоды, причина и группы РОП проверяются на сервере.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director']];

foreach (['view' => ['Просмотр планов РОП', 'Открывает список и карточку месячных планов РОП. Требуются просмотр общих планов и их область доступа.', $kpiPlanManagers], 'create' => ['Создание плана РОП', 'Создаёт месячный план РОП. Требуются изменение общих планов и их область доступа.', array_values(array_diff($kpiPlanManagers, ['mop']))], 'update' => ['Изменение плана РОП', 'Изменяет существующий месячный план РОП. Проверяется доступ к исходной и новой области; требуется изменение общих планов.', array_values(array_diff($kpiPlanManagers, ['mop']))], 'copy' => ['Копирование плана РОП', 'Копирует доступный месячный план в новый период или область. Требуются просмотр плана РОП, просмотр исходного общего плана и изменение общего плана в целевой области.', array_values(array_diff($kpiPlanManagers, ['mop']))]] as $action => [$name, $description, $roles]) {
    $permissions['kpi.rop_plans.'.$action] = ['group' => 'KPI', 'name' => $name, 'description' => $description.' Закреплённые группы РОП, конфликты периодов, состав показателей и журнал изменений сохраняются.', 'roles' => $roles];
}

$permissions['kpi.rop_plans.site.view'] = ['group' => 'KPI', 'name' => 'Страница «План от РОП»', 'description' => 'Открывает страницу месячных планов РОП и её вкладку в навигации KPI. Просмотр, создание, изменение, копирование и назначение персональных планов включаются отдельными правами.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'mop']];

$permissions['kpi.rop_plans.site.apply'] = ['group' => 'KPI', 'name' => 'Назначение группе на странице плана РОП', 'description' => 'Включает кнопку назначения персональных планов группе на странице «План от РОП». Требуются просмотр персональных планов, управление планами, изменение персональных планов и массовое назначение. Сохраняет прежнее отсутствие этой кнопки у МОП.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director']];

foreach (['integrations.view' => ['Состояние интеграций KPI', 'Просмотр состояния источников данных KPI. Глобальный экран интеграций остаётся недоступным РОП.'], 'telegram.view' => ['Просмотр расписания отчётов KPI', 'Просмотр настроек расписания Telegram-отчётов. Изменение требует права операций KPI; глобальное расписание остаётся недоступным РОП.'], 'quality.view' => ['Диагностика качества данных KPI', 'Просмотр проблем качества показателей и их деталей. Для РОП сохраняются фильтрация закреплённых групп и скрытие чужих данных.'], 'alerts.view' => ['Просмотр предупреждений KPI', 'Просмотр ранних предупреждений о рисках KPI. Для РОП доступны только предупреждения закреплённых групп.'], 'alerts.update' => ['Изменение статуса предупреждения KPI', 'Подтверждение, закрытие или эскалация предупреждения. Право просмотра задаётся отдельно; для РОП сохраняется проверка закреплённой группы.'], 'acceptance.view' => ['Результаты контрольных проверок KPI', 'Просмотр результатов контрольных запусков и деталей проверки KPI. РОП видит только данные закреплённых групп.']] as $action => [$name, $description]) {
    $permissions['kpi.'.$action] = ['group' => 'KPI', 'name' => $name, 'description' => $description, 'roles' => $kpiPlanAllRoles];
}

$permissions['kpi.operations.site.view'] = ['group' => 'KPI', 'name' => 'Операционный контроль KPI на сайте', 'description' => 'Открывает страницу операционного контроля и пункт меню. Каждый блок диагностики, показатели, планы, расписание и действия требуют отдельных прав. Глобальные блоки расписания и интеграций остаются недоступными РОП.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director']];

$permissions['kpi.plans.legacy.view'] = ['group' => 'KPI', 'name' => 'Просмотр сводного плана должности', 'description' => 'Чтение прежнего сводного плана по должности без выбора сотрудника; используется в операционном экспорте KPI. Не требует доступа к персональным планам. У РОП сохраняется выбор закреплённой группы; у остальных ролей выборка, как прежде, общая по должности.', 'roles' => $kpiPlanAllRoles];
$permissions['kpi.plans.legacy.manage'] = ['group' => 'KPI', 'name' => 'Изменение сводного плана должности', 'description' => 'Изменение плана через прежний маршрут планирования по должности. Требуется также управление планами KPI. У РОП изменяется план закреплённой группы; у остальных ролей сохраняется общая выборка по должности. Персональные и месячные планы имеют отдельные права.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'mop'], 'sensitive' => true];

$permissions['motivation.site.view'] = ['group' => 'Мотивация', 'name' => 'Страница мотивации на сайте', 'description' => 'Открывает обзор мотивации. Для личных данных требуется просмотр личной мотивации; управление и планы разрешаются отдельно.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director', 'agent', 'mop']];
$permissions['motivation.site.manage'] = ['group' => 'Мотивация', 'name' => 'Страница управления мотивацией', 'description' => 'Открывает управление правилами на сайте. Чтение правил и изменение мотивации требуют отдельных прав; можно предоставить страницу только для чтения.', 'roles' => ['admin', 'superadmin', 'rop', 'branch_director']];
$profileWidgetRoles = array_values(array_diff(array_column((require __DIR__.'/roles.php')['system'], 'slug'), ['client', 'external_agent']));
$permissions['profile.motivation.view'] = ['group' => 'Профиль', 'name' => 'Мотивация в профиле', 'description' => 'Показывает вкладку личной мотивации в профиле. Данные и карточка цели доступны только с правом просмотра личной мотивации.', 'roles' => $profileWidgetRoles];
$permissions['profile.kpi.view'] = ['group' => 'Профиль', 'name' => 'KPI в профиле', 'description' => 'Показывает вкладку дневных, недельных и месячных показателей в профиле. Требуется просмотр показателей KPI; серверная область доступа сохраняется.', 'roles' => $profileWidgetRoles];
$permissions['profile.kpi.links'] = ['group' => 'Профиль', 'name' => 'Ссылки на подробный KPI из профиля', 'description' => 'Показывает переходы к полному дашборду и ежедневному KPI. Требуются вкладка KPI и доступ к соответствующим страницам.', 'roles' => array_values(array_diff($profileWidgetRoles, ['agent', 'mop']))];
$permissions['profile.start_day'] = ['group' => 'Профиль', 'name' => 'Напоминание о начале дня', 'description' => 'Включает окно начала дня и напоминание о сдаче ежедневного отчёта. Требуется чтение собственной истории отчётов. Карточка цели показывается только при наличии права просмотра личной мотивации.', 'roles' => ['agent', 'mop', 'intern']];
$motivationAllRoles = [...array_column((require __DIR__.'/roles.php')['system'], 'slug'), 'owner'];
$permissions['motivation.rules.view'] = ['group' => 'Мотивация', 'name' => 'Просмотр условий мотивации', 'description' => 'Чтение списка правил и наград с фильтрами периода, активности и личной или корпоративной программы. Изменение условий требует управления мотивацией.', 'roles' => $motivationAllRoles];
$permissions['motivation.achievements.view'] = ['group' => 'Мотивация', 'name' => 'Просмотр списка достижений', 'description' => 'Чтение достижений и состояния выдачи наград. Состав сотрудников определяется областью доступа; достижения компании разрешаются отдельно. Личный обзор мотивации имеет отдельное право.', 'roles' => $motivationAllRoles];
$permissions['motivation.achievements.company'] = ['group' => 'Мотивация', 'name' => 'Достижения компании', 'description' => 'Добавляет корпоративные достижения в доступный список. Требуется просмотр списка достижений; не разрешает изменение наград.', 'roles' => $motivationAllRoles];
foreach (['all' => ['Достижения всех сотрудников', 'Просмотр достижений сотрудников всех филиалов.', ['admin', 'superadmin', 'owner']], 'branch' => ['Достижения своего филиала', 'Просмотр достижений сотрудников своего филиала. Без назначенного филиала сохраняется доступ только к своим достижениям.', ['rop', 'branch_director']], 'group' => ['Достижения своей группы', 'Просмотр достижений сотрудников своей группы. Без назначенной группы сохраняется доступ только к своим достижениям.', ['mop']], 'own' => ['Только свои достижения', 'Просмотр только собственных достижений.', array_values(array_diff($motivationAllRoles, ['admin', 'superadmin', 'owner', 'rop', 'branch_director', 'mop']))]] as $scope => [$name, $description, $roles]) {
    $permissions['motivation.achievements.scope.'.$scope] = ['group' => 'Мотивация', 'name' => $name, 'description' => $description.' Требуется просмотр списка достижений. Ограничение доступа РОП к модулю сохраняется.', 'roles' => $roles, 'exclusive_group' => 'motivation.achievements.scope'];
}

$reminderRoles = [...array_column((require __DIR__.'/roles.php')['system'], 'slug'), 'owner'];
foreach (['view' => ['Просмотр своих напоминаний', 'Чтение времени, каналов и состояния личного напоминания о ежедневном отчёте.'], 'update' => ['Изменение своих напоминаний', 'Изменение времени, часового пояса, каналов и включения личного напоминания. Разрешение повторной правки отчёта задаётся отдельно.'], 'resubmission' => ['Личная настройка повторной правки отчёта', 'Разрешает менять личную настройку повторной правки отправленного отчёта. Требуется изменение своих напоминаний. Права редактирования отчёта, дедлайн и блокировки сохраняются.']] as $action => [$name, $description]) {
    $permissions['daily_reports.reminders.'.$action] = ['group' => 'Ежедневные отчёты', 'name' => $name, 'description' => $description, 'roles' => $reminderRoles, 'sensitive' => $action === 'resubmission'];
}
$permissions['daily_reports.reminders.site'] = ['group' => 'Ежедневные отчёты', 'name' => 'Настройки напоминаний в профиле', 'description' => 'Показывает карточку личного напоминания в профиле. Требуется просмотр своих напоминаний; изменение включается отдельным правом.', 'roles' => ['agent', 'mop']];

foreach (['view' => ['Просмотр настроек отслеживания', 'Чтение режима, расписания, интервалов и срока хранения координат сотрудника.'], 'update' => ['Изменение настроек отслеживания', 'Изменение режима, расписания и параметров отслеживания сотрудника с обязательной причиной и записью в аудит. Сам сотрудник должен иметь право передачи местоположения.']] as $action => [$name, $description]) {
    $permissions['locations.settings.'.$action] = ['group' => 'Местоположение', 'name' => $name, 'description' => $description.' Требуется область настройки отслеживания.', 'roles' => ['admin', 'superadmin', 'branch_director'], 'sensitive' => $action === 'update'];
}
$permissions['locations.settings.scope.all'] = ['group' => 'Местоположение', 'name' => 'Настройка отслеживания всех филиалов', 'description' => 'Доступ к настройкам отслеживания сотрудников всех филиалов. Просмотр и изменение разрешаются отдельно.', 'roles' => ['admin', 'superadmin'], 'exclusive_group' => 'locations.settings.scope'];
$permissions['locations.settings.scope.branch'] = ['group' => 'Местоположение', 'name' => 'Настройка отслеживания своего филиала', 'description' => 'Доступ к настройкам сотрудников своего назначенного филиала, которым разрешена передача местоположения. Просмотр и изменение разрешаются отдельно.', 'roles' => ['branch_director'], 'exclusive_group' => 'locations.settings.scope'];

foreach (['all' => ['Карта всех филиалов', 'Агенты, МОП и сотрудники с сохранённой текущей геопозицией во всех филиалах.', ['admin', 'superadmin']], 'branch' => ['Карта своего филиала', 'Агенты и МОП своего филиала. Без назначенного филиала доступна только собственная позиция.', ['rop', 'branch_director']], 'group' => ['Карта своей группы', 'Своя позиция и позиции агентов своей группы; история чужих позиций ограничивается этой группой.', ['mop']], 'own' => ['Только своё местоположение', 'Только собственная позиция и история координат.', ['agent']]] as $scope => [$name, $description, $roles]) {
    $permissions['locations.scope.'.$scope] = ['group' => 'Местоположение', 'name' => $name, 'description' => $description.' Требуется просмотр местоположения. РОП дополнительно ограничен закреплёнными группами; для истории используется группа записи.', 'roles' => $roles, 'exclusive_group' => 'locations.scope'];
}

$permissions['properties.deal.assign_users'] = ['group' => 'Недвижимость', 'name' => 'Назначение сотрудников сделки по объекту', 'description' => 'Разрешает указать получателя депозита, продавца и соисполнителей в доступной сделке по объекту. Право управления сделкой обязательно. Сохранение прежнего получателя депозита или продавца не требует нового назначения. Для передачи списка соисполнителей право обязательно; ограничения закреплённых групп РОП сохраняются.', 'roles' => ['admin', 'superadmin', 'agent', 'intern', 'mop', 'rop', 'branch_director', 'manager', 'operator']];
$permissions['properties.deal.colleague'] = ['group' => 'Недвижимость', 'name' => 'Сделка по объекту коллеги', 'description' => 'Разрешает оформить депозит или закрытие сделки по чужому объекту без права редактирования объявления. Для продажи продавцом может быть только сам сотрудник. Требуется управление сделкой; назначение участников регулируется отдельно. Границы групп РОП сохраняются.', 'roles' => ['agent']];

$permissions['properties.edit.group'] = ['group' => 'Недвижимость', 'name' => 'Редактирование объектов своей группы', 'description' => 'Расширяет редактирование своих объектов до объектов своей группы. Требуется право редактирования объявлений. Используется группа объекта, а при её отсутствии — группа агента или автора. Без назначенной группы расширение не действует. Границы закреплённых групп РОП сохраняются.', 'roles' => ['mop']];
$permissions['properties.edit.branch'] = ['group' => 'Недвижимость', 'name' => 'Редактирование объектов своего филиала', 'description' => 'Расширяет редактирование своих объектов до объектов своего филиала. Требуется право редактирования объявлений. Используется филиал объекта, а при его отсутствии — филиал агента или автора. Без назначенного филиала расширение не действует. Границы закреплённых групп РОП сохраняются.', 'roles' => ['rop', 'branch_director']];

$permissions['properties.co_owner.manage'] = ['group' => 'Недвижимость', 'name' => 'Назначение и снятие совладельца объекта', 'description' => 'Разрешает изменить или убрать совладельца объекта, доступного для редактирования. Право редактирования обязательно. Новый совладелец должен быть активным сотрудником своего филиала и не совпадать с автором или ответственным агентом. Назначение в другой филиал регулируется отдельно.', 'roles_config' => 'property-moderation.creator_roles'];
$permissions['properties.transfer'] = ['group' => 'Недвижимость', 'name' => 'Передача объекта другому ответственному', 'description' => 'Разрешает сменить ответственного агента, в том числе вместе с совладельцем, у объекта в доступной области модерации. Право модерации обязательно. Требуются причина и актуальная версия объекта; история сохраняется. Сотрудники другого филиала доступны по отдельному праву.', 'roles_config' => 'property-moderation.moderator_roles'];
$permissions['properties.ownership.assign_across_branches'] = ['group' => 'Недвижимость', 'name' => 'Назначение владельцев объекта из другого филиала', 'description' => 'Разрешает выбрать активного ответственного агента или совладельца из другого филиала. Не открывает чужие объекты и не разрешает передачу само по себе: нужны отдельные права на действие и доступ к объекту. Ограничения закреплённых групп РОП сохраняются.', 'roles_config' => 'property-moderation.global_moderator_roles', 'sensitive' => true];

$permissions['properties.promotions.request'] = ['group' => 'Недвижимость', 'name' => 'Заявки на продвижение объявлений', 'description' => 'Подача и отзыв ещё не одобренных заявок на VIP или срочное продвижение объектов, доступных для редактирования. Требуется право редактирования. Если также доступно управление продвижением, заявка опубликованного объекта включается сразу; иначе требуется одобрение.', 'roles_config' => 'property-moderation.creator_roles'];
$permissions['properties.promotions.manage'] = ['group' => 'Недвижимость', 'name' => 'Управление продвижением объявлений', 'description' => 'Одобрение и отклонение заявок, отмена активного продвижения в доступной области модерации. Требуется право модерации. Для прямого выбора типа и срока продвижения дополнительно нужны право заявок и редактирование объекта. Продвижение включается только у опубликованного объекта; сроки и журнал сохраняются.', 'roles_config' => 'property-moderation.moderator_roles'];

$permissions['properties.history.view'] = ['group' => 'Недвижимость', 'name' => 'История изменений объекта', 'description' => 'Просмотр журнала изменений объектов, доступных для редактирования. При наличии права просмотра закрытых объектов также доступна история закрытых стадий из отчёта контроля объектов. История опубликованных объектов без права редактирования выдаётся отдельным разрешением. Не разрешает менять записи журнала; границы закреплённых групп сохраняются.', 'roles' => ['agent', 'mop', 'rop', 'branch_director', 'admin', 'superadmin', 'security']];
$permissions['properties.history.published'] = ['group' => 'Недвижимость', 'name' => 'История опубликованных объектов без редактирования', 'description' => 'Дополнительно открывает историю опубликованных объектов при наличии права «История изменений объекта». Не открывает черновики, снятые с публикации или заблокированные модерацией объявления. Доступ к истории закрытых объектов требует отдельного права просмотра закрытых объектов. Границы закреплённых групп сохраняются.', 'roles' => []];
$permissions['properties.listing_date.refresh'] = ['group' => 'Недвижимость', 'name' => 'Обновление даты объявления', 'description' => 'Обновление даты размещения доступного для редактирования опубликованного объявления. Требуется право редактирования; исходная дата создания сохраняется. Проверки статуса и срок ожидания между обновлениями остаются обязательными, действие записывается в журнал.', 'roles_config' => 'property-moderation.creator_roles'];

$permissions['properties.closed.view'] = ['group' => 'Недвижимость', 'name' => 'Просмотр закрытых объектов', 'description' => 'Открытие карточек объектов на стадиях залога, продажи, продажи владельцем, аренды и удаления, используемых отчётом контроля объектов. Не открывает черновики или ожидающие модерации объявления и не разрешает редактирование. Доступ к отчёту и истории выдаётся отдельно. Закреплённые группы РОП остаются обязательной границей.', 'roles' => ['security']];

foreach ([
    'all' => ['Все объекты в списках', 'Списки, поиск и карта объектов без ограничения владельцем или группой, включая непубличные стадии. Открытие закрытой карточки, история и изменение объекта требуют отдельных прав. Границы закреплённых групп РОП сохраняются.', array_values(array_diff([...array_column((require __DIR__.'/roles.php')['system'], 'slug'), 'owner'], ['client', 'agent', 'intern', 'mop']))],
    'public' => ['Только публичные объекты в списках', 'В списках, поиске и на карте доступны только публичные активные объявления, как для посетителя сайта. Другие права не расширяют эту область списка.', ['client']],
    'own' => ['Свои объекты в списках', 'Списки, поиск и карта ограничены объектами, где сотрудник является автором или совладельцем. Назначение только ответственным агентом не включает объект в эту область. Удалённые записи появляются только при явном фильтре статуса.', ['agent', 'intern']],
    'group' => ['Объекты своей группы в списках', 'Списки, поиск и карта ограничены группой сотрудника, с сохранением прежних правил определения группы объекта. Без назначенной группы список пуст. Удалённые записи появляются только при явном фильтре статуса.', ['mop']],
] as $scope => [$name, $description, $roles]) {
    $permissions['properties.list.scope.'.$scope] = ['group' => 'Недвижимость', 'name' => $name, 'description' => $description, 'roles' => $roles, 'exclusive_group' => 'properties.list.scope'];
}
$permissions['properties.list.closed_only'] = ['group' => 'Недвижимость', 'name' => 'Режим закрытых объектов в разделе «Мои объекты»', 'description' => 'Ограничивает раздел «Мои объекты» закрытыми стадиями отчёта контроля и включает сводки по статусам, валютам и сотрудникам. Дополнительно применяется выбранная область списка и границы групп РОП. На общий список и карту этот режим не влияет. Открытие карточек требует отдельного права.', 'roles' => ['security']];

foreach (['own' => 'Мои объекты', 'all' => 'Все объекты'] as $kind => $title) {
    $permissions['properties.site.'.$kind] = ['group' => 'Недвижимость', 'name' => 'Страница «'.$title.'»', 'description' => 'Разрешает открыть страницу «'.$title.'» на сайте. Для загрузки данных нужны право получения внутренних списков и выбранная область объектов. Наличие страницы не расширяет область данных и не разрешает изменения.', 'roles' => ['admin', 'superadmin', 'marketing', 'hr', 'agent', 'mop', 'rop', 'branch_director', 'manager', 'operator', 'reels_manager', 'intern']];
    $permissions['properties.menu.'.$kind] = ['group' => 'Недвижимость', 'name' => 'Ссылка «'.$title.'» в меню', 'description' => 'Показывает ссылку на страницу «'.$title.'» в меню профиля. Требуются доступ к странице, получение внутренних списков и область объектов.', 'roles' => $kind === 'all' ? ['admin', 'superadmin', 'marketing', 'mop', 'rop', 'branch_director'] : ['admin', 'superadmin', 'marketing', 'agent', 'mop', 'rop', 'branch_director', 'manager', 'operator', 'reels_manager', 'intern']];
}

$permissions['properties.filters.own_author'] = ['group' => 'Недвижимость', 'name' => 'Личный фильтр автора на странице «Все объекты»', 'description' => 'На странице «Все объекты» автоматически ограничивает выборку объектами, где текущий сотрудник указан автором, независимо от выбранного фильтра автора. Сохраняет прежний режим стажёра. Дополнительно действует серверная область списков; фильтр не выдаёт доступ к странице или чужим объектам.', 'roles' => ['intern']];

$permissions['properties.filters.own_branch'] = ['group' => 'Недвижимость', 'name' => 'Фильтр своего филиала на странице «Все объекты»', 'description' => 'На странице «Все объекты» автоматически ограничивает запросы, счётчики и показанные карточки филиалом сотрудника. Если филиал не назначен, дополнительный фильтр не применяется. Серверная область списка и обязательные группы РОП действуют независимо и не расширяются этим фильтром.', 'roles' => ['rop', 'branch_director']];
$permissions['properties.filters.own_group'] = ['group' => 'Недвижимость', 'name' => 'Фильтр своей группы на странице «Все объекты»', 'description' => 'На странице «Все объекты» автоматически ограничивает запросы, счётчики и показанные карточки группой сотрудника. Если группа не назначена, дополнительный фильтр не применяется. Серверная область списка и обязательные группы РОП действуют независимо и не расширяются этим фильтром.', 'roles' => ['mop']];

$permissions['properties.list.internal'] = ['group' => 'Недвижимость', 'name' => 'Получение внутренних списков объектов и отчёта', 'description' => 'Разрешает получать данные для внутренних списков «Мои объекты», «Все объекты» и отчёта по объектам. Нужна одна из областей списка; открытие страниц и финансовые колонки настраиваются отдельно. Не управляет публичным поиском и картой. По умолчанию сохраняет прежний запрет для клиента и внешнего агента.', 'roles' => [...array_values(array_diff(array_column((require __DIR__.'/roles.php')['system'], 'slug'), ['client', 'external_agent'])), 'owner']];

$permissions['properties.write.own_group'] = ['group' => 'Недвижимость', 'name' => 'Сохранение объектов в своей группе', 'description' => 'При создании и обычном редактировании объекта закрепляет группу сотрудника. Без назначенной группы сохранение запрещено; при создании нельзя передать чужую группу. Сохраняет прежнее правило МОП. Не выдаёт права создания или редактирования и не заменяет проверки клиентов, сотрудников, обязательных групп РОП и отдельного переноса объекта.', 'roles' => ['mop']];

$permissions['bookings.property.site.create'] = ['group' => 'Показы и бронирования', 'name' => 'Форма создания показа в карточке объекта', 'description' => 'Показывает кнопку и форму создания показа в карточке объекта на сайте. Дополнительно требуется право создания показов; проверки клиента, агента, времени и групп сохраняются.', 'roles' => ['admin', 'superadmin', 'marketing', 'agent', 'mop']];
$permissions['properties.internal_fields.site'] = ['group' => 'Недвижимость', 'name' => 'Ключи и договор в карточке объекта', 'description' => 'Показывает на сайте поля «У кого ключи» и «Тип договора с продавцом» в доступной карточке объекта. Управляет отображением этих полей, а не их наличием в других ответах или формах редактирования.', 'roles' => ['admin', 'superadmin', 'marketing', 'security']];
$permissions['properties.media.download.site'] = ['group' => 'Недвижимость', 'name' => 'Кнопки скачивания фото и рилсов объекта', 'description' => 'Показывает кнопки скачивания фотографий и рилсов в галерее доступной карточки на сайте. Публичные файлы остаются доступными по ссылкам независимо от этих кнопок.', 'roles' => ['admin', 'superadmin', 'marketing', 'hr', 'accountant', 'security', 'rop', 'mop', 'branch_director', 'manager', 'operator', 'reels_manager', 'intern', 'agent', 'external_agent']];
$permissions['properties.matching.view'] = ['group' => 'Недвижимость', 'name' => 'Подбор клиентов к объекту', 'description' => 'Получение подходящих клиентов и открытых потребностей для объекта. Использует доступную область клиентов и обязательные группы РОП; не расширяет доступ к клиентам. Дополнительный фильтр только своих клиентов и показ блока на сайте настраиваются отдельно.', 'roles' => [...array_values(array_diff(array_column((require __DIR__.'/roles.php')['system'], 'slug'), ['client', 'external_agent', 'accountant'])), 'owner'], 'sensitive' => true];
$permissions['properties.matching.own_clients'] = ['group' => 'Недвижимость', 'name' => 'Только свои клиенты в подборе к объекту', 'description' => 'Дополнительно ограничивает подбор клиентами, где сотрудник является автором или ответственным агентом, даже если общая область клиентов шире. Сохраняет прежнее ограничение агента. Требуется право подбора клиентов.', 'roles' => ['agent']];
$permissions['properties.matching.site.all'] = ['group' => 'Недвижимость', 'name' => 'Блок подбора клиентов во всех доступных карточках', 'description' => 'Показывает блок «Подходящие клиенты» в карточке объекта на сайте. Требуется право подбора; общая область клиентов и фильтр своих клиентов сохраняются. Не требует показа контактов владельца.', 'roles' => ['manager', 'admin', 'superadmin', 'marketing', 'rop', 'branch_director']];
$permissions['properties.matching.site.own'] = ['group' => 'Недвижимость', 'name' => 'Блок подбора клиентов в своих карточках', 'description' => 'Показывает блок «Подходящие клиенты», когда сотрудник — автор или назначенный агент объекта. Соавторство само по себе не даёт этот показ. Требуется право подбора; не расширяет область клиентов и не требует показа контактов владельца.', 'roles' => ['agent', 'mop']];

$permissions['properties.contacts.view'] = ['group' => 'Недвижимость', 'name' => 'Получение контактов владельца и покупателя в карточке', 'description' => 'В ответе карточки доступного объекта возвращает имя, телефон и привязку CRM-клиента владельца и покупателя. Требует также права на внутренний список объектов. Клиентам и внешним агентам не выдаётся. Показ блока на сайте требует отдельного права. Не открывает сам объект, историю изменений или поиск по владельцу; не управляет отдельными клиентскими API и данными редактирования.', 'roles' => [...array_values(array_diff(array_column((require __DIR__.'/roles.php')['system'], 'slug'), ['client', 'external_agent'])), 'owner'], 'sensitive' => true];
$permissions['properties.contacts.site.all'] = ['group' => 'Недвижимость', 'name' => 'Блок контактов во всех доступных карточках', 'description' => 'Показывает блок контактов и CRM-данных владельца и покупателя в доступной карточке объекта на сайте. Требуется право получения контактов. Не расширяет доступ к объектам, клиентам или истории изменений.', 'roles' => ['manager', 'admin', 'superadmin', 'marketing', 'rop', 'branch_director', 'security'], 'sensitive' => true];
$permissions['properties.contacts.site.own'] = ['group' => 'Недвижимость', 'name' => 'Блок контактов в своих карточках', 'description' => 'Показывает блок контактов владельца и покупателя на сайте, когда сотрудник — автор или назначенный агент объекта. Соавторство само по себе не даёт этот показ. Требуется право получения контактов; доступ к самому объекту проверяется отдельно.', 'roles' => ['agent', 'mop'], 'sensitive' => true];

$permissions['properties.search.owner'] = ['group' => 'Недвижимость', 'name' => 'Поиск объектов по имени и телефону владельца', 'description' => 'Позволяет находить объекты через текстовый поиск по имени и телефону владельца. Без этого права поиск использует только публичные поля объявления. Требуются право внутреннего списка и его область; право не расширяет область, не открывает закрытые публикации и не добавляет контакты в ответ. Клиентам и внешним агентам по умолчанию не выдаётся.', 'roles' => [...array_values(array_diff(array_column((require __DIR__.'/roles.php')['system'], 'slug'), ['client', 'external_agent'])), 'owner'], 'sensitive' => true];

$permissions['properties.reports.site'] = ['group' => 'Недвижимость', 'name' => 'Страница отчёта по объектам', 'description' => 'Открывает отчёт по объектам и экспорт его доступных строк на сайте. Требуются доступ к внутренним спискам и область объектов; фильтры и ограничения групп сохраняются. Дополнительные финансовые колонки выдаются отдельно.', 'roles' => ['admin', 'superadmin', 'branch_director', 'rop', 'mop', 'security', 'accountant']];
$permissions['properties.reports.own_branch'] = ['group' => 'Недвижимость', 'name' => 'Фильтр своего филиала в отчёте по объектам', 'description' => 'В отчёте по объектам фиксирует филиал сотрудника для таблицы, фильтров, адресной строки и CSV. Если филиал не назначен, дополнительный фильтр не применяется. Не выдаёт доступ к странице и не расширяет серверную область объектов или обязательные группы РОП. Не управляет страницей «Все объекты».', 'roles' => ['rop', 'branch_director']];
$permissions['properties.reports.own_group'] = ['group' => 'Недвижимость', 'name' => 'Фильтр своей группы в отчёте по объектам', 'description' => 'В отчёте по объектам фиксирует группу сотрудника для таблицы, фильтров, адресной строки и CSV. Если группа не назначена, дополнительный фильтр не применяется. Не выдаёт доступ к странице и не расширяет серверную область объектов или обязательные группы РОП. Не управляет страницей «Все объекты».', 'roles' => ['mop']];
$permissions['properties.reports.economics'] = ['group' => 'Недвижимость', 'name' => 'Финансовые колонки и сотрудники отчёта по объектам', 'description' => 'Показывает дополнительные финансовые колонки в таблице и CSV отчёта. Добавляет в ответ списка сведения о продавце и текущих РОП/МОП с выплатами участников сделки. Не расширяет область объектов и не выдаёт доступ к странице. Не управляет обычными полями сделки в других карточках и API.', 'roles' => ['superadmin', 'accountant'], 'sensitive' => true];

$permissions['liquidity.scope.all'] = ['group' => 'Ликвидность', 'name' => 'Ликвидность объектов всех филиалов', 'description' => 'Область оценок, списков, истории, отчёта, бизнес-приоритета, продвижения и пересчёта: все объекты. Действия выдаются отдельно. Для РОП сохраняются обязательные закреплённые группы.', 'roles' => ['admin', 'superadmin', 'marketing', 'reels_manager', 'rop'], 'exclusive_group' => 'liquidity.scope', 'sensitive' => true];
$permissions['liquidity.scope.own'] = ['group' => 'Ликвидность', 'name' => 'Ликвидность своих объектов', 'description' => 'Доступны объекты, где сотрудник — автор, ответственный агент или соучастник. Просмотр и изменение требуют отдельных прав. Обязательные группы РОП сохраняются.', 'roles' => ['agent', 'intern'], 'exclusive_group' => 'liquidity.scope'];
$permissions['liquidity.scope.group'] = ['group' => 'Ликвидность', 'name' => 'Ликвидность объектов своей группы', 'description' => 'Доступны объекты назначенной сотруднику группы. Без группы список пуст. Действия выдаются отдельно; обязательные группы РОП сохраняются.', 'roles' => ['mop'], 'exclusive_group' => 'liquidity.scope'];
$permissions['liquidity.scope.branch'] = ['group' => 'Ликвидность', 'name' => 'Ликвидность объектов своего филиала', 'description' => 'Доступны объекты своего филиала, а также объекты, автор или ответственный агент которых относится к этому филиалу. Без филиала список пуст. Действия выдаются отдельно; обязательные группы РОП сохраняются.', 'roles' => ['branch_director'], 'exclusive_group' => 'liquidity.scope'];

$permissions['liquidity.site.view'] = ['group' => 'Ликвидность', 'name' => 'Раздел ликвидности на сайте', 'description' => 'Открывает страницу и пункт меню ликвидности. Нужны право просмотра оценок и одна из областей объектов. Публичная ценовая метка не зависит от этого права.', 'roles' => ['admin', 'superadmin', 'agent', 'intern', 'mop', 'rop', 'branch_director', 'marketing', 'reels_manager']];
$permissions['liquidity.site.social'] = ['group' => 'Ликвидность', 'name' => 'Режим очереди продвижения на сайте', 'description' => 'На странице ликвидности включает режим «Что продвигать» вместо портфеля объектов. Дополнительно нужно право просмотра очереди. Кнопка продвижения требует отдельного права изменения продвижения.', 'roles' => ['marketing', 'reels_manager']];
$permissions['liquidity.site.report'] = ['group' => 'Ликвидность', 'name' => 'Сводка ликвидности на сайте', 'description' => 'Показывает сводные показатели и разбивку по агентам и районам на странице ликвидности. Использует доступную область объектов; само по себе не выдаёт доступ к странице или серверному отчёту.', 'roles' => ['admin', 'superadmin', 'mop', 'rop', 'branch_director']];

$permissions['external_agents.view'] = ['group' => 'Внешние агенты', 'name' => 'Просмотр внешних агентов', 'description' => 'Просмотр и поиск внешних агентов по имени, телефону и email. Нужны назначенный филиал и область списка. Создание учётной записи выдаётся отдельно.', 'roles' => ['agent', 'mop']];
$permissions['external_agents.create'] = ['group' => 'Внешние агенты', 'name' => 'Создание внешнего агента', 'description' => 'Создаёт активную учётную запись внешнего агента с SMS или паролем в текущем филиале и группе сотрудника. Филиал обязателен. Проверки телефона и защита назначения дополнительных прав сохраняются.', 'roles' => ['agent', 'mop']];
$permissions['external_agents.require_group'] = ['group' => 'Внешние агенты', 'name' => 'Обязательная группа для работы с внешними агентами', 'description' => 'Запрещает просмотр и создание внешних агентов, если сотруднику не назначена группа. Сохраняет прежнее правило МОП. Само по себе не выдаёт доступ к действиям.', 'roles' => ['mop']];
$permissions['external_agents.scope.branch'] = ['group' => 'Внешние агенты', 'name' => 'Внешние агенты своего филиала', 'description' => 'Ограничивает список внешних агентов текущим филиалом сотрудника. Требует права просмотра. Не меняет филиал создаваемых учётных записей; обязательные группы РОП сохраняются.', 'roles' => ['agent'], 'exclusive_group' => 'external_agents.scope'];
$permissions['external_agents.scope.group'] = ['group' => 'Внешние агенты', 'name' => 'Внешние агенты своей группы', 'description' => 'Ограничивает список внешних агентов текущей группой сотрудника. Без группы список пуст, а при включённом требовании группы доступ запрещён. Требует права просмотра; обязательные группы РОП сохраняются.', 'roles' => ['mop'], 'exclusive_group' => 'external_agents.scope'];
$permissions['external_agents.scope.all'] = ['group' => 'Внешние агенты', 'name' => 'Внешние агенты всех филиалов', 'description' => 'Показывает внешних агентов всех филиалов. Требует права просмотра и назначенного филиала сотрудника. Не меняет место создания новых учётных записей; обязательные группы РОП сохраняются.', 'roles' => [], 'exclusive_group' => 'external_agents.scope', 'sensitive' => true];

$permissions['external_requests.view'] = ['group' => 'Заявки внешних агентов', 'name' => 'Просмотр внутренней очереди внешних заявок', 'description' => 'Просмотр списка, карточки, статистики и рейтинга внешних заявок, включая внутренние комментарии. Нужна отдельная область заявок. Изменение и конвертация выдаются отдельно. Для РОП сохраняется запрет этого раздела.', 'roles' => [...array_values(array_diff(array_column((require __DIR__.'/roles.php')['system'], 'slug'), ['client', 'external_agent', 'rop'])), 'owner']];
$permissions['external_requests.assign'] = ['group' => 'Заявки внешних агентов', 'name' => 'Назначение ответственного по внешней заявке', 'description' => 'Назначает или снимает ответственного в доступной заявке. Сохраняются проверки права сотрудника быть ответственным и зоны заявки; принятие только на себя и назначение вне зоны настраиваются отдельно.', 'roles' => ['admin', 'superadmin', 'branch_director', 'mop', 'agent', 'manager', 'operator']];
$permissions['external_requests.status'] = ['group' => 'Заявки внешних агентов', 'name' => 'Изменение статуса внешней заявки', 'description' => 'Меняет статус и комментарий доступной внешней заявки. Закрытие, запрос уточнений и допустимые статусы проверяются отдельно; конвертация не выдаётся этим правом.', 'roles' => ['admin', 'superadmin', 'branch_director', 'mop', 'agent', 'manager', 'operator']];
$permissions['external_requests.convert'] = ['group' => 'Заявки внешних агентов', 'name' => 'Конвертация внешней заявки в объект', 'description' => 'Получает заполнение формы и разрешает конвертацию доступной заявки. Для создания объекта дополнительно нужно право создания объявлений. Проверки обязательных полей, дублей и закрытых заявок сохраняются. Общее редактирование объектов не выдаётся этим правом.', 'roles' => ['admin', 'superadmin', 'branch_director', 'mop', 'agent', 'manager', 'operator']];
$permissions['external_requests.scope.all'] = ['group' => 'Заявки внешних агентов', 'name' => 'Внешние заявки всех филиалов', 'description' => 'Все внешние заявки. Права действий выдаются отдельно. Не снимает запрет раздела для РОП.', 'roles' => ['admin', 'superadmin'], 'exclusive_group' => 'external_requests.scope'];
$permissions['external_requests.scope.group'] = ['group' => 'Заявки внешних агентов', 'name' => 'Внешние заявки своей группы', 'description' => 'Заявки текущей группы сотрудника; без группы список пуст. Не выдаёт права действий.', 'roles' => ['mop'], 'exclusive_group' => 'external_requests.scope'];
$permissions['external_requests.scope.branch'] = ['group' => 'Заявки внешних агентов', 'name' => 'Внешние заявки своего филиала', 'description' => 'Заявки текущего филиала сотрудника; без филиала список пуст. Не выдаёт права действий.', 'roles' => ['branch_director'], 'exclusive_group' => 'external_requests.scope'];
$permissions['external_requests.scope.assigned_or_org'] = ['group' => 'Заявки внешних агентов', 'name' => 'Назначенные и организационные внешние заявки', 'description' => 'Заявки, назначенные сотруднику, либо относящиеся к его группе или филиалу. Сохраняет прежнюю область агента, менеджера и оператора. Не выдаёт права действий.', 'roles' => ['agent', 'manager', 'operator'], 'exclusive_group' => 'external_requests.scope'];

$permissions['external_requests.assign.self'] = ['group' => 'Заявки внешних агентов', 'name' => 'Принимать внешнюю заявку только на себя', 'description' => 'Ограничивает назначение ответственным самим сотрудником и запрещает снятие ответственного. Сохраняет прежнее правило агента и МОП. Нужно право назначения; проверки права сотрудника быть ответственным и зоны заявки сохраняются.', 'roles' => ['agent', 'mop']];
$permissions['external_requests.assign.across_zones'] = ['group' => 'Заявки внешних агентов', 'name' => 'Назначать ответственного вне зоны заявки', 'description' => 'Разрешает выбирать сотрудника вне группы или филиала доступной заявки. Не расширяет область самих заявок и не отменяет ограничение «только на себя» или право сотрудника быть ответственным.', 'roles' => ['admin', 'superadmin'], 'sensitive' => true];

$permissions['external_requests.receive'] = ['group' => 'Заявки внешних агентов', 'name' => 'Быть ответственным за внешнюю заявку', 'description' => 'Разрешает назначать сотрудника ответственным за внешние заявки. Не выдаёт просмотр заявок, область доступа или право назначения. Сохраняет прежний список допустимых ролей ответственного.', 'roles' => ['agent', 'manager', 'operator', 'mop', 'rop', 'branch_director']];

$permissions['external_requests.notifications.all'] = ['group' => 'Заявки внешних агентов', 'name' => 'Уведомления о новых заявках всех филиалов', 'description' => 'Включает уведомления о новых внешних заявках независимо от филиала и группы. Только для активных сотрудников; сохраняется общий лимит 50 получателей. Просмотр и обработка заявки выдаются отдельно. Не управляет персональными уведомлениями назначенному сотруднику или автору заявки.', 'roles' => ['admin', 'superadmin']];
$permissions['external_requests.notifications.branch'] = ['group' => 'Заявки внешних агентов', 'name' => 'Уведомления о новых заявках своего филиала', 'description' => 'Включает уведомления о новых внешних заявках филиала сотрудника; без филиала уведомления не поступают. Дополняется уведомлениями своей группы, если выданы оба права. Не даёт просмотр или обработку заявки; сохраняет прежние уведомления РОП и других сотрудников филиала.', 'roles' => ['rop', 'branch_director', 'agent', 'manager', 'operator']];
$permissions['external_requests.notifications.group'] = ['group' => 'Заявки внешних агентов', 'name' => 'Уведомления о новых заявках своей группы', 'description' => 'Включает уведомления о новых внешних заявках группы сотрудника; без группы уведомления не поступают. Дополняется уведомлениями филиала, если выданы оба права. Не даёт просмотр или обработку заявки. Отдельные уведомления назначенному сотруднику сохраняются.', 'roles' => ['mop', 'agent', 'manager', 'operator']];

$permissions['external_requests.own.view'] = ['group' => 'Кабинет внешних заявок', 'name' => 'Просмотр своих внешних заявок', 'description' => 'Показывает список, статистику, карточку и фотографии только заявок, созданных сотрудником от своего имени. Внутренняя очередь, служебные комментарии и действия требуют отдельных прав. Сохраняет прежний кабинет внешнего агента.', 'roles' => ['external_agent']];
$permissions['external_requests.own.create'] = ['group' => 'Кабинет внешних заявок', 'name' => 'Создание своей внешней заявки', 'description' => 'Создаёт черновик от имени сотрудника в его текущем филиале и группе. Для создания сразу отправленной заявки дополнительно нужно право отправки. Не позволяет задавать другого автора или чужую организацию.', 'roles' => ['external_agent']];
$permissions['external_requests.own.edit'] = ['group' => 'Кабинет внешних заявок', 'name' => 'Редактирование своей внешней заявки', 'description' => 'Меняет поля своей заявки в разрешённых статусах. Исправление заявки, возвращённой на уточнение, автоматически отправляет её повторно и дополнительно требует права отправки. Ограничения закрытых и конвертированных заявок сохраняются.', 'roles' => ['external_agent']];
$permissions['external_requests.own.submit'] = ['group' => 'Кабинет внешних заявок', 'name' => 'Отправка своей внешней заявки', 'description' => 'Отправляет свой заполненный черновик или позволяет повторную отправку после уточнений. Создание и изменение полей выдаются отдельно. Обязательные поля и проверка дублей сохраняются.', 'roles' => ['external_agent']];
$permissions['external_requests.own.photos'] = ['group' => 'Кабинет внешних заявок', 'name' => 'Изменение фотографий своей внешней заявки', 'description' => 'Загружает и удаляет фотографии только своей заявки в разрешённых статусах. Проверки формата, размера файла и принадлежности фотографии сохраняются. Для просмотра фотографий нужно право просмотра своих заявок.', 'roles' => ['external_agent']];

$propertyReportRoles = [...array_values(array_diff(array_column((require __DIR__.'/roles.php')['system'], 'slug'), ['client', 'external_agent', 'accountant', 'marketing'])), 'owner'];
$permissions['property_reports.view'] = ['group' => 'Общие отчёты по недвижимости', 'name' => 'Чтение общих и агентских отчётов', 'description' => 'Разрешает API сводок по объектам, показателям агентов, договорам, клиентам, показам, заработку, отсутствующим контактам и сравнению месяцев. Нужна отдельная область данных. Страницы сайта и кадровый справочник настраиваются отдельно. Сохраняет прежний доступ внутренних ролей, кроме маркетинга и бухгалтерии.', 'roles' => $propertyReportRoles];
$permissions['property_reports.cancelled_deposits.view'] = ['group' => 'Общие отчёты по недвижимости', 'name' => 'Отменённые залоги', 'description' => 'История отмен залогов, суммы и сводка по РОПам. Требуется область отчётов; не открывает другие общие отчёты.', 'roles' => ['security', 'accountant', 'admin', 'superadmin', 'branch_director', 'rop']];
$permissions['property_reports.scope.all'] = ['group' => 'Общие отчёты по недвижимости', 'name' => 'Общие отчёты всех филиалов', 'description' => 'Разрешает данные всех филиалов в общих и агентских отчётах. Для РОП сохраняется обязательная граница закреплённых групп. Нужно право чтения отчётов; не выдаёт редактирование записей.', 'roles' => array_values(array_diff([...$propertyReportRoles, 'accountant'], ['rop', 'branch_director', 'mop'])), 'exclusive_group' => 'property_reports.scope'];
$permissions['property_reports.scope.branch'] = ['group' => 'Общие отчёты по недвижимости', 'name' => 'Общие отчёты своего филиала', 'description' => 'Ограничивает отчёты сотрудниками текущего филиала и созданными ими объектами по прежним правилам. Без филиала данных нет; чужие фильтры филиала, группы и агента запрещены. Для РОП остаётся обязательная граница закреплённых групп.', 'roles' => ['rop', 'branch_director'], 'exclusive_group' => 'property_reports.scope'];
$permissions['property_reports.scope.group'] = ['group' => 'Общие отчёты по недвижимости', 'name' => 'Общие отчёты своей группы', 'description' => 'Ограничивает отчёты текущей группой. При отсутствии группы данных нет. Для старых объектов без группы сохраняется определение группы по агенту или автору. Нужно отдельное право чтения отчётов.', 'roles' => ['mop'], 'exclusive_group' => 'property_reports.scope'];

$permissions['property_reports.site.view'] = ['group' => 'Общие отчёты по недвижимости', 'name' => 'Страницы общих и агентских отчётов', 'description' => 'Открывает общий отчёт, отчёт агента, список отсутствующих контактов и сравнение месяцев на сайте. Требуются право чтения отчётов и область данных. Пункт сравнения месяцев в навигации и фильтры настраиваются отдельно.', 'roles' => ['admin', 'superadmin', 'branch_director', 'rop', 'mop']];
$permissions['property_reports.site.monthly_menu'] = ['group' => 'Общие отчёты по недвижимости', 'name' => 'Сравнение месяцев в навигации отчётов', 'description' => 'Показывает ссылку на сравнение месяцев в панели отчётов. Требуется доступ к страницам общих отчётов. Сохраняет прежнее отсутствие этой ссылки у МОП; прямой переход контролируется общим доступом к страницам.', 'roles' => ['admin', 'superadmin', 'branch_director', 'rop']];

$permissions['property_reports.site.branch_filter'] = ['group' => 'Общие отчёты по недвижимости', 'name' => 'Выбор филиала в общих отчётах сайта', 'description' => 'Показывает фильтр филиала в общем отчёте, сравнении месяцев и списке отсутствующих контактов. Не расширяет серверную область данных: свой филиал и закреплённые группы по-прежнему обязательны.', 'roles' => ['admin', 'superadmin']];
$permissions['property_reports.site.current_month'] = ['group' => 'Общие отчёты по недвижимости', 'name' => 'Ограниченный выбор периода общего отчёта', 'description' => 'Сохраняет прежний интерфейс МОП: текущий месяц по умолчанию и после сброса, сокращённый список периодов и границы календаря текущего месяца. Период из прямой ссылки сохраняется. Это ограничение элементов сайта, а не запрет других периодов в API.', 'roles' => ['mop']];
$permissions['property_reports.site.agent_filter'] = ['group' => 'Общие отчёты по недвижимости', 'name' => 'Выбор сотрудника в агентском отчёте', 'description' => 'Разрешает выбирать сотрудника в агентском отчёте сайта и списке его показов. Без права запросы этой страницы ограничиваются текущим сотрудником. Серверная область отчётов и доступ к справочнику сотрудников выдаются отдельно.', 'roles' => ['admin', 'superadmin', 'branch_director', 'rop', 'mop']];
$permissions['property_reports.site.economics'] = ['group' => 'Общие отчёты по недвижимости', 'name' => 'Финансовые колонки агентского отчёта', 'description' => 'Показывает в агентском отчёте фактическую цену продажи, залог, дату и место денег, клиента, доход компании и выплаты агентам. Управляет колонками сайта; данные API отчёта доступны по праву чтения отчётов в его области. Сохраняет прежнее отображение супер-администратора.', 'roles' => ['superadmin'], 'sensitive' => true];

$profileRoles = [...array_column((require __DIR__.'/roles.php')['system'], 'slug'), 'owner'];
$permissions['profile.name.edit'] = ['group' => 'Личный профиль', 'name' => 'Изменение своего имени', 'description' => 'Разрешает менять имя в собственном профиле. Не даёт доступ к чужим учётным записям, назначению роли или организации.', 'roles' => $profileRoles];
$permissions['profile.details.edit'] = ['group' => 'Личный профиль', 'name' => 'Изменение своих контактных данных', 'description' => 'Разрешает менять телефон, email, дату рождения и описание через API своего профиля. Проверки формата и уникальности сохраняются. Расширенная форма сайта включается отдельно; по умолчанию сохранён прежний доступ API, включая клиента.', 'roles' => $profileRoles];
$permissions['profile.details.site'] = ['group' => 'Личный профиль', 'name' => 'Расширенная форма профиля на сайте', 'description' => 'Показывает поля телефона, email, даты рождения и описания на странице профиля. Для сохранения нужно отдельное право изменения контактных данных. Сохраняет прежнюю сокращённую форму клиента.', 'roles' => array_values(array_diff($profileRoles, ['client']))];
$permissions['profile.security.site'] = ['group' => 'Личный профиль', 'name' => 'Настройки пароля на странице профиля', 'description' => 'Показывает формы смены пароля и восстановления через привязанный Telegram на странице профиля. Не отменяет проверку текущего пароля, кода, активности аккаунта или привязки Telegram. Публичное восстановление доступа на странице входа сохраняется.', 'roles' => array_values(array_diff($profileRoles, ['client']))];

$learningRoles = [...array_column((require __DIR__.'/roles.php')['system'], 'slug'), 'owner'];
foreach ([
    'attendance' => ['Посещаемость и профиль', 'Главная, посещаемость, профиль, «Ещё».', ['accountant']],
    'sales' => ['Продажи и личные объекты', 'Главная, мои рилсы, CRM, мои объекты, «Ещё».', ['agent']],
    'personal' => ['Профиль, чаты и личные объекты', 'Главная, профиль, чаты, мои объекты, «Ещё».', ['intern']],
    'deals' => ['Сделки и клиенты', 'Главная, сделки, CRM, клиенты, «Ещё».', ['manager']],
    'leads' => ['Лиды и клиенты', 'Главная, лиды, CRM с переходом к лидам, клиенты, «Ещё».', ['operator']],
    'media' => ['Рилсы и объекты', 'Главная, рилсы, объекты, избранное, «Ещё».', ['reels_manager']],
    'team' => ['Команда и отчёты', 'Главная, CRM, клиенты, отчёты CRM, «Ещё».', ['rop', 'branch_director']],
    'management' => ['CRM, рилсы и все объекты', 'Главная, CRM, рилсы, объекты, «Ещё».', ['admin', 'superadmin', 'owner', 'marketing']],
] as $layout => [$name, $description, $roles]) {
    $permissions['navigation.mobile.'.$layout] = ['group' => 'Навигация сайта', 'name' => 'Нижнее меню: '.$name,
        'description' => $description.' Выбирается один вариант. Без выбора: главная, поиск, избранное, публичные рилсы и «Ещё». Меняет только быстрые ссылки; доступ к разделам выдаётся отдельно. Все разрешённые разделы доступны через «Ещё».',
        'roles' => $roles, 'exclusive_group' => 'navigation.mobile'];
}

$permissions['learning.site.view'] = ['group' => 'Обучение', 'name' => 'Раздел инструкций на сайте', 'description' => 'Открывает страницу инструкций и её пункт в меню профиля. Показ видео и каждого PDF настраивается отдельно. Это настройка интерфейса: уже опубликованные файлы и внешние видео по прямым ссылкам не становятся закрытыми.', 'roles' => $learningRoles];
$permissions['learning.site.videos'] = ['group' => 'Обучение', 'name' => 'Видео-уроки', 'description' => 'Показывает обучающие видео, контекстную кнопку «Подсказка» и ссылку на уроки в меню «Ещё». Требуется доступ к разделу инструкций. Не ограничивает просмотр внешних видео по прямым ссылкам.', 'roles' => array_values(array_diff($learningRoles, ['client']))];
$permissions['learning.guides.crm-sales'] = ['group' => 'Обучение', 'name' => 'Инструкция «CRM и продажи»', 'description' => 'Показывает PDF-инструкцию по лидам, сделкам, обращениям, объявлениям и клиентам в разделе обучения. Требуется доступ к разделу инструкций; публичный адрес PDF сохраняется.', 'roles' => ['owner', 'admin', 'superadmin', 'agent', 'intern', 'manager', 'operator', 'mop', 'rop', 'branch_director', 'external_agent']];
$permissions['learning.guides.admin-content'] = ['group' => 'Обучение', 'name' => 'Инструкция «Администрирование и контент»', 'description' => 'Показывает PDF-инструкцию по сотрудникам, справочникам, настройкам и контенту. Не даёт прав на эти действия. Требуется доступ к разделу инструкций; публичный адрес PDF сохраняется.', 'roles' => ['owner', 'admin', 'superadmin', 'marketing', 'reels_manager', 'hr', 'accountant']];
$permissions['learning.guides.client'] = ['group' => 'Обучение', 'name' => 'Инструкция «Личный кабинет клиента»', 'description' => 'Показывает PDF-инструкцию по входу, профилю, чатам и избранному. Требуется доступ к разделу инструкций; публичный адрес PDF сохраняется.', 'roles' => ['admin', 'superadmin', 'client', 'owner']];

$permissions['clients.matching.view'] = ['group' => 'Контакты', 'name' => 'Подбор объектов для клиента', 'description' => 'Получение подходящих объектов по открытым потребностям доступного клиента. Требуется доступ к самому клиенту. Сохраняются критерии подбора, исключение удалённых и закрытых объектов и обязательная область РОП. Показ блока на сайте настраивается отдельно.', 'roles' => [...array_values(array_diff(array_column((require __DIR__.'/roles.php')['system'], 'slug'), ['client', 'external_agent', 'accountant'])), 'owner']];
$permissions['clients.matching.site'] = ['group' => 'Контакты', 'name' => 'Блок подбора объектов в карточке клиента', 'description' => 'Показывает на сайте блок «Подходящие объекты» в доступной карточке клиента. Для загрузки результатов также требуется право подбора объектов для клиента. Само по себе не расширяет доступ к клиентам.', 'roles' => [...array_values(array_diff(array_column((require __DIR__.'/roles.php')['system'], 'slug'), ['client'])), 'owner']];

$permissions['clients.site.cash_million'] = ['group' => 'Контакты', 'name' => 'Подборка клиентов с суммой от миллиона', 'description' => 'Показывает на вкладке покупателей сайта кнопку «Для агентов — от 1 млн». Кнопка задаёт фильтр наличия денег и суммы от 1 000 000. Не расширяет область клиентов и не запрещает ручные фильтры по сумме.', 'roles' => ['agent', 'manager', 'operator', 'superadmin', 'admin', 'marketing', 'branch_director', 'rop', 'mop']];
$permissions['clients.site.cash_midrange'] = ['group' => 'Контакты', 'name' => 'Подборка клиентов с суммой 300–800 тысяч', 'description' => 'Показывает на вкладке покупателей сайта кнопку «Для стажёров — 300–800 тыс.». Кнопка задаёт фильтр наличия денег и суммы от 300 000 до 800 000. Не расширяет область клиентов и не запрещает ручные фильтры по сумме.', 'roles' => ['intern', 'agent', 'manager', 'operator', 'superadmin', 'admin', 'marketing', 'branch_director', 'rop', 'mop']];

$assignments = [
    'marketing' => ['marketing', 'branch_director', 'rop', 'mop', 'agent', 'external_agent', 'manager', 'operator', 'intern', 'client'],
    'hr' => ['intern', 'agent', 'mop', 'manager', 'operator', 'reels_manager', 'rop', 'client'],
    'rop' => ['mop', 'agent', 'external_agent', 'manager', 'operator', 'intern', 'client'],
    'branch_director' => ['mop', 'agent', 'external_agent', 'manager', 'operator', 'intern', 'client'],
];
$permissions['users.assign_any_role'] = [
    'group' => 'Назначение ролей', 'name' => 'Назначение любой роли',
    'description' => 'Разрешает назначать любые существующие и будущие роли, включая административные. Создание или редактирование учётной записи требует отдельных прав.',
    'roles' => ['admin', 'superadmin'], 'sensitive' => true,
];
foreach ((require __DIR__.'/roles.php')['system'] as $role) {
    $actors = [];
    foreach ($assignments as $actor => $targets) {
        if (in_array($role['slug'], $targets, true)) $actors[] = $actor;
    }
    $permissions['users.assign_role.'.$role['slug']] = [
        'group' => 'Назначение ролей', 'name' => 'Назначение роли «'.$role['name'].'»',
        'description' => 'Разрешает назначать эту роль при создании и редактировании доступных пользователей. Кадровые ограничения, группы и защита дополнительных привилегий сохраняются.',
        'roles' => $actors, 'sensitive' => true,
    ];
}
// The legacy website normalizes owner to superadmin. Preserve only these UI grants;
// backend action and record-scope defaults continue to use the actual role.
foreach ([
    'users.site.mutate',
    'users.site.admin_targets',
    'users.site.dismiss_clients',
    'kpi.plans.site.view',
    'kpi.plans.site.menu',
    'kpi.reports.site.view',
    'kpi.adjustments.site.view',
    'kpi.rop_plans.site.view',
    'kpi.rop_plans.site.apply',
    'kpi.operations.site.view',
    'motivation.site.view',
    'motivation.site.manage',
    'properties.site.own',
    'properties.menu.own',
    'properties.site.all',
    'properties.menu.all',
    'bookings.property.site.create',
    'properties.internal_fields.site',
    'properties.media.download.site',
    'properties.matching.site.all',
    'properties.contacts.site.all',
    'properties.reports.site',
    'liquidity.site.view',
    'liquidity.site.report',
    'property_reports.site.view',
    'property_reports.site.monthly_menu',
    'property_reports.site.branch_filter',
    'property_reports.site.agent_filter',
    'property_reports.site.economics',
    'clients.site.cash_million',
    'clients.site.cash_midrange',
] as $permission) {
    $permissions[$permission]['roles'][] = 'owner';
}

$permissions['notifications.receive.leads'] = ['group' => 'Уведомления', 'name' => 'Уведомления менеджера о лидах', 'description' => 'Получение уведомлений и напоминаний о лидах своего филиала, а также о лично назначенных лидах. Лиды без филиала направляются всем подписанным сотрудникам, как до RBAC. Только активные сотрудники; границы закреплённых групп РОП сохраняются. Не предоставляет право открывать или изменять связанную запись.', 'roles' => ['manager']];
$permissions['notifications.receive.public_leads.all'] = ['group' => 'Уведомления', 'name' => 'Новые входящие лиды всех филиалов', 'description' => 'Получение уведомлений о новых публичных входящих лидах, включая ещё не распределённые по филиалам. Только активные сотрудники; границы закреплённых групп РОП сохраняются. Не предоставляет право открывать или изменять связанную запись.', 'roles' => ['admin', 'superadmin', 'owner']];
$permissions['notifications.receive.public_leads.branch'] = ['group' => 'Уведомления', 'name' => 'Новые входящие лиды своего филиала', 'description' => 'Получение уведомлений о новых публичных лидах назначенного филиала. Без филиала эта подписка не срабатывает. Только активные сотрудники; границы закреплённых групп РОП сохраняются. Не предоставляет право открывать или изменять связанную запись.', 'roles' => ['manager', 'rop', 'branch_director']];
$permissions['notifications.receive.property_control.security'] = ['group' => 'Уведомления', 'name' => 'Уведомления службы контроля', 'description' => 'Получение событий контроля объектов, ранее направлявшихся службе безопасности. Только активные сотрудники; границы закреплённых групп РОП сохраняются. Не предоставляет право открывать или изменять связанную запись.', 'roles' => ['security']];
$permissions['notifications.receive.property_control.branch'] = ['group' => 'Уведомления', 'name' => 'Уведомления руководителя о контроле объектов', 'description' => 'Получение событий контроля объектов своего филиала. Если у события нет филиала, сохраняется прежняя рассылка всем подписанным руководителям. Только активные сотрудники; границы закреплённых групп РОП сохраняются. Не предоставляет право открывать или изменять связанную запись.', 'roles' => ['rop', 'branch_director']];
$permissions['notifications.receive.property_control.escalation'] = ['group' => 'Уведомления', 'name' => 'Эскалации контроля объектов', 'description' => 'Получение эскалаций контроля объектов всех филиалов в дополнение к непосредственным участникам. Только активные сотрудники; границы закреплённых групп РОП сохраняются. Не предоставляет право открывать или изменять связанную запись.', 'roles' => ['admin', 'superadmin', 'owner']];
$permissions['notifications.receive.properties.escalation'] = ['group' => 'Уведомления', 'name' => 'Эскалации объектов своего филиала', 'description' => 'Получение эскалаций объектов своего филиала в дополнение к ответственному агенту. Для объекта без определяемого филиала сохраняется рассылка всем подписанным руководителям. Только активные сотрудники; границы закреплённых групп РОП сохраняются. Не предоставляет право открывать или изменять связанную запись.', 'roles' => ['rop', 'branch_director']];
$permissions['notifications.receive.attendance_offline'] = ['group' => 'Уведомления', 'name' => 'Сбои терминалов посещаемости', 'description' => 'Получение уведомлений о терминалах, которые перестали выходить на связь. События всех филиалов; только активные сотрудники. Просмотр и управление терминалами требуют отдельных прав.', 'roles_config' => 'attendance.administrator_roles'];


$permissions['notifications.receive.digest.leads.morning'] = ['group' => 'Уведомления', 'name' => 'Утренняя сводка по своим лидам', 'description' => 'Получение в 08:00 по времени сервера числа своих активных лидов и просроченных контактов. Только активные сотрудники. Доступ к связанным разделам выдаётся отдельно.', 'roles' => ['manager']];
$permissions['notifications.receive.digest.leads.evening'] = ['group' => 'Уведомления', 'name' => 'Вечерняя сводка по своим лидам', 'description' => 'Получение в 18:00 по времени сервера итогов обработки и конверсии лично назначенных лидов. Только активные сотрудники. Доступ к связанным разделам выдаётся отдельно.', 'roles' => ['manager']];
$permissions['notifications.receive.digest.deals.morning'] = ['group' => 'Уведомления', 'name' => 'Утренний план показов и сделок', 'description' => 'Получение в 08:00 по времени сервера числа своих показов на день и активных сделок. Только активные сотрудники. Доступ к связанным разделам выдаётся отдельно.', 'roles' => ['agent']];
$permissions['notifications.receive.digest.deals.evening'] = ['group' => 'Уведомления', 'name' => 'Вечерний итог показов и сделок', 'description' => 'Получение в 18:00 по времени сервера числа своих показов и успешно завершённых сделок за день. Только активные сотрудники. Доступ к связанным разделам выдаётся отдельно.', 'roles' => ['agent']];
$permissions['notifications.receive.daily_report'] = ['group' => 'Уведомления', 'name' => 'Личное напоминание о ежедневном отчёте', 'description' => 'Получение личного напоминания при включённой настройке сотрудника, в выбранное им время и часовом поясе. Проверка уже сданного отчёта и защита от повторной отправки сохраняются. Только активные сотрудники. Доступ к связанным разделам выдаётся отдельно.', 'roles' => ['agent', 'mop']];
$permissions['notifications.receive.kpi_risk.branch'] = ['group' => 'Уведомления', 'name' => 'Ранний риск KPI сотрудников филиала', 'description' => 'Получение уведомления о двух рабочих днях с низким KPI у сотрудника своего филиала с настройкой участия в раннем риске KPI. В режиме закреплённых групп обе записи должны относиться к одной доступной группе. Формула KPI не меняется. Только активные сотрудники. Доступ к связанным разделам выдаётся отдельно.', 'roles' => ['rop', 'branch_director']];

$permissions['data.scope.assigned_groups'] = [
    'group' => 'Область рабочих данных',
    'name' => 'Доступ только к закреплённым группам',
    'description' => 'Ограничивает рабочие данные закреплёнными группами своего филиала, как у РОП до RBAC. Действует поверх прав разделов, включая доступ ко всем филиалам, на текущие записи, историю, отчёты, экспорт и доставку уведомлений. Без назначенных групп рабочие данные недоступны. Группы назначаются в карточке сотрудника; сотрудник с этим режимом не может менять назначения, управлять общими справочниками и выполнять операции, не поддерживающие границы групп. Отключение снимает это ограничение: остаются области доступа отдельных разделов. Само по себе не даёт права просматривать или изменять данные.',
    'roles' => ['rop'],
    'sensitive' => true,
];

$selectionRoles = array_values(array_diff([...array_column((require __DIR__.'/roles.php')['system'], 'slug'), 'owner'], ['client', 'external_agent', 'accountant']));
$permissions['catalogs.details.view'] = [
    'group' => 'Справочники', 'name' => 'Просмотр деталей общих справочников',
    'description' => 'Открытие отдельной записи справочников недвижимости, филиалов, типов клиентов, типов и статусов потребностей. Публичные списки справочников остаются доступными независимо от этого права. Не разрешает изменение, удаление или объединение. Роли и группы сотрудников имеют отдельные права просмотра.',
    'roles' => $selectionRoles,
];
$permissions['selections.view'] = [
    'group' => 'Подборки объектов', 'name' => 'Просмотр внутренних подборок',
    'description' => 'Просмотр списка и деталей своих подборок. При режиме закреплённых групп доступны подборки этих групп. Старые подборки без автора можно открыть по ID; в личный список они не добавляются. Не влияет на публичную ссылку подборки и не позволяет создавать подборки.',
    'roles' => $selectionRoles,
];
$permissions['selections.create'] = [
    'group' => 'Подборки объектов', 'name' => 'Создание подборок',
    'description' => 'Создание подборки объектов с публичной ссылкой, каналом, примечанием и сроком действия. В режиме закреплённых групп все объекты должны относиться к доступным группам; устаревшие ссылки на сделки и контакты в этом режиме запрещены. Просмотр внутренних подборок выдаётся отдельно.',
    'roles' => $selectionRoles,
];
$permissions['selections.scope.all'] = [
    'group' => 'Подборки объектов', 'name' => 'Просмотр подборок других сотрудников',
    'description' => 'Расширяет просмотр внутренних подборок на других авторов. Требуется право просмотра. При включённом режиме закреплённых групп их границы сохраняются. Не даёт права изменять или создавать подборки.',
    'roles' => [], 'sensitive' => true,
];

foreach ([
    'attendance.subject.exclude_mapping_picker' => ['Исключить роль из выбора сотрудника терминала', 'Скрывает сотрудников этой роли в форме выбора сотрудника для сопоставления терминала. По умолчанию: клиент и внешний агент, как в прежнем интерфейсе. Не удаляет существующие сопоставления и не запрещает их сохранение через API; права управления и допустимость в закреплённых группах проверяются отдельно.', ['client', 'external_agent']],
    'attendance.subject.mapping_assigned_groups' => ['Сотрудник для сопоставления терминала в закреплённых группах', 'Позволяет руководителю закреплённых групп выбирать сотрудников этой роли при сопоставлении пользователей терминала. По умолчанию: стажёр, агент и МОП. Права управления сопоставлениями, активность и границы групп проверяются отдельно.', ['intern', 'agent', 'mop']],
    'attendance.subject.assigned_groups' => ['Сотрудник в посещаемости закреплённых групп', 'Включает сотрудников этой роли в таблицы, отчёты и просмотр дней руководителем закреплённых групп. По умолчанию: агент и МОП. Для исторических отметок используется сохранённая роль сотрудника. Не расширяет границы групп и не предоставляет права просмотра самой роли.', ['agent', 'mop']],
    'attendance.subject.exclude_table' => ['Исключить роль из таблиц посещаемости', 'Скрывает сотрудников этой роли из общих таблиц, отчётов и просмотра дней при любой области читателя. По умолчанию: клиент, внешний агент и роли из прежней настройки исключений посещаемости. Снятие исключения допускает показ только в разрешённой читателю области. В истории закреплённых групп проверяется сохранённая роль. Сопоставления терминала и сохранённые отметки не удаляются.', array_values(array_unique(['client', 'external_agent', ...((require __DIR__.'/attendance.php')['excluded_table_user_roles'] ?? [])]))],
    'kpi.subject.early_risk' => ['Сотрудник в уведомлениях о раннем риске KPI', 'Включает сотрудников этой роли в проверку двух рабочих дней с низким KPI. По умолчанию: агент и МОП. Формула и порог сохраняются; получатели определяются отдельной подпиской на риск KPI, филиалом и закреплёнными группами. Снятие настройки прекращает новые уведомления, не удаляя отчёты и историю.', ['agent', 'mop']],
    'kpi.subject.adjustment_selection' => ['Сотрудник в списке корректировок на сайте', 'Включает активных сотрудников этой роли в выбор сотрудника и фильтры корректировок вне режима закреплённых групп. По умолчанию: агент, стажёр, МОП и РОП. Это настройка списка, а не запрет корректировки исторического отчёта; права записи и закрытый период проверяются отдельно.', ['agent', 'intern', 'mop', 'rop']],
    'kpi.subject.adjustment_default_filter' => ['Исходный фильтр операционного списка корректировок', 'Включает роль в операционный API списка корректировок, когда вызывающий не указал фильтр role. По умолчанию: агент, МОП и РОП. Явный фильтр role заменяет этот исходный фильтр, как прежде; настройка не выдаёт доступ к API и не меняет права записи.', ['agent', 'mop', 'rop']],
    'kpi.subject.site_rows' => ['Роль в таблицах KPI', 'Показывает строки этой роли в недельной, дневной сводной и месячной таблицах, когда у читателя включён фильтр должностей. По умолчанию: агент и МОП. Не меняет доступ к API, область данных, нормативы и формулы KPI.', ['agent', 'mop']],
    'kpi.subject.plan_templates' => ['Роль в шаблонах и списках KPI', 'Разрешает выбирать эту роль в общих и групповых шаблонах KPI, фильтрах планов и массовом применении, а её активных сотрудников — в списке персональных планов. Отдельно проверяются права менеджера и область доступа. По умолчанию: агент, стажёр, МОП и РОП. Снятие допуска не удаляет ранее сохранённые планы.', ['agent', 'intern', 'mop', 'rop']],
    'kpi.subject.group_templates' => ['Групповой шаблон KPI для роли', 'Разрешает менеджеру с областью «своя группа» работать с общим шаблоном этой роли. При подборе действующего общего плана сначала используется план группы, затем филиала и общий. По умолчанию: агент, стажёр и МОП; для РОП сохраняется прежний подбор от филиала. Не даёт права редактировать планы и не меняет формулы показателей.', ['agent', 'intern', 'mop']],
    'kpi.subject.report_selection' => ['Сотрудник в фильтрах отчётов KPI', 'Показывает активных сотрудников этой роли в выборе сотрудника на дашборде, недельных и месячных страницах KPI. Доступ ограничен областью отчётов руководителя и закреплёнными группами. По умолчанию: агент, стажёр, МОП и РОП. Не даёт права просмотра отчётов и не меняет расчёт показателей.', ['agent', 'intern', 'mop', 'rop']],
    'kpi.subject.period_reports' => ['Сотрудник в периодических отчётах KPI', 'Включает сотрудника в выборку пользователей для периодических отчётов KPI и их расчётных строк. По умолчанию: агент, стажёр и МОП. Отдельно проверяются права читателя, область и режим закреплённых групп. Настройка не меняет нормативы или формулы.', ['agent', 'intern', 'mop']],
    'kpi.subject.assigned_groups' => ['KPI сотрудника в закреплённых группах', 'Разрешает включать сотрудников этой роли в отчёты KPI, ввод и корректировку показателей, выбор сотрудников корректировки и персональные планы руководителя с режимом закреплённых групп. Исторические отчёты проверяются по сохранённой роли и группе. При создании предупреждения о риске за текущий день сохраняется действующая группа сотрудника этой роли; прежние снимки группы не меняются. Нужны отдельные права руководителя на чтение или изменение. По умолчанию: агент и МОП. Не меняет формулы показателей.', ['agent', 'mop']],
    'kpi.subject.group_selection' => ['Выбор сотрудника для планов своей группы', 'Включает сотрудников этой роли в список выбора для KPI-планов при области доступа «своя группа». Применяется дополнительно к границам группы и остальным правам менеджера. По умолчанию: агент и стажёр. Не выдаёт сотруднику прав на управление планами.', ['agent', 'intern']],
    'daily_reports.subject.employee' => ['Отчёт сотрудника доступен руководителю', 'Позволяет руководителям с правом просмотра или изменения карточки ежедневного отчёта работать с отчётами этой роли в своей области доступа. По умолчанию: агент и МОП. Для исторического отчёта используется его сохранённая роль и группа; перевод сотрудника не переносит прошлый отчёт в новую группу. Не даёт самому сотруднику права просмотра или отправки отчёта и не меняет формулы KPI.', ['agent', 'mop']],
    'users.subject.legacy_property_recipient' => ['Получатель объектов в прежнем сценарии увольнения', 'Разрешает передавать сотруднику объекты без закреплённой группы при увольнении их ответственного: напрямую или через автоматическое распределение по нагрузке. По умолчанию: агент. Существующий активный совладелец сохраняет приоритет независимо от этой настройки. Передача записей с группой требует отдельного проверенного плана и допуска получателя рабочих записей. Настройка не даёт права выполнять увольнение.', ['agent']],
    'users.subject.branch_required' => ['Обязательный филиал сотрудника', 'Требует филиал при создании и изменении сотрудника этой роли. При управлении в пределах своего филиала менеджер назначает собственный филиал. По умолчанию: обязательность действует для директора филиала, РОП, МОП, агента, стажёра, внешнего агента, менеджера и оператора. Проверки принадлежности группы филиалу не отключаются. Для клиентского типа аккаунта организация очищается, как прежде.', ['branch_director', 'rop', 'mop', 'agent', 'external_agent', 'manager', 'operator', 'intern']],
    'users.subject.branch_form_required' => ['Филиал обязателен в форме на сайте', 'Требует выбрать филиал в форме создания и редактирования этой роли на сайте. Сохраняет прежнее требование для всех неклиентских ролей, включая роли, которым API допускает отсутствие филиала. Серверное требование филиала включается отдельно и также обязательно для формы.', array_values(array_diff([...array_column((require __DIR__.'/roles.php')['system'], 'slug'), 'owner'], ['client']))],
    'users.subject.group_assignment' => ['Назначение основной группы сотруднику', 'Позволяет сохранять основную группу сотрудника этой роли. По умолчанию: директор филиала, РОП, МОП, агент, стажёр, внешний агент, менеджер и оператор. Допуски работы с командой, получения записей и перевода также сохраняют возможность назначения группы. Обязательность группы задаётся отдельно; группа всегда проверяется на соответствие филиалу.', ['branch_director', 'rop', 'mop', 'agent', 'external_agent', 'manager', 'operator', 'intern']],
    'users.subject.group_required' => ['Обязательная основная группа', 'Требует основную группу при создании и изменении сотрудника этой роли. По умолчанию: МОП. Не даёт прав управления сотрудниками или группами, не меняет закреплённые группы руководителя; выбранная группа должна соответствовать филиалу.', ['mop']],
    'users.subject.assignment_group_required' => ['Проверять группу ответственного рабочих записей', 'При назначении объекта, клиента, лида или сделки в группу требует активного ответственного из этой группы; для клиента, лида и сделки также проверяет филиал; для новой активной задачи также требует непустую совпадающую группу. По умолчанию: агент и МОП. При повторном открытии задачи проверка обязательна для всех ролей. Связь задачи с группой родительской карточки и права назначения проверяются независимо.', ['agent', 'mop']],
    'users.subject.deletion_requires_transfer' => ['Передача активных записей перед удалением своего аккаунта', 'Запрещает самостоятельное удаление аккаунта, пока на сотруднике есть активные рабочие записи с назначенной группой. Сначала требуется передача записей. По умолчанию: агент и МОП. Настройка относится к самостоятельному удалению; увольнение и смена организационного назначения имеют отдельные обязательные проверки.', ['agent', 'mop']],
    'users.subject.group_profile' => ['Профиль сотрудника в связанных карточках закреплённых групп', 'Разрешает показывать доступные поля профиля сотрудника этой роли в связанных карточках руководителю закреплённых групп. Сотрудник должен относиться к доступной группе и тому же филиалу. Без настройки остаются только имя и идентификатор; собственный профиль читателя не ограничивается. По умолчанию: агент и МОП.', ['agent', 'mop']],
    'users.subject.group_count' => ['Сотрудник в счётчике закреплённой группы', 'Учитывает сотрудника этой роли в количестве пользователей группы для руководителя закреплённых групп. По умолчанию: агент и МОП. Сотрудник должен принадлежать тому же филиалу. Это настройка счётчика; отдельные права определяют доступ к профилям и действиям.', ['agent', 'mop']],
    'users.subject.report_selection' => ['Сотрудник в общем списке для отчётов', 'Включает роль в выборку пользователей с фильтром report_agents. По умолчанию: агент, стажёр, РОП и МОП. Действуют права читателя, область доступа и фильтр активности. Не изменяет отдельные списки сотрудников KPI.', ['agent', 'intern', 'rop', 'mop']],
    'users.subject.public_agent' => ['Сотрудник в публичном списке агентов', 'Публикует сотрудника в общем API списка агентов. Гостю возвращаются только идентификатор, имя, телефон, фото и публичная роль; внутренним сотрудникам с разрешённым каталогом доступны также статус и идентификаторы филиала и группы. По умолчанию: агент и МОП. Публичная страница команды и отзывы регулируются отдельно.', ['agent', 'mop']],
    'clients.subject.mobile_filter' => ['Сотрудник в фильтре ответственных мобильной CRM', 'Включает активных сотрудников этой роли в фильтр ответственных за клиентов мобильного приложения: имя и телефон. По умолчанию: агент, МОП, РОП и менеджер. Права читателя и границы филиала или закреплённых групп сохраняются. Это настройка списка, а не право назначения или просмотра клиентов.', ['agent', 'mop', 'rop', 'manager']],
    'users.subject.hr_create' => ['Создание сотрудника кадровым менеджером', 'Позволяет создавать учётные записи этой роли через кадровое управление и назначать её при переводе клиента в сотрудники. У менеджера должны быть отдельные права создания и назначения роли. По умолчанию: стажёр, агент, МОП, менеджер, оператор, reels-менеджер и РОП.', ['intern', 'agent', 'mop', 'manager', 'operator', 'reels_manager', 'rop']],
    'users.subject.hr_edit' => ['Редактирование сотрудника кадровым менеджером', 'Позволяет менеджеру с правом кадрового управления редактировать учётную запись этой роли и сохранять её текущую роль. Не разрешает новое назначение роли и не расширяет область филиалов менеджера. По умолчанию: сотрудники от стажёра до директора филиала, внешний агент и клиент.', ['intern', 'agent', 'mop', 'manager', 'operator', 'reels_manager', 'external_agent', 'rop', 'branch_director', 'client']],
    'users.subject.hr_employment' => ['Увольнение и восстановление кадровым менеджером', 'Позволяет кадровому менеджеру увольнять и восстанавливать сотрудников этой роли при наличии отдельных прав действия и доступа к филиалу. Передача активных записей остаётся обязательной. По умолчанию: стажёр, агент, МОП, менеджер, оператор, reels-менеджер, РОП и директор филиала.', ['intern', 'agent', 'mop', 'manager', 'operator', 'reels_manager', 'rop', 'branch_director']],
    'users.subject.branch_manage' => ['Управление через ограниченный набор ролей филиала', 'Позволяет менеджеру с политикой ограниченного управления ролями филиала изменять, увольнять и восстанавливать пользователей этой роли в своей области доступа. Не заменяет права конкретного действия или назначения роли. Режим закреплённых групп отдельно использует настройку участия в команде. По умолчанию: стажёр, агент, МОП, менеджер, оператор, reels-менеджер, внешний агент, РОП и клиент.', ['intern', 'agent', 'mop', 'manager', 'operator', 'reels_manager', 'external_agent', 'rop', 'client']],
    'users.subject.team' => ['Сотрудник доступен руководителю закреплённых групп', 'Позволяет руководителю с режимом закреплённых групп видеть и редактировать сотрудников этой роли в доступных группах, а также назначать эту роль при наличии отдельного права назначения. Сам сотрудник не получает права руководителя. По умолчанию: агент, МОП, стажёр.', ['agent', 'mop', 'intern']],
    'users.subject.record_recipient' => ['Получатель передаваемых рабочих записей', 'Позволяет выбрать активного сотрудника этой роли получателем объектов, клиентов, лидов, сделок, показов и задач при передаче записей или увольнении. Также определяет допустимых ответственных в закреплённых группах. Филиал, группа и целостность связанных записей проверяются отдельно. Не даёт права самостоятельно выполнять передачу или открывать полученные разделы. По умолчанию: агент и МОП.', ['agent', 'mop']],
    'users.subject.group_transfer' => ['Сотрудника можно переводить между группами', 'Позволяет включать сотрудников этой роли в процедуру перевода с планом обработки всех активных записей. При такой процедуре роль также допустима для назначения ответственного. Право выполнять перевод выдаётся руководителю отдельно; доступность филиала и группы сохраняется. По умолчанию: агент, МОП, стажёр.', ['agent', 'mop', 'intern']],
    'users.subject.group_transfer_across' => ['Перевод в другую группу руководителем закреплённых групп', 'Позволяет руководителю с режимом закреплённых групп перевести сотрудника этой роли в другую доступную группу. Требуется разрешение на перевод сотрудника. Без этой настройки можно перераспределять его записи только внутри текущей группы. Не ограничивает руководителей без режима закреплённых групп. По умолчанию: агент и стажёр; для МОП сохраняется запрет смены группы этим руководителем.', ['agent', 'intern']],
] as $key => [$name, $description, $roles]) {
    $permissions[$key] = ['group' => 'Участие сотрудников в рабочих процессах', 'name' => $name, 'description' => $description, 'roles' => $roles, 'subject_policy' => true];
}

$permissions['users.subject.public_agent']['sensitive'] = true;
$permissions['users.subject.group_profile']['sensitive'] = true;

foreach (['clients' => ['клиента', ['agent', 'intern']], 'client_needs' => ['потребности', ['agent']]] as $prefix => [$label, $defaults]) {
    $permissions[$prefix.'.responsible_picker.exclude_self'] = [
        'group' => 'Клиенты',
        'name' => 'Не добавлять себя в список ответственных '.$label,
        'description' => 'В форме '.$label.' на сайте не добавляет текущего пользователя как дополнительного ответственного, если его нет в серверном списке. Уже присутствующий в списке пользователь остаётся доступен. Выбор ответственного, филиал и закреплённые группы проверяются отдельно. По умолчанию включено для '.($prefix === 'clients' ? 'агента и стажёра.' : 'агента.'),
        'roles' => $defaults,
    ];
}

$permissions['messaging.support.site.create'] = ['group' => 'Поддержка', 'name' => 'Кнопка обращения в поддержку в чатах', 'description' => 'Показывает кнопку «Написать в поддержку» на странице чатов. По умолчанию у клиентов. Это настройка интерфейса: другие точки обращения в поддержку и участие в существующей переписке не меняются.', 'roles' => ['client']];
$permissions['messaging.support.site.assignment_labels'] = ['group' => 'Поддержка', 'name' => 'Подписи ответственных в списке обращений', 'description' => 'Показывает заявителя, ответственного сотрудника и ожидание ответа в списке доступных обращений. По умолчанию у всех стандартных ролей, кроме клиента. Не открывает чужие диалоги и не разрешает переназначение.', 'roles' => array_values(array_diff([...array_column((require __DIR__.'/roles.php')['system'], 'slug'), 'owner'], ['client']))];

$permissions['notifications.receive.property_moderation'] = ['group' => 'Уведомления', 'name' => 'Уведомления модерации объектов', 'description' => 'Подписка на новые проверки и апелляции, подтверждение дубликатов, события продвижения и снижение доверия по объектам своего филиала. Получение всех филиалов включается отдельно. Учитываются активность сотрудника и закреплённые группы. Собственники и непосредственные участники продолжают получать свои события независимо от подписки. Не предоставляет права модерации.', 'roles_config' => 'property-moderation.moderator_roles'];
$permissions['notifications.receive.property_moderation.all_branches'] = ['group' => 'Уведомления', 'name' => 'Модерация: уведомления всех филиалов', 'description' => 'Расширяет подписку на уведомления модерации до всех филиалов, включая объекты без филиала. Требуется подписка «Уведомления модерации объектов». Проверка закреплённых групп сохраняется. Не открывает сами объекты и не разрешает модерацию.', 'roles_config' => 'property-moderation.global_moderator_roles'];

$permissions['locations.subject.default_retention'] = ['group' => 'Местоположение', 'name' => 'Общий срок хранения истории координат', 'description' => 'Плановая очистка удаляет старые координаты пользователей этой роли по общему сроку хранения, если у пользователя нет индивидуальных настроек отслеживания. Индивидуальный срок применяется независимо от этой настройки. По умолчанию включено для прежних отслеживаемых ролей. Не включает отслеживание и не даёт просмотра координат.', 'roles_config' => 'location_tracking.tracked_roles'];
$permissions['property_control.subject.report_filter'] = ['group' => 'Контроль объектов', 'name' => 'Сотрудник в фильтре отчёта контроля объектов', 'description' => 'Активные сотрудники этой роли доступны в фильтре ответственных отчёта контроля объектов. По умолчанию: служба безопасности. Это список для фильтрации уже доступного отчёта; право просмотра, доступ к объектам и назначение ответственных не меняются.', 'roles' => ['security']];

$permissions['locations.site.view'] = ['group' => 'Местоположение', 'name' => 'Карта сотрудников на сайте', 'description' => 'Открывает страницу карты сотрудников и её пункт меню. По умолчанию: администратор, суперадминистратор, РОП и директор филиала. Загрузка координат дополнительно требует права просмотра местоположения и области данных; само по себе право не открывает координаты.', 'roles' => ['admin', 'superadmin', 'owner', 'rop', 'branch_director']];

$permissions['properties.tags.create.site'] = ['group' => 'Недвижимость', 'name' => 'Создание тега из формы объекта', 'description' => 'Показывает форму добавления нового тега при редактировании объекта на сайте. Дополнительно требуется право изменения справочника тегов. По умолчанию: администратор, суперадминистратор и маркетолог. Выбор уже существующих тегов регулируется редактированием объекта.', 'roles' => ['admin', 'superadmin', 'owner', 'marketing']];

$permissions['leads.site.prefill_creator'] = ['group' => 'CRM', 'name' => 'Лид: подставлять автора в форме сайта', 'description' => 'В новой форме лида заранее выбирает текущего сотрудника ответственным. Выбор можно изменить в пределах доступных кандидатов. По умолчанию: агент и МОП. Не предоставляет прав назначения; серверная подстановка при пустом ответственном регулируется отдельно.', 'roles' => ['agent', 'mop']];
$permissions['deals.site.prefill_creator'] = ['group' => 'CRM', 'name' => 'Сделка: подставлять автора в форме сайта', 'description' => 'В новой форме сделки заранее выбирает текущего сотрудника ответственным. Выбор можно изменить в пределах доступных кандидатов. По умолчанию: агент и МОП. Не предоставляет прав назначения; серверная подстановка при пустом ответственном регулируется отдельно.', 'roles' => ['agent', 'mop']];
$permissions['bookings.site.lock_creator'] = ['group' => 'Показы', 'name' => 'Календарь показов: фиксировать автора ответственным', 'description' => 'В форме создания показа из календаря подставляет текущего сотрудника и блокирует выбор другого ответственного. По умолчанию: агент и МОП. Это ограничение интерфейса календаря; серверные права создания, изменения ответственного и доступ к клиенту проверяются отдельно.', 'roles' => ['agent', 'mop']];

foreach (['operator' => 'операторским', 'manager' => 'менеджерским'] as $report => $label) {
    $permissions['crm_reports.subject.'.$report] = ['group' => 'CRM', 'name' => 'Сотрудник в отчёте по '.$label.' показателям', 'description' => 'Включает сотрудников роли в соответствующий отчёт CRM. По умолчанию включено только для роли '.$report.'. Использует прежние показатели и формулы отчёта; область филиала и просмотр только себя определяются правами читателя. Не даёт права открывать отчёты.', 'roles' => [$report]];
}

$permissions['properties.site.client_prefill_self'] = ['group' => 'Недвижимость', 'name' => 'Клиент объекта: подставлять себя ответственным', 'description' => 'При редактировании объекта передаёт текущего сотрудника как ответственного по умолчанию в форму создания связанного клиента. Без настройки используется автор объекта. По умолчанию: агент и МОП. Не меняет существующего клиента и не даёт прав создания или назначения; проверки кандидатов сохраняются.', 'roles' => ['agent', 'mop']];

$commonProfileRoles = array_values(array_diff($profileRoles, ['accountant', 'security', 'external_agent']));
$permissions['messaging.site.view'] = ['group' => 'Чаты', 'name' => 'Страница чатов на сайте', 'description' => 'Открывает страницу чатов и её пункт меню профиля. По умолчанию доступна всем прежним ролям, кроме бухгалтера, службы безопасности и внешнего агента. Участие в переписке и действия с сообщениями проверяются отдельно; чужие разговоры не открывает.', 'roles' => $commonProfileRoles];
$permissions['favorites.site.view'] = ['group' => 'Личный профиль', 'name' => 'Страница избранного на сайте', 'description' => 'Открывает страницу собственных избранных объектов. По умолчанию доступна всем прежним ролям, кроме бухгалтера, службы безопасности и внешнего агента. Не открывает избранное других пользователей или закрытые объекты. Пункт меню включается отдельно.', 'roles' => $commonProfileRoles];
$permissions['favorites.site.menu'] = ['group' => 'Личный профиль', 'name' => 'Избранное в меню профиля', 'description' => 'Показывает пункт избранного при наличии доступа к его странице. По умолчанию: все прежние роли, кроме HR, бухгалтера, службы безопасности и внешнего агента. Само по себе не открывает страницу.', 'roles' => array_values(array_diff($commonProfileRoles, ['hr']))];
$permissions['wallet.site.view'] = ['group' => 'Личный профиль', 'name' => 'Страница кошелька на сайте', 'description' => 'Открывает существующую страницу-заготовку кошелька по прямому адресу. На странице пока нет финансовых операций. По умолчанию доступна прежним внутренним ролям, кроме бухгалтера и службы безопасности; клиент и внешний агент не имеют доступа. Не даёт доступа к платежам.', 'roles' => array_values(array_diff($commonProfileRoles, ['client']))];

foreach ([
    'verify' => ['Проверка награды РОП', ['admin', 'superadmin', 'rop', 'branch_director']],
    'approve' => ['Согласование награды', ['admin', 'superadmin', 'branch_director']],
    'issue' => ['Фактическая выдача награды', ['admin', 'superadmin']],
] as $action => [$name, $roles]) {
    $permissions['motivation.'.$action] = [
        'group' => 'Мотивация', 'name' => $name, 'description' => $name.' в разрешённой области. Не расширяет доступ к сотрудникам.',
        'roles' => $roles, 'sensitive' => true,
    ];
}

$permissions['property_reports.inventory.view'] = [
    'group' => 'Общие отчёты по недвижимости', 'name' => 'Статистика объявлений по статусам',
    'description' => 'Открывает сводку количества объявлений по филиалам, РОПам и группам, включая архивные группы и удалённые объявления. Требует чтения общих отчётов и их области данных. РОП ограничен закреплёнными группами, директор — своим филиалом. Не выдаёт контакты или финансовые данные.',
    'roles' => ['admin', 'superadmin', 'branch_director', 'rop'],
];

// Agent workspace uses an explicit peer-ranking grant; own KPI never implies peer access.
$ratingRoles = ['admin', 'superadmin', 'accountant', 'owner', 'branch_director', 'rop', 'mop', 'agent'];
foreach (['view' => 'Просмотр рейтинга агентов', 'details' => 'Расшифровка собственного вклада'] as $key => $label) {
    $permissions['agent_rating.'.$key] = ['group' => 'Рейтинг агентов', 'name' => $label, 'description' => 'Подтверждённый комиссионный вклад. Область просмотра проверяется отдельно.', 'roles' => $ratingRoles];
}
foreach (['all' => ['admin', 'superadmin', 'accountant', 'owner'], 'branch' => ['branch_director', 'rop', 'mop', 'agent'], 'group' => [], 'own' => []] as $scope => $roles) {
    $permissions['agent_rating.scope.'.$scope] = ['group' => 'Рейтинг агентов', 'name' => 'Область рейтинга: '.$scope, 'description' => 'Только агрегаты комиссионного вклада, без персональных выплат и контактов.', 'roles' => $roles, 'exclusive_group' => 'agent_rating.scope'];
}
foreach (['prepare' => 'Подготовка долей', 'confirm' => 'Подтверждение чужого вклада', 'correct' => 'Коррекция комиссии', 'close' => 'Закрытие месяца', 'reopen' => 'Новая версия закрытого месяца'] as $key => $label) {
    $permissions['agent_rating.'.$key] = ['group' => 'Рейтинг агентов', 'name' => $label, 'description' => 'Финансовый учёт рейтинга с журналом изменений. Подтверждение собственной сделки запрещено.', 'roles' => ['admin', 'superadmin', 'owner'], 'sensitive' => true];
}

$permissions['integrations.bigu.connect'] = [
    'group' => 'Интеграции', 'name' => 'Подключение своего аккаунта к Bigu',
    'description' => 'Выдача и использование отдельного ключа Bigu для публичного каталога и заявок на себя. Создание лидов дополнительно требует существующих прав CRM. Не открывает контакты собственников или чужих клиентов.',
    'roles' => ['agent', 'mop', 'external_agent'],
];

$permissions['properties.list.deposit_only'] = ['group' => 'Юридическое сопровождение', 'name' => 'Только залоги в списках', 'description' => 'Ограничивает все внутренние списки активными залогами.', 'roles' => ['lawyer']];
$permissions['properties.deposit.view'] = ['group'=>'Юридическое сопровождение', 'name'=>'Открытие карточки залога', 'description'=>'Просмотр карточки объекта в залоге без редактирования и закрытия продажи.', 'roles'=>['lawyer']];
$permissions['property_legal.view'] = ['group' => 'Юридическое сопровождение', 'name' => 'Просмотр сопровождения', 'description' => 'Этапы оформления доступных залогов и история действий.', 'roles' => ['lawyer', 'admin', 'superadmin', 'rop', 'branch_director', 'accountant', 'security']];
$permissions['property_legal.manage'] = ['group' => 'Юридическое сопровождение', 'name' => 'Ведение сопровождения', 'description' => 'Взять залог в работу и вести документы и нотариальное оформление. Не разрешает менять деньги или закрывать продажу.', 'roles' => ['lawyer', 'admin', 'superadmin']];
// A new system role must not inherit broad grants from generic staff defaults.
$lawyerPermissions = ['properties.deposit.view', 'properties.list.internal', 'properties.list.scope.all', 'properties.list.deposit_only', 'properties.reports.site', 'property_legal.view', 'property_legal.manage', 'profile.details.site', 'profile.security.site'];
foreach ($permissions as $key => &$definition) {
    if (isset($definition['roles'])) $definition['roles'] = array_values(array_diff($definition['roles'], ['lawyer']));
    if (in_array($key, $lawyerPermissions, true)) $definition['roles'][] = 'lawyer';
}
unset($definition);
$permissions['property_reports.cancelled_deposits.refund'] = ['group'=>'Общие отчёты по недвижимости', 'name'=>'Возврат отменённого залога', 'description'=>'Регистрация возврата и места хранения остатка в доступных отменах с историей. Бухгалтер и администраторы также могут уточнять валюту и подтверждать удержания в доход компании. Не меняет сделку или исходную сумму залога.', 'roles'=>['accountant','admin','superadmin'], 'sensitive'=>true];
$permissions['properties.deposit.custody'] = ['group'=>'Недвижимость', 'name'=>'Учёт держателей залога', 'description'=>'Просмотр формы сделки и изменение только распределения залога по держателям и примечания. Не меняет сумму залога, статус или условия продажи.', 'roles'=>['accountant','admin','superadmin'], 'sensitive'=>true];
$permissions['properties.closed.view']['roles'][] = 'accountant';
$permissions['properties.advertising.manage'] = [
    'group' => 'Недвижимость', 'name' => 'Оплата рекламы объявлений',
    'description' => 'Просмотр, регистрация и отмена платежей за рекламу с распределением дохода между компанией и агентами.',
    'roles' => ['accountant', 'admin', 'superadmin'], 'sensitive' => true,
];
$permissions['properties.sale.adjust_split'] = [
    'group' => 'Недвижимость', 'name' => 'Корректировка спорной продажи и дополнение аренды',
    'description' => 'Изменение долей компании и участников закрытой продажи без изменения комиссии и состава сотрудников. Дополнение старых аренд с сохранением дохода компании.',
    'roles' => ['accountant', 'admin', 'superadmin'], 'sensitive' => true,
];
return $permissions;
