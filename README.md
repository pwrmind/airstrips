# airstrips

**Мультидоменный агрегатор лендингов на чистом PHP без зависимостей.**

Один `index.php` принимает трафик с любого количества доменов, определяет нужный лендинг («полосу», *strip*) по заголовку `HTTP_HOST` и отдаёт его. Все заявки (лиды) сохраняются через **Event Sourcing** в файл `data/events.jsonl`, а CRM-дашборд позволяет управлять полосами, лидами и смотреть поток событий.

## Архитектура

Проект собран из трёх подходов:

| Слой | Основан на | Что даёт |
|---|---|---|
| Каркас | `SingleFileApproach` | Один файл `index.php`, ADR-срезы, встроенный CI (`--run-ci`) |
| Домен и хранилище | `DataGator` | Event Sourcing: `DomainEvent`, `FileEventStore` (JSONL + `LOCK_EX`), `LeadAggregate`; события `LeadCreated` и `LeadStatusUpdated` |
| UI | `DataGatorV2` | CRM-дашборд на Alpine.js + Bootstrap 5 с вкладками «Лиды», «Полосы (Лендинги)», «События» |

Дополнительно в `src/` лежит PSR-4-подобная структура классов (`App\...`) с автозагрузчиком `src/autoload.php` — рефакторинг того же домена без Composer.

## Структура проекта

```text
airstrips/
├── .htaccess               # front controller + запрет доступа к data/ и config.*.php
├── index.php               # всё приложение: домен, срезы, роутер, CI
├── config.example.php      # конфигурация (копируется в config.local.php)
├── src/                    # классы App\* (Domain / Infrastructure / Slices / Support)
│   └── autoload.php        # автозагрузчик без composer
├── views/                  # шаблоны (phtml): layouts, CRM, лендинги
│   └── strips/default.phtml
├── DOCS/                   # требования и дизайн-заметки
└── data/                   # создаётся автоматически:
    ├── events.jsonl        # Event Store
    └── strips.json         # реестр лендингов
```

## Требования

- PHP ≥ 8.1
- Apache с `mod_rewrite` **или** встроенный сервер PHP для разработки
- Никаких внешних зависимостей; Composer не требуется

## Быстрый старт

```bash
# 1. Конфигурация
cp config.example.php config.local.php
# при необходимости отредактируйте admin_hosts и crm_password

# 2. Запуск dev-сервера
php -S localhost:8000 index.php
```

- **CRM:** откройте `http://localhost:8000/` — хосты из `admin_hosts` (`localhost`, `127.0.0.1`, `admin.airstrips.local`) показывают экран входа. Пароль по умолчанию: `admin123`.
- **Лендинги:** добавьте полосу в дашборде («Полосы»), укажите домен — и она начнёт резолвиться по `Host`. Для быстрого просмотра без правки файла `hosts` используйте кнопку **«Открыть» (Preview)** — она рендерит конкретный strip по параметру `preview_id` на любом хосте.

### Продакшн (shared hosting / VPS)

Весь трафик со всех доменов направляется на один каталог (A/CNAME-записи или wildcard `*.ваш-домен.ru`), а `.htaccess` прогоняет всё через `index.php`:

```apache
RewriteEngine On
RewriteRule ^(data)/ - [F,L]
RewriteRule ^config\..*\.php$ - [F,L]
RewriteCond %{REQUEST_FILENAME} -f
RewriteRule ^ - [L]
RewriteRule ^ index.php [QSA,L]
```

Убедитесь, что каталог `data/` доступен на запись.

## Конфигурация (`config.local.php`)

| Ключ | Описание |
|---|---|
| `admin_hosts` | Массив хостов, на которых открывается CRM-дашборд |
| `crm_password` | Пароль для входа в CRM |
| `data_dir` | Папка для `events.jsonl` и `strips.json` (должна быть writable) |
| `default_template` | Шаблон лендинга по умолчанию (`views/landing_{name}.phtml`) |

## Маршруты (параметр `?action=`)

Публичный контур (обычные домены):

| Действие | Описание |
|---|---|
| *(пусто)* / `landing_page` | Рендер лендинга, привязанного к домену |
| `submit_lead` | Отправка заявки → событие `LeadCreated` |

Админ-контур (хосты из `admin_hosts`, авторизация + CSRF):

| Действие | Описание |
|---|---|
| `crm_login` / `crm_logout` | Вход и выход из CRM |
| `crm_dashboard` | Дашборд (Alpine.js + Bootstrap 5) |
| `api_dashboard` | JSON API дашборда |
| `strip_save` / `strip_delete` | Создание/редактирование и удаление полос |
| `lead_status_update` | Смена статуса лида (`NEW`, `PROCESSED`, `REJECTED`, `SPAM`) → событие `LeadStatusUpdated` |

Полоса со статусом `DRAFT` не отдаётся по домену — только через Preview.

## Тесты (встроенный CI)

Самопроверка без внешних инструментов: нормализация доменов, резолв полос по домену, отправка лида, смена статуса, CSRF:

```bash
php index.php --run-ci
```

## Модель данных

- **`data/strips.json`** — реестр лендингов: `{ id, domain, title, template, status }`. Домены нормализуются (lowercase, без `www.` и порта).
- **`data/events.jsonl`** — append-only журнал событий (по одному JSON на строку, запись под `LOCK_EX`). Агрегат `LeadAggregate` восстанавливает состояние лида из потока событий.

## Лицензия

Лицензия не указана.
