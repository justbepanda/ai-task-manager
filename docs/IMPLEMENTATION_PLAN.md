# Implementation Plan — AI Tasks Manager

Дата: 2026-09-07  
Основа: `AGENTS.md` + операционный стиль `rbi2025` (Make + Docker Compose + Laravel).

## 0. Текущее состояние репозитория

| Есть | Нет |
|------|-----|
| Laravel 13 + Docker/Make (Phase 0) | IMAP sync, AI analysis, Inbox UI |
| Phase 1: enums, models, Project CRUD | Phases 2–8 |

**Конвенции rbi2025, которые сохраняем:**

- `Makefile` с `init-env`, `up`/`up-backend`, `down`, `composer-install`, `clear-cache`, `php`/`db` shells, `docker-exec` / `docker-compose-exec`
- Compose: `web` (nginx) + `php` + `db` + `redis` + `mailpit`
- Контейнеры: `${APP_NAME}-*`, сеть `${APP_NAME}-network`
- Workdir PHP: `/var/www`
- nginx → `php:9000`, root `/var/www/public`
- `.env` / `.env.example` подхватываются Make через `include`

**Отличия от rbi2025 (осознанные):**

| rbi2025 | ai-tasks-manager | Почему |
|---------|------------------|--------|
| Private image `docker.kelnik.pro/php/php-fpm:8.5` | Собственный `Dockerfile` на `php:8.4-fpm` | Нет доступа к private registry |
| MariaDB 10.5.8 | MySQL 8.4 | AGENTS.md: MySQL |
| RabbitMQ, Chromium, Node | Не в MVP | Не нужны для гипотезы |
| `QUEUE_CONNECTION=sync` | `redis` + сервисы `queue` / `scheduler` | AGENTS: Queue + Scheduler обязательны |
| Orchid + packages/* | Orchid admin только для MVP UI | Phase 7: Dashboard/Inbox/Projects/Actions |
| sync-db / rsync storage | Нет | Greenfield, нет remote dev DB |
| PHPUnit в `tests/backend` | PHPUnit в `tests/` | Стандарт Laravel 13 skeleton |

**Стек версий:**

- PHP **8.4** (8.5 отклонён: `ext-imap` больше не bundled в официальном образе; imap ставится через PECL)
- Laravel **13.x**
- Orchid Platform **^14.53**
- MySQL **8.4**
- Redis **7**
- nginx **1.27-alpine**
- LLM: **Hermes** → `LlmProvider` → **DeepSeek Flash** (`AI_PROVIDER=deepseek`; Gemini остаётся при `AI_PROVIDER=gemini`)

**Phase 0 — DONE:** Docker/Make подняты, `http://localhost` → 200, миграции и example-тесты ок.

---

## 1. Инфраструктура (сейчас)

```text
ai-tasks-manager/
├── Makefile
├── docker-compose.yml
├── Dockerfile                 # php-fpm 8.5 + ext (imap, redis, pdo_mysql, …)
├── docker/
│   ├── conf/nginx|php|mysql|ssl
│   ├── data/  (gitignored)
│   └── logs/  (gitignored)
├── .env.example               # APP, DB, Redis, Yandex IMAP, Gemini
├── AGENTS.md
├── docs/IMPLEMENTATION_PLAN.md
└── (Laravel app after create-project)
```

Make-команды (как rbi + полезные для MVP):

- `make install` / `make install-backend`
- `make up` / `make up-backend` / `make down`
- `make composer-install` / `make clear-cache`
- `make migrate` / `make test` / `make artisan CMD="..."`
- `make php` / `make db`
- `make queue` / `make scheduler` (поднять worker-сервисы)

---

## 2. Доменная модель (Phase 1+)

### Таблицы / модели

| Entity | Назначение |
|--------|------------|
| `users` | Пользователь системы (MVP: один, без жёсткой привязки) |
| `projects` | id, name, description, status, timestamps |
| `project_instructions` | Свободный текст инструкций для AI (отдельно от system prompt) |
| `project_matching_rules` | Детерминированные правила: emails, domains, subject patterns, technical sources, keywords (JSON columns / typed rows) |
| `conversations` | Логическая переписка + `agent_state` (сжатая память для Hermes) |
| `project_tasks` | Задачи проекта: Redmine/Jira key или email_thread; `messages.project_task_id` |
| `messages` | Нормализованное входящее сообщение (`source`, `external_id` unique, sender/`sender_role`, recipients/cc, subject, body, received_at, headers/metadata, classification, processing_status, project_id nullable, project_task_id, conversation_id, `ai_summary`, `agent_facts`) |
| `mail_filter_settings` | Singleton (id=1): глобальный чёрный список → classification=`ignored` |
| `message_raws` (опц.) | Сырые IMAP-данные / headers blob |
| `events` | Результат понимания: event_type, summary, confidence, message_id, project_id, payload |
| `manager_actions` | suggested_action, draft_reply, status (pending/approved/edited/rejected/completed), reason |
| `project_state_logs` | История изменений состояния проекта |
| `processing_logs` | Журнал пайплайна по message (для отладки решений) |
| `hypothesis_metric_events` | События метрик гипотезы §21 (`HypothesisMetricsRecorder`) |
| `client_companies` | Клиенты (компании): name, description, notes |
| `client_contacts` | Контакты клиента (ФИО, emails JSON, telegram, phone) → company |
| `executors` | Исполнители (сотрудники): ФИО, emails, is_active |
| `client_company_project` / `client_contact_project` / `executor_project` | M2M со справочниками |

### Enums (PHP backed / DB string)

- Classification: `client`, `technical`, `newsletter`, `personal`, `ignored`, `unknown`
- Message processing: `pending`, `classified`, `analyzed`, `applied`, `failed`, `needs_manual`
- Event types (MVP): `client_question`, `client_request`, `client_reported_bug`, `client_approved`, `client_rejected`, `task_created`, `task_updated`, `task_completed`, `technical_notification`, `information_only`
- ManagerAction type: `no_action`, `review`, `reply`, `follow_up`
- ManagerAction status: `pending`, `approved`, `edited`, `rejected`, `completed`
- Project status: `active`, `paused`, `archived`

---

## 3. Сервисы и интерфейсы

```text
App\Mail\Contracts\MailProvider
  └─ YandexMailProvider          # IMAP

App\Hermes\ProcessIncomingMessage               # full pipeline: tools → optional LLM → apply
App\Hermes\Contracts\HermesAgent
  └─ DefaultHermesAgent                          # context → LlmProvider → HermesProposal
App\Hermes\Contracts\LlmProvider
  └─ DeepSeekAiAnalyzer                          # текущий провайдер (AI_PROVIDER=deepseek)
  └─ GeminiAiAnalyzer                            # запасной (AI_PROVIDER=gemini)
  └─ FakeAiAnalyzer                              # tests
App\AI\Contracts\AiAnalyzer                      # deprecated alias of LlmProvider

App\AI\Services\BuildMessageContext
App\Domain\Conversations\UpdateConversationAgentMemory  # message.agent_facts + conversation.agent_state after Hermes
App\AI\Services\AnalysisResultValidator
App\AI\Services\AnalyzeMessage                   # Hermes propose → validate → Event

App\Domain\Classification\MessageClassifier      # rules-first (ignored → technical → …)
App\Domain\Classification\MailFilterMatcher      # global blacklist → classification=ignored
App\Domain\Mail\MailFilterSettingService         # Orchid save lines→arrays + addBlockedEmail
App\Domain\Projects\ProjectMatcher               # deterministic candidates (+ Redmine subject)
App\Domain\Events\ApplyProjectEventService       # Hermes не пишет в Project напрямую
App\Domain\ManagerActions\ManagerActionService   # approve/edit/reject/complete
App\Domain\Metrics\HypothesisMetricsRecorder
App\Domain\Clients\ClientCompanyService
App\Domain\Clients\ClientContactService
App\Domain\Executors\ExecutorService
```

DTO:

- `NormalizedIncomingMessage`
- `MessageContext` (письмо + диалог + project + instructions + recent events + candidate_projects)
- `HermesProposal` (context + raw payload)
- `StructuredAgentResult` / `AnalysisResult` (validated Hermes JSON fields)

Config:

- `config/mail_providers.php` — Yandex IMAP
- `config/ai.php` — provider, model, confidence thresholds
- `config/classification.php` — technical patterns, Redmine subject senders

---

## 3b. Архитектура Hermes (целевая)

```text
Message
 ↓
Hermes Agent
 ├── classification
 ├── project identification
 ├── context retrieval
 ├── event detection
 ├── manager participation decision
 └── draft generation
 ↓
Structured Agent Result
 ↓
Laravel validation
 ↓
Project State / Manager Action
```

```text
Hermes → LlmProvider → DeepSeek Flash
```

Hermes **может**: читать письмо, контекст, искать проекты, анализировать, предлагать state/draft/ManagerAction.  
Hermes **не может**: отправлять/удалять почту, писать критичные данные без валидации, выполнять произвольные команды.

На MVP: `ProcessIncomingMessage` — единая точка входа Hermes (classify/match tools → optional LLM → Laravel apply). Детерминированные правила экономят LLM (§17).

---

## 4. Jobs / pipeline

```text
SyncYandexMailJob
  → PersistMessage (idempotent by source+external_id)
  → ClassifyMessageJob  (= Hermes ProcessIncomingMessage)
        ├── tools: classification + project identification
        ├── context retrieval
        ├── [if needs LLM] HermesAgent::propose → validate → Event
        └── [else] hermes_llm_skipped
  → ApplyEventJob
  → ManagerAction (if requires_manager)
```

`AnalyzeMessageJob` остаётся для ручного повторного AI (карточка письма / bulk attach).

Scheduler: `SyncYandexMailJob` каждые N минут. Orchid: «Синхронизировать почту».

---

## 5. Фазы реализации

| Phase | Содержание | Статус |
|-------|------------|--------|
| 0 | Docker/Make + Laravel 13 scaffold + plan | **DONE** |
| 1 | Models, migrations, Project CRUD, instructions, matching rules | **DONE** |
| 2 | Yandex IMAP + Message sync + scheduler/queue | **DONE** |
| 3 | Classification + project candidates | **DONE** |
| 4 | Hermes + LlmProvider (Gemini) + validation | **DONE** (Hermes layer introduced) |
| 5 | Event + apply project state | **DONE** |
| 6 | ManagerAction + draft approve/edit/reject | **DONE** |
| 7 | Orchid admin: Dashboard, Inbox, Projects, Actions | **DONE** |
| 8 | Real mailbox + metrics | **DONE** (автоматизация) |
| 9 | Directories: Clients / Contacts / Executors | **DONE** |

### Phase 1 — DONE (кратко)

Enums, migrations/models (projects, instructions, matching rules, conversations, messages, events, manager_actions, processing_logs, analysis_corrections), `config/ai.php` + `config/mail_providers.php`, stub `AiAnalyzer`/`MailProvider` bindings, Project domain via services, feature tests.

### Phase 2 — DONE (кратко)

Native PHP IMAP (`YandexMailProvider` + `ImapMailbox` / `ImapMessageMapper`), idempotent `PersistIncomingMessage` (`source`+`external_id`), `mail_sync_states` cursor **per folder** (`provider`+`folder`; first run: newest 100 per folder), `listSyncFolders()` syncs all IMAP folders by default (user labels + Trash/Корзина; exclude spam/drafts/sent via `YANDEX_IMAP_FOLDER_EXCLUDE` with proper UTF7-IMAP→UTF-8 decode), mailbox names with comma/space are quoted on open, empty IMAP fetches are skipped (`SyncMailService`) / purged (`messages:purge-empty`), `SyncMailService` → `SyncYandexMailJob` / `mail:sync`, scheduler only when `mail_providers.sync_enabled` (`MAIL_SYNC_ENABLED`, default false); interval `sync_interval_minutes`, stub `ClassifyMessageJob`, `FakeMailProvider` + feature/unit tests. No webklex.

### Phase 3 — DONE (кратко)

Rules-first `MessageClassifier` + `ProjectMatcher` + orchestrator `ClassifyAndMatchMessage` (wired in `ClassifyMessageJob`). Order: **ignored** (global `MailFilterMatcher` / `mail_filter_settings`) → technical → newsletter → personal → client → unknown. Config `config/classification.php`. Processing logs `classified` / `project_matched`. `AnalyzeMessageJob` only for `client` (or `unknown` with project); skipped for technical/newsletter/personal/**ignored**. Feature/unit tests without IMAP/Gemini.

### Phase 4 — DONE (кратко)

`AiAnalyzer` (Gemini HTTP + `FakeAiAnalyzer`), `BuildMessageContext`, `AnalysisResultValidator`, orchestrator `AnalyzeMessage` → persist `Event` + message `ai_*` / `agent_facts` / `analyzed`, `UpdateConversationAgentMemory` → `conversations.agent_state`, `ProcessingLog` `ai_analyzed`, stub `ApplyEventJob`. AI never mutates Project state or sends mail. PHPUnit with Fake only (no live Gemini).

### Phase 5 — DONE (кратко)

`ApplyProjectEventService` applies Events via confidence thresholds (`config/ai.php`): high (≥ `auto_apply`) + `project_id` → update Project `last_event_*` / optional pause→active, write `project_state_logs`, set `event.applied_at` + message `applied`. Low/medium → skip project mutation, `needs_manual`, leave `applied_at` null. **Creates pending `ManagerAction`** when `requires_manager` or `suggested_action` ∈ reply/review/follow_up (idempotent per `event_id`). `ApplyEventJob` wired. Artisan `messages:reprocess` (`--reclassify-manual` after adding projects/rules) re-dispatches Classify / Analyze / Apply for stuck mail.

### Phase 6 — DONE (кратко)

`ManagerActionService` (approve / edit / reject / complete) with transition guards (`ValidationException`). Approve → `approved` + `final_reply` (draft copy if unset), `decided_at`; **does not send email**. Edit → `edited` + `analysis_corrections.draft_reply`. Reject → `rejected` + corrections for `suggested_action` / `requires_manager`. Complete → `completed` after manual handling. Feature tests for transitions.

### Phase 7 — DONE (кратко)

**Orchid Platform ^14.53** admin at `/admin` (`DASHBOARD_PREFIX`). UI language: **Russian** (`APP_LOCALE=ru`). Blade Project/ManagerAction UI **удалён** (no BC). Screens: `DashboardScreen`, `MessageList/View`, `MessageProjectAssignScreen` (`platform.messages.assign` — rules/`ProjectMatcher`), `MessageProjectAssignLlmScreen` (`platform.messages.assign-llm` — `SuggestUnassignedMessageAssignmentsWithLlm` + session `AssignmentBoardPlan`, attach via `BulkAttachMessagesToProject`), `ProjectList/Edit`, `ManagerActionList/View`, `MailFilterSettingEditScreen`, `AppSettingEditScreen` (`platform.settings` — Redmine auto-create + LLM auto-assign + confidence thresholds), ignored inbox (`platform.messages.ignored`) — thin UI, fat services (`ProjectService`, `MessageManualOverrideService`, `ManagerActionService`, `MailFilterSettingService`, `AppSettingService`, `AutoCreateProjectFromIncomingMail`, `AutoAssignProjectViaLlm`). Public `/` — empty welcome. Seeds: `AdminUserSeeder` (`developer@kelnik.ru` / `developer`), `MailFilterSettingSeeder`, `AppSettingSeeder` (auto-create/auto-assign **on** by default), optional `ProjectSeeder` / `DemoMailboxSeeder`. Makefile: `.PHONY` includes `artisan` (fixes clash with root `artisan` file), `make seed`, `make fresh-seed`. `APP_URL=http://localhost`, `HTTP_PORT=80`.

### Phase 8 — DONE (кратко)

**Автоматизировано:** таблица `hypothesis_metric_events` + `HypothesisMetricsRecorder` (wire в Persist / ClassifyAndMatch / AnalyzeMessage / ManagerActionService / MessageManualOverrideService); `HypothesisMetricsReport` + artisan `metrics:hypothesis-report` / `mailbox:evaluate`; Orchid Dashboard блок гипотезы + экран «Метрики гипотезы»; журнал обработки и `analysis_corrections` на `MessageViewScreen` (sanitize секретов); AI debug в `ProcessingLog` (`ai_response` truncated, `ai_model`); колонка `requires_manager` во входящих; миграция `mail_filter_settings` (`2026_09_08_000002`) + subjects→text (`000001`); `messages.sender_role` + `config/sender_roles.php`; `ImapMessageMapper` unwrap raw MIME/base64 (`messages:repair-bodies`).

**Ручная проверка на реальном ящике (не заменяется автотестами):** заполнить Yandex creds → `mail:sync --sync` → при необходимости `messages:reprocess` → `metrics:hypothesis-report` / `mailbox:evaluate` → менеджер проверяет корректность событий и draft в Orchid.

### Phase 9 — DONE (кратко)

Справочники **Клиенты** (`ClientCompany` + `ClientContact`) и **Исполнители** (`Executor`): миграции + pivots с `projects`, domain services, Orchid CRUD (RU), `ClientSeeder` / `ExecutorSeeder`, feature tests (attach contact→company sync, detach keeps company, executor attach, fullName, Orchid screens).

### Задачи как рабочее место

`project_tasks.workflow_status` — статус для менеджера (ответить / у специалиста / ждёт клиента / тестирование / закрыта), отдельно от статуса источника. Новое письмо новее `closed_at` снова открывает задачу. `tasks:organize` по уже импортированным письмам склеивает Redmine/Aspro/одинаковые темы, обновляет статус по последнему письму и дописывает `project_memory_facts`. В контекст Hermes входят письма задачи, память проекта и контакты.

---

## 6. Тестирование

- PHPUnit/Pest как в свежем Laravel 13 (предпочтительно Pest, если scaffold его ставит; иначе PHPUnit как rbi).
- Fake `MailProvider` + Fake `AiAnalyzer`.
- Изолированная SQLite in-memory для Feature-тестов.
- Обязательные сценарии — AGENTS §18.

---

## 7. Риски / явные отклонения

1. **Private PHP image недоступен** → свой Dockerfile (поведение контейнеров то же).
2. **Node/Vue pipeline rbi не копируем** → Orchid admin для MVP UI; публичный `/` пустой.
3. **Blade admin удалён в Phase 7** → Orchid `/admin` (no BC).
4. Текущий `LlmProvider` — DeepSeek (`AI_PROVIDER=deepseek`); Gemini остаётся при `AI_PROVIDER=gemini`.
5. Makefile: файл `artisan` конфликтовал с target → исправлено через `.PHONY` + `make artisan CMD=...`.

---

## 8. Definition of done для Phase 0

- [ ] `make install` поднимает web/php/db/redis
- [ ] Laravel 13 отвечает на `APP_URL`
- [ ] `make migrate` / `make test` работают
- [ ] В `.env.example` есть Yandex IMAP + Gemini placeholders
- [ ] Этот план в репозитории


## Доработка 17.11.2026: рабочее место вокруг задач

1. Проверить существующие workflow, Aspro-группировку, перенос писем и память проекта.
2. Главная — список задач с фильтрами и счётчиками статусов; диагностика и справочники — в сворачиваемое «Дополнительно».
3. Сохранить ручные привязки при повторной обработке, исключить влияние старого анализа на новый статус.
4. Telegram личного аккаунта: PHP MTProto адаптер, отдельная CLI авторизация, приём updates только выбранных чатов, нормализованный Message и общая очередь Hermes. Без отправки сообщений; сессия вне public.
5. Регрессионные тесты интерфейса, группировки и Telegram. Реальная авторизация требует API ID/API hash и кода владельца аккаунта.


Реализовано: главная со списком задач; свёрнутое дополнительное меню; предложения в карточке; перенос переписки/темы с сохранением ручной привязки и повторным анализом; защита хронологии; строгая валидация памяти. Добавлены TelegramChat, миграция, Orchid-экран, MTProto listener/CLI, очередь импорта и профиль Docker. Проверка на реальном Telegram ожидает настройки API ID/hash и входа владельца. Существующая база сохраняется, fresh-seed не требуется (сидеры не создают аккаунты или чаты пользователя).


Проверки 17.11.2026: регрессионные сценарии интерфейса/переноса/Telegram проходят; MTProto handler проверен валидатором SDK без авторизации. `composer audit --locked` выявил 11 предупреждений в 6 прежних пакетах: laravel/framework v13.30.1, league/commonmark 2.10.1, symfony/http-foundation/http-kernel/mime/routing v8.1.6. Версии этих пакетов совпадают с HEAD до доработки; среди добавленных зависимостей Telegram предупреждений нет. Обновление этих прежних пакетов требует отдельной проверки совместимости и здесь не выполнялось.


Подключение Telegram доступно в админке: API ID/hash → телефон → код → пароль 2FA. Параметры хранятся зашифрованными в приватном connection.enc; сессия общая с CLI/listener. Изменение подключения доступно владельцу.


Telegram: веб-авторизация запускает только CLI IPC worker (веб-fallback несовместим с Laravel front controller). Таймаут соединения 15 с, RPC 30 с, автоматическое ожидание FLOOD_WAIT выключено. Перед запросом кода выполняется проверка часов по HTTPS Date telegram.org; при расхождении >30 с ошибка показывается под телефоном. Диагностика 17.11 выявила отставание хоста ~75 с несмотря на статус NTP synchronized. Требуется привилегированная синхронизация часов хоста; проверки времени MTProto не отключать. Сессия при диагностике сохранена и восстановлена.


История Telegram: в админке доступна разовая загрузка последних 50/100 сообщений выбранного подключённого чата через ImportTelegramHistoryJob. Текст/подписи импортируются от старых к новым с reply/topic, без дубликатов, через общий анализ Hermes. Результат виден в таблице чатов после обновления. Job уникален на чат, без автоматических повторов при ограничениях Telegram; файлы не скачиваются.


«Разобрать» объединяет распределение: одна строка на цепочку (Conversation или ключ Redmine/Jira/Aspro), назначение целиком проекту и существующей/новой задаче через AssignMessageChain. Задачи другого проекта отклоняются на сервере. В главном меню одна точка входа; прежние адреса открывают единый экран. Карточка задачи показывает общую постраничную хронологию почты и Telegram: источник, направление, текст и AI-сводка.

## Telegram: обсуждения до задач (17.11.2026)

Пользователь явно разрешил передачу ограниченных пачек сообщений, недавних обсуждений и описаний задач текущему LLM-провайдеру. Импорт запускает отложенный уникальный job на чат. Hermes tool получает только пачку, недавний контекст чата и задачи вероятных проектов. Laravel проверяет полноту разбиения, уникальность IDs, границы чата/проекта и confidence; затем собирает Conversation и назначает ProjectTask. Неуверенные обсуждения — needs_manual, pending скрыты из «Разобрать». Ручные назначения сохраняются. При ошибках — ретраи, затем локальная временная группировка для ручного разбора. Команда пересборки обрабатывает ранее импортированную историю без ручных привязок.

Обработка непрерывного потока не ждёт паузы бесконечно: максимальное накопление пачки 180 секунд. Неподтверждённые ссылки модели на проекты/задачи не применяются; само корректно выделенное обсуждение сохраняется и направляется на проверку. Первая реальная пересборка: 95 сообщений объединены в 15 обсуждений; уверенность назначения 0.3–0.7, поэтому автоматические привязки не применялись. Ручная привязка сохранена отдельно.


## Аудит почтового распределения 17.11.2026

По явному запросу пользователя выполнен сброс 16 проектов и холодный replay последних 100 писем за 30.10–05.11. Сохранена полная SQL-копия, исходные данные совпали по SHA-256; остальные 2150 писем не участвовали. Добавлены ResetMailProjectAssignments, mail:replay-quality, тест сохранности и воспроизводимости, приватный отчёт/CSV. Результат: 20 правильных и 4 ошибочных назначения из 24; 33 пропуска назначения среди неигнорируемых, 43 ignored. Приоритет P1: общий алиас «поддержка» вызывает STAVNI → Tekta в ProjectMatcher и возможен в AutoCreateProjectFromIncomingMail; далее Jira project key, домены клиентов, повторный разбор старых цепочек, очистка Aspro до обрезки. Алгоритм во время контрольного прогона не менялся.


### Проверенные признаки почтового проекта

`config/mail_routing.php` хранит подтверждённые домены клиентов и ключи Jira отдельно от свободных ключевых слов. `ConfirmedMailProject` применяет их до слабых совпадений; создание проекта подчиняется настройке автосоздания и её порогу. Общие слова («поддержка», «сайт», «личный кабинет») не являются названиями/алиасами проекта при сопоставлении Redmine и объединении проектов.

`MailRoutingText` сворачивает пробелы до ограничения длины контекста LLM. После появления новых проектов/задач `RevisitUnassignedMail` повторно проверяет ограниченную пачку ранее нераспределённой почты детерминированными правилами, сохраняя ручные исправления. Уведомления Aspro сопоставляются с названиями задач трекеров только при единственном подходящем проекте. Неопределённые технические письма после неудачного автоназначения требуют ручного разбора. Доставка паролей с отдельной технической темой исключается из LLM-маршрутизации.

Регрессии: `tests/Feature/MailRoutingRegressionTest.php`. Качество на реальной почте проверяется повторением той же выборки через `mail:replay-quality`; наличие известных доменов/ключей в конфигурации нужно учитывать при интерпретации результата.

Контрольный прогон `2026-11-17-mail100-v2`: те же 100 писем, независимая исходная разметка 49 писем не изменена. Правильных назначений 49/49 (ранее 20/49), ошибок среди размеченных 0 (ранее 4). Назначено всего 52, игнорируется 44, needs_manual 5, без проекта среди неигнорируемых 4. Два уведомления Aspro привязаны после появления задач Redmine; эти дополнительные назначения не включены в независимую точность. Все шесть заявок Tekta получили review-действия. Контрольные хеши исходных писем/MIME совпали; сохранены 2250 писем и 96 Telegram-сообщений. 301 тест / 1153 проверки прошли. Это регрессионная выборка с добавленными подтверждёнными доменами/ключом Jira, не доказательство качества на новой почте. Частный HTML/CSV-отчёт находится в `storage/app/private/mail-replays/2026-11-17-mail100-v2/`.

18.11.2026 — проверка следующей сотни (`2026-11-18-next100`, offset=100), 16–30 октября, пересечений с первой выборкой нет. Алгоритм во время прогона не изменялся; проекты и память сохранены, SQL-копия сделана. Правильный проект у 37/42 независимо размеченных писем (88,1%), другой проект — 0, ошибочно ignored — 4 заявки RBI, без проекта — 1 письмо PEAK (LLM 0.85 < 0.90). При этом 2 из 37 писем с правильным проектом ошибочно стали newsletter из-за «не успел отписаться» в цитате и не попали в задачи/анализ. Найдены разделения цепочек STAVNI и испанского сайта на две задачи; автоответ об отпуске добавляет ручной разбор. Всего: 37 назначено, 52 ignored (47 регистраций, HH и 4 ложных игнора), 10 needs_manual, ошибок обработки 0. Сохранность всех 2346 исходных сообщений/MIME подтверждена. Целевые тесты выбора пачки и маршрутизации: 12 passed / 42 assertions. Приоритет следующих исправлений: формы RBI до blacklist, различение отказа от подписки и обычного глагола, объединение рабочих цепочек при разрыве headers; затем подтверждённый домен peak.ad и обработка автоответов. Приватный отчёт/CSV/разбор причин в `storage/app/private/mail-replays/2026-11-18-next100/`.

Исправления по второй сотне: распознавать ипотечные/объектные формы с доверенных доменов до blacklist; для newsletter проверять признаки подписки и последний ответ; автоответы сохранять без ручного разбора. `MatchEmailDiscussion` связывает ответы с разорванными RFC-заголовками через единственную существующую email-задачу при совпадении темы, внешнего участника, владельца и интервала до 30 дней. Разные проекты, ручные решения и неоднозначные кандидаты не объединяются. В «Разобрать» такие письма показываются общей задачей, RFC Conversation остаются исходными. Подтверждённый домен peak.ad добавлен отдельно от confidence LLM. Для повторного опыта `mail:replay-quality --reset-selected` очищает только производные результаты выбранной пачки (требуется SQL backup), не сбрасывает проекты/остальные сообщения, отклоняет ручные исправления и locked-задачи. После проверки этой сотни — следующая сотня offset=200; при новых подтверждённых ошибках исправить и повторить текущую пачку до перехода далее.


Догрузка архива использует уже обработанную почту как известный контекст; необработанные будущие письма текущей пачки по-прежнему скрыты. Восстановление обсуждения ищет единственную совместимую задачу в окне ±30 дней, поэтому старый импорт не создаёт дубль более нового известного обсуждения. У внутренней пересылки учитывается исходный автор из заголовка пересланного письма, а не произвольные адреса подписи. Известный внешний ключ задачи имеет приоритет над слабыми проектными признаками. Для Redmine без темы номер берётся из структурированного тела; при потерянном отправителе дополнительно требуются доверенный host (`mail_routing.redmine_hosts`), существующий тикет и совпавшее название. Исходные sender/subject/headers не подменяются. Рабочий дайджест Jira с упоминаниями остаётся technical; продуктовые/маркетинговые дайджесты с подтверждёнными признаками подписки — newsletter.

Итог исправлений 18.11.2026: повтор второй сотни `2026-11-18-next100-v3` прошёл независимые проверки — 42/42 проекта, 20 заявок с действиями, newsletter/ignored без задач, все пять проверяемых цепочек объединены, 8 писем needs_manual, исходные данные сохранены. Промежуточный повтор выявил потерю настоящей пересланной рассылки при strip_tags URL в угловых скобках; исправление подтверждено новым полным прогоном.

После успешного повтора обработана новая сотня offset=200 (14–16 октября). Найдены повреждённое уведомление Redmine #96551 без From/Subject и разделение внутренней пересылки STAVNI с ответом клиента. Исправлены восстановление известного тикета, приоритет внешнего ключа, заголовок исходного автора пересылки и использование уже обработанного контекста при догрузке архива. Полный повтор `2026-11-18-next300-v2` прошёл: 83/83 проектных метки, 28 заявок с действиями, 11 проверяемых групп цепочек, ошибок обработки 0, 7 писем needs_manual. Предварительный класс newsletter для Jira-дайджеста 2026 уточнён вручную до technical по исходному содержимому (рабочие упоминания/комментарии, не маркетинг); исходная версия меток и причина изменения сохранены, все 83 проектные метки неизменны. Критерии дополнительно проверяют отсутствие задач/действий у newsletter/ignored и наличие действий по заявкам. Полный набор: 319 tests / 1204 assertions. Во время финального прогона версия алгоритма не менялась, контрольные хеши сохранены. Сохранены 2250 писем и 96 Telegram-сообщений, queue/scheduler возобновлены, очередь пуста. Приватные HTML/CSV и validation.json находятся в папках обоих успешных прогонов.


Проверка пачки №301–400: правила `classification.system_notifications` описывают точные системные шаблоны (домен + тема + маркер тела); уведомление Figma `Your seat type has changed` не создаёт задачу или действие. Весь домен Figma не блокируется — комментарии по рабочим макетам продолжают обрабатываться. На исходящей HTTP-границе DeepSeek/Gemini `SensitiveDataSanitizer::redactPrompt` маскирует явные пароли/токены в промптах, включая JSON-контекст и цитаты; оригинальные письма и MIME не меняются. HTTP fake проверяет отсутствие секретных значений в запросах обоих провайдеров. Перед независимой разметкой нужно сверять смысл письма с текущими пользовательскими фильтрами; намеренно исключённые согласия портала, регистрации и заблокированный календарь не считать потерянными заявками. Реальные site_lead по-прежнему распознаются до noreply-blacklist. Предварительные версии меток и причины уточнений сохранять в приватном отчёте; не менять рабочие метки под ответы LLM.

Пачка №301–400 (12–14 октября), 18.11.2026: `2026-11-18-next400` выявила 3 лишние задачи Figma из шаблона смены типа лицензии. До отправки контекста обнаружен пароль в цитате письма 1874; добавлено маскирование на HTTP-границе DeepSeek/Gemini. Исходная предварительная разметка уточнена по действующей политике: квартирные подтверждения 1838/1839 и календарь 1953 намеренно игнорируются; версии меток и причины сохранены, пользовательские фильтры не менялись.

Полный повтор `2026-11-18-next400-v2`: validation passed, 58/58 независимо проверяемых проектов, все 16 групп цепочек объединены, 14/14 заявок с действиями. Назначено всего 63 письма, 18 ignored, 1 newsletter, 18 needs_manual (8 цепочек). Figma-задачи удалены выборочным сбросом и не создаются вновь; комментарии Figma не блокируются. Ошибок обработки 0; исходные 2346 сообщений/MIME и фильтры сохранены. Проверка реального пароля: 1 явное значение, 0 значений в подготовленном внешнем контексте. Версия алгоритма в финальном прогоне неизменна; хеши и политика фильтров сохранены в приватной папке. Полный набор 324 tests / 1215 assertions, включая HTTP fake обоих LLM-провайдеров. Queue/scheduler возобновлены, очередь пуста. Отчёт/CSV/validation/проверка приватности: `storage/app/private/mail-replays/2026-11-18-next400-v2/`.


Пачка №401–500: `classification.newsletter_precedence_domains` задаёт проверенные домены, с которых приходят и реклама, и технические письма (Aspro). При наличии признаков подписки маркетинг получает newsletter до общего technical_sender; сообщения с внешним ключом задачи или доверенными рабочими ссылками Redmine/Jira сохраняют technical. Для остальных технических источников прежний приоритет сохранён. Newsletter/personal/ignored не проходят автоматическую LLM-маршрутизацию проекта, поиск людей и автоматическое создание задач; похожий номер тикета в теме не отменяет исключение. Регрессии — `MailMarketingRoutingTest`. В реальном replay дополнительно проверяется конкретный внешний ключ задачи, не только проект и совпадение task_id внутри цепочки.


Итог пачки №401–500 (8–12 октября), `2026-11-18-next500-v2`: полный повтор прошёл, все 73 независимые проектные метки сохранены и подтверждены, проверены 27 внешних ключей Redmine/Jira и 9 групп цепочек. Исправлены два рекламных письма Aspro, ранее ошибочно technical/needs_manual; оба теперь newsletter без LLM-маршрутизации, задач и действий. Все 41 заявки получили действия менеджера. Итого: 73 applied, 17 ignored, 2 newsletter, 8 needs_manual (6 цепочек), ошибок обработки 0. Рабочая сводка Jira сохранена как technical. Полный набор: 330 tests / 1231 assertions; версия алгоритма не менялась в финальном прогоне. Исходные 2346 сообщений/MIME и политика фильтров неизменны, queue/scheduler возобновлены, очередь пуста. HTML/CSV/validation/проверка отсутствия LLM-маршрутизации рекламы сохранены в приватной папке прогона.


Пачка №501–600: подтверждённое пространство Jira SCRUM на kelnik.atlassian.net относится к «Планоплан.квартира»; jira_hosts ограничивает правило доверенным сервером, Re/Fwd снимаются до сопоставления. Активные действия объединяются прежде всего по project_task_id, затем по conversation_id; явно разделённые задачи одной переписки сохраняют собственные действия. Информационное обновление также устраняет старые дубли, оставляя последнее pending. Регрессии: MailSixthBatchFixesTest.

Пачка №501–600, 18.11.2026: baseline выявил потерянную явную привязку SCRUM-182 и дубли pending у задач Jira/Aspro. Полный повтор 2026-11-18-next600-v2 на тех же IDs после выборочного сброса: validation passed, 58/58 подтверждённых проектов, 25/25 site_lead с действиями, 24 проверки внешних ключей и 8 групп цепочек пройдены. 58 applied, 22 ignored, 20 needs_manual в 9 цепочках без подтверждённого проекта; ошибок обработки 0, дубли pending в проверяемых задачах отсутствуют. Все 2346 исходных сообщений/MIME сохранены (2250 почта + 96 Telegram), фильтры не менялись; хеши алгоритма совпали до/после. Полный набор 335 tests / 1247 assertions. Queue/scheduler возобновлены, перед запуском jobs=0. SQL-резервные копии, независимые метки, baseline и финальный HTML/CSV сохранены в storage/app/private/mail-replays/. Следующая пачка: offset=600, №601–700.

Пачка №601–700, 18.11.2026, 2026-11-18-rest700 (5–6 октября): по уточнению пользователя проверена только следующая сотня; контроллер проверки всего остатка остановлен до запуска №701. Полный прогон без новых ошибок: validation passed, 54/54 независимо подтверждённых проектов; все 28 внешних ключей, 11 групп цепочек, 3 Redmine «Обратная связь» и 20 заявок с действиями проверены. Три обращения о неисправностях Tekta распознаны client с действиями, две маркетинговые рассылки — newsletter без задач/действий. Всего 54 applied, 33 ignored, 2 newsletter, 11 needs_manual в 4 цепочках (новый Apex/Mirabad и три темы Aspro без подтверждённого проекта). Для Apex модель предложила новый проект с confidence 0.55 при пороге 0.90; порог не понижался. Алгоритм не менялся, повтор не потребовался. Контрольные регрессии: 20 tests / 53 assertions. Все 2346 исходных сообщений/MIME, фильтры и Telegram сохранены; jobs=0 перед возобновлением queue/scheduler. Резервная копия: 2026-11-18-before-remaining.sql. Отчёт/CSV/validation/verification в приватной папке прогона. Следующая ещё не проверенная пачка: offset=700, №701–800.


Пачки №701–900: MailRoutingText::projectLinkTitles читает URL-кодированное имя Figma-документа (file/design/proto), только на figma.com/www.figma.com; query-параметры не используются, алиасы сопоставляются по границам слов. Используется в Aspro-кандидатах существующих проектов. Сводка Jira без внешнего ключа в теме получает проект по единственному пространству рабочих /browse/KEY-id ссылок: отправитель и host ссылок должны совпадать и входить в mail_routing.jira_hosts. Смешанные/неизвестные пространства не дают привязки; явный тикет в теме имеет приоритет над перекрёстными ссылками. Сводка нескольких тикетов не превращается в одну из этих задач и не создаёт email_thread (technical). Регрессии MailEighthNinthBatchFixesTest.

24.11.2026, проверка №701–900: первая сотня 2026-11-24-next800 прошла с первого раза — 84/84 проектов, 47/47 заявок, 35 внешних ключей и 11 групп цепочек. Во второй сотне 2026-11-24-next900 обнаружены два пропуска проекта: письмо 511 с кодированным именем Figma-прототипа и рабочая сводка Jira 515 (36 ссылок только GIG). Исправлены извлечение имён документов Figma и сопоставление единственного пространства известного Jira-сервера. Изначальная разметка ошибочно требовала отдельную задачу для многозадачной сводки: уточнён только requires_task=false, проект Гигаплан и technical сохранены; первая версия меток и обоснование доступны в label-corrections.json. Сводка не прикрепляется первому тикету.
Полный повтор тех же №801–900: 2026-11-24-next900-v2, validation passed, 81/81 проектов; код не менялся в ходе финального повтора. Все 84 проекта первой сотни также проверены новым matcher в режиме только чтения, без расхождений. Итого за 200: 165/165 подтверждённых проектов, 76/76 заявок с действиями, 25 групп цепочек, 5 независимых сообщений о неисправностях Tekta с отдельными задачами и действиями. Классы: technical 92, client 5, site_lead 76, ignored 25, newsletter 2. Для разбора 9 писем в 6 цепочках, включая одну сводку Jira с известным проектом и несколькими тикетами. Ошибок обработки 0, дубли pending не обнаружены. Полный набор 343 tests / 1267 assertions. Исходные 2346 сообщений/MIME и фильтры сохранены, Telegram не менялся; queue/scheduler возобновлены. Общий отчёт и UTF-8 текст в storage/app/private/mail-replays/2026-11-24-next200-report/; HTML каждой пачки в её папке. Для Windows подготовлены идентичные экспорты с проверкой SHA-256. Проверка остановлена после №900; следующая пачка offset=900, №901–1000.


Пачка №901–1000: подтверждённое пространство Jira в теме (или единственное пространство в сводке доверенного Jira-сервера) имеет приоритет над доменами сайтов в теле. Ссылки на тестовые и демонстрационные клиентские сайты не меняют владельца Jira-задачи. Проверки: MailTenthBatchFixesTest; обычная почта по-прежнему сопоставляется по своему домену.


Aspro: tenant.aspro.cloud/aspro.ru — общая площадка команды, её имя не является клиентским проектом. AutoAssignProjectViaLlm отклоняет существующий или предложенный проект, совпадающий с именем tenant, если вне служебной ссылки нет независимого названия проекта/бренда. Confidence не обходит проверку. Query-параметры ссылки не считаются отдельным подтверждением. Проверки AsproTenantRoutingTest охватывают отказ при confidence=0.99, запрет создания по tenant, сохранение явного бренда и других клиентских проектов.

24.11.2026, №901–1100: baseline первой сотни 2026-11-24-next1000 выявил два неверных назначения GIG-160 (681/682) в STAVNI по домену тестового сайта. Приоритет Jira-пространства исправлен. В повторе v2 обнаружена неподтверждённая привязка Aspro-задачи «Исправление тех. ошибок» к Планоплан.квартира по общему tenant planoplan.aspro.cloud (494, confidence 0.9). Добавлены предупреждение в LLM-инструкцию и независимая проверка Laravel до создания/назначения проекта; отдельные тесты отклоняют такое решение даже при confidence 0.99. Проектные метки не менялись; добавлена отрицательная проверка 494 с сохранением предыдущей версии и обоснованием.
Ошибочная Aspro-привязка распространилась на 14 сообщений, включая шесть ранее обработанных (530,531,567,573,1934,1935). По SQL-копии до пачки подтверждено, что у всех 14 проект был null. Автоматические результаты сброшены с защитой ручных правок, память/сводки STAVNI и Планоплан.квартира восстановлены из копии. Шесть старых сообщений повторно обработаны отдельно с изоляцией необработанной почты и сохранением оригиналов; все остались needs_manual без проекта, собраны в одну задачу. Исправление памяти обоих проектов сверено с исходной копией.
Полный повтор первой сотни 2026-11-24-next1000-v3: 59/59 проектов, 12/12 заявок, 18 needs_manual. После него проверены 2026-11-24-next1100: 84/84 проектов, 31/31 заявок, 2 needs_manual. Дополнительная общая проверка 200 писем: validation passed; 143/143 подтверждённых проектов, 43/43 заявок с действиями, 91 проверка внешних ключей, 13 Redmine «Обратная связь» с действиями, 33 независимые группы цепочек с учётом границ пачек. Шесть сообщений о неисправностях Tekta получили отдельные задачи и действия. Остались 20 писем в 6 уникальных цепочках; цепочка документов пересекает границу сотен и посчитана один раз. Классы: technical 114, client 6, site_lead 43, ignored 36, newsletter 1. Ошибок обработки и дублей pending не обнаружено.
Полный набор 351 tests / 1291 assertions. Версия кода не менялась в финальных прогонах, исходные 2346 сообщений/MIME и фильтры сохранены; Telegram не менялся. До возобновления очередь jobs=0; queue/scheduler возобновлены. Общий HTML, UTF-8 текст, combined validation, state-verification и verification: storage/app/private/mail-replays/2026-11-24-next901-1100-report/. Windows-экспорты проверены на читаемость и совпадение SHA-256. Следующая пачка offset=1100, №1101–1200.


24.11.2026, №1101–1300: обе сотни проверены повторно после исправлений. 132/132 подтверждённых проектов, 71/71 заявок с действиями, 23 группы цепочек; 19 писем в 10 цепочках оставлены для разбора. Исправлены лишние задачи из согласий тестовой формы и подтверждения Planerka, восстановлено определение PEAK по независимо подтверждённой истории контакта, объединены одинаковые короткие календарные обновления одного звонка (окно 10 минут). Добавлены Re[2], исключение демонстрационных URL из признаков владельца, определение владельца жилого комплекса по истории задач и редактирование пар доступов перед LLM. Подтверждённая история контакта применяется только при отсутствии текущих кандидатов, единственном проекте и как минимум двух независимых диалогах; собственная почта и ручные исправления защищены. Юридическая цепочка сохранена рабочей без ложного STAVNI. В метках RBI сайт 2025 оставлен самостоятельным проектом. 364 tests / 1330 assertions; исходные 2346 сообщений и фильтры сохранены. Отчёт: storage/app/private/mail-replays/2026-11-24-next1101-1300-report/. Следующая пачка offset=1300.


Почтовые продолжения Aspro: MatchAsproChatDiscussion распознаёт только служебную оболочку chat@aspro.cloud / notifications@aspro.cloud «Новое сообщение в чате Аспро.Cloud». Текущий проект и ручные исправления имеют приоритет. Короткое подтверждение/уточнение сопоставляется с единственной задачей явно идентифицированного сообщения того же пользователя, автора и tenant за предыдущие две минуты. Вывод по короткому ответу не становится новым якорем; окно не продлевается. Разные контексты, заблокированные задачи и содержательные новые запросы не объединяются. Техническое сообщение с явным проектом служит началом email_thread; исходные письма не переписываются. ProjectMatcher использует этот контекст только при отсутствии текущих кандидатов. Регрессии MailAsproChatContinuationTest проверяют продолжения/пустую оболочку вложения, разные tenant и авторов, временное окно, несколько задач, явный проект, подменённого отправителя, разных пользователей, новый запрос и ручную защиту.

MatchSiteLeadNotification: пары RBI noreply@rbi.ru (обратный звонок, бронь, ипотека) сопоставляются по одному проекту/пользователю, типу формы, нормализованным телефону и имени. Нужны разные подтверждённые форматы (числовая запись формы с датой/кодом/IP и читаемая ФИО/Телефон), время доставки ±3 минуты; если обе копии содержат время события, оно должно совпасть точно. Один формат допускается только один раз на задачу. Неоднозначные несколько задач, ручные исправления и locked защищены. CRLF/LF нормализуются только в памяти. Регрессии SiteLeadNotificationPairTest; исходные payload не меняются.

24.11.2026, №1301–1500: 137/137 подтверждённых проектов, 61 уведомление / 35 задач заявок с действиями, 26 пар дублей, 59 групп цепочек. Остались 21 писем в 11 цепочках. Baseline первой сотни выявил потерю задачи и контекста в четырёх уведомлениях Aspro 386–389. Добавлено ограниченное сопоставление коротких продолжений; промежуточный повтор остановлен для уточнения реального chat@aspro.cloud, дополнительно устранены дубли пар уведомлений заявок, затем выполнен полный повтор 2026-11-24-next1400-v4. Вторая сотня 2026-11-24-next1500 прошла на той же версии. 378 tests / 1370 assertions; оригиналы 2346 сообщений и фильтры сохранены. Общий отчёт: storage/app/private/mail-replays/2026-11-24-next1301-1500-report/. Следующий offset=1500.

Уточнение разбора №1301–1500: 20 писем без подтверждённого проекта и одно календарное 331 с известными Tekta/задачей, no_action и confidence=0.55. У него сохранён консервативный needs_manual; это не пропуск проекта и не созданное действие. Перед возобновлением jobs=0; queue/scheduler запущены.

27.11.2026: страницы проекта и задачи перестроены под менеджера. Проект: обзор со счётчиками всех задач, три текущих действия с пагинацией, приоритетные задачи (активные с pending-действиями, ответ, тестирование, ожидания, закрытые последними), 20 задач на странице. Настройки, память, команда и исходные события — в закрытых разделах. Задача: статус/ответственные/последнее событие, смена статуса одной кнопкой через ProjectTaskService, действия, общая история почты и Telegram от новых к старым с раскрываемым полным текстом и пагинацией. Новая задача из проекта получает проект автоматически. Сохранение статуса/людей/настроек и операции памяти возвращают в карточку; fact ID валидируется из Request и ограничен текущим проектом. Добавлены ManagerWorkspaceTest и обновлена проверка порядка истории. Страницы рабочей базы отрисованы read-only с HTTP 200; визуально проверены SSR-снимки 1440 и 540 px. Почтовое распределение и исходные сообщения не изменялись.

Дополнительно: список проектов показывает общее число задач и отдельные ссылки-счётчики ответа/тестирования; в списке задач убраны ID и источник из основной таблицы, статус стоит перед ответственным. Верхние действия показывают суть события и дату, причины/черновик раскрываются. Пагинация на русском, с якорями к разделам; разные параметры для действий/задач сохраняют состояние списка. Полный набор проверок: 383 теста; функциональные сценарии охватывают порядок блоков, свежую историю, безопасный вывод текста, статусы, настройки/память и предвыбор проекта.

27.11.2026: таблицы получили общие правила nowrap для имён, дат, идентификаторов и коротких значений, нормальный перенос предложений и сохранение абзацев body. Широкие таблицы прокручиваются горизонтально. AdminTag выводит экранированные цельные цветные теги с полным title; длинные значения сокращаются визуально, ссылки сохранены. Списки задач/проектов/событий/действий сгруппированы в контекстные строки с тегами; inbox использует тот же компонент. Главная: режим attention по умолчанию (ответ/тестирование/ожидающее решение), all и unassigned, scoped-счётчики и ссылки с сохранением проекта/источника, фильтры свёрнуты без активных условий. Добавлена latestMessage relation с выбором по received_at и id, eager loading исключает запрос на каждую строку. Новые ManagerTablesAndDashboardTest: фокус, исключение закрытых задач без решений, выбор проекта/счётчики, unassigned, актуальный контекст, escaping, сохранение маршрута фильтра. 388 tests / 1419 assertions; реальные GET семи экранов HTTP 200. SSR-снимки 1440/540 px проверены, ширина документа не превышает экран, теги computed nowrap/normal. Версия CSS обновлена для обхода старого browser cache. Данные почты и статусы задач не менялись.

27.11.2026: карточка действия менеджера переработана на примере /admin/manager-actions/923. Вверху суть события/причина внимания, статус и теги-ссылки проекта, задачи, менеджера и сообщения. Для review без draft редактор ответа свёрнут; reply показывает один редактор даже без сгенерированного текста. Общий editor form.draft_reply вместо параллельных draft/final; legacy form.final_reply сохранён для API-совместимости. Подтверждение фиксирует фактически отредактированный текст через ManagerActionService (с correction), заметки сохраняются/очищаются, edit/complete не теряют правки. Пустой editor не подтверждает скрыто старый draft. Completed/rejected — read-only результат, approved — фиксация результата обработки и завершение, навигация к следующему pending. Исходное сообщение и служебные данные ниже, полный текст раскрывается и экранируется. POST возвращает в карточку по named route. Состояния и переходы проверяет существующий service; автоматической отправки сообщений нет. 395 tests / 1459 assertions. Реальная карточка 923: GET 200, её атрибуты до/после read-only проверки совпадают; pending не изменён. SSR проверен на 1440 и 540 px.
