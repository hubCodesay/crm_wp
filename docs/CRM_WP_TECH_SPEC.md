# CRM_WP: Технічне ТЗ та Архітектура

## 1. Мета продукту
CRM_WP - окремий плагін для WordPress з глибокою інтеграцією WooCommerce для:
- централізованого управління клієнтами, замовленнями, лідами, задачами;
- контролю повторних продажів, підтримки, комунікацій та автоматизацій;
- надання адмінам єдиного інтерфейсу для аналітики, імпорту/експорту, аудит-логів.

## 2. Сценарії (E2E)
1. Нове Woo-замовлення -> синхронізація контакту -> створення activity події.
2. Лід створюється вручну або webhook -> призначення менеджера -> задача з дедлайном.
3. Менеджер переводить лід між етапами pipeline (kanban).
4. Закрита угода (won/lost) -> запис причини -> аналітика конверсій.
5. Сегмент клієнтів (UTM/теги/LTV) -> масова дія (тег/призначення/експорт).
6. Тікет підтримки створюється -> SLA таймер -> ескалація якщо прострочено.

## 3. Архітектура
- Плагін: `CRM_WP` (ізольований, без залежностей від LMS).
- Підхід: модульний моноліт.
- Шари:
  - `Core`: bootstrap, DI-контейнер (простий service registry), permissions, logger.
  - `Domain`: contacts, companies, deals, tasks, tickets, automations.
  - `Infrastructure`: custom tables, repositories, migrator, cache.
  - `Integrations`: Woo, SMTP, Telegram, Zapier/Make/n8n webhooks.
  - `Interface`: WP Admin (React SPA або progressive-enhanced PHP views), REST API.

## 4. Модулі
1. `crm-core`
2. `crm-contacts`
3. `crm-deals`
4. `crm-tasks`
5. `crm-communications`
6. `crm-tickets`
7. `crm-analytics`
8. `crm-automations`
9. `crm-integrations-woo`
10. `crm-integrations-webhooks`
11. `crm-import-export`
12. `crm-audit`

## 5. Модель даних (custom tables)
Префікс таблиць: `{$wpdb->prefix}crm_wp_`

### 5.1 Contacts
`contacts`
- `id` BIGINT PK
- `user_id` BIGINT NULL (зв'язок з WP user)
- `first_name` VARCHAR(120)
- `last_name` VARCHAR(120)
- `full_name` VARCHAR(190)
- `email` VARCHAR(190) INDEX
- `phone` VARCHAR(40) INDEX
- `source` VARCHAR(80)
- `status` VARCHAR(40) DEFAULT `active`
- `owner_user_id` BIGINT NULL INDEX
- `lifetime_value` DECIMAL(12,2) DEFAULT 0
- `avg_order_value` DECIMAL(12,2) DEFAULT 0
- `orders_count` INT DEFAULT 0
- `last_order_at` DATETIME NULL
- `created_at` DATETIME
- `updated_at` DATETIME

### 5.2 Contact meta tags
`contact_tags`
- `id` BIGINT PK
- `contact_id` BIGINT INDEX
- `tag` VARCHAR(80) INDEX
- `created_at` DATETIME

### 5.3 Companies (optional)
`companies`
- `id`, `name`, `website`, `industry`, `size`, `owner_user_id`, timestamps

### 5.4 Deals / Leads
`deals`
- `id` BIGINT PK
- `contact_id` BIGINT INDEX
- `pipeline` VARCHAR(40) DEFAULT `default`
- `stage` VARCHAR(40) DEFAULT `incoming`
- `title` VARCHAR(190)
- `amount` DECIMAL(12,2)
- `currency` VARCHAR(10)
- `status` ENUM(`open`,`won`,`lost`) INDEX
- `owner_user_id` BIGINT INDEX
- `source` VARCHAR(80)
- `lost_reason` VARCHAR(190)
- `deadline_at` DATETIME NULL
- `closed_at` DATETIME NULL
- `created_at`, `updated_at`

### 5.5 Orders sync cache
`orders`
- `id` BIGINT PK
- `wc_order_id` BIGINT UNIQUE INDEX
- `contact_id` BIGINT INDEX
- `status` VARCHAR(40) INDEX
- `total` DECIMAL(12,2)
- `currency` VARCHAR(10)
- `payment_status` VARCHAR(40)
- `shipping_status` VARCHAR(40)
- `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`
- `discount_total` DECIMAL(12,2)
- `created_at`, `updated_at`

### 5.6 Tasks
`tasks`
- `id` BIGINT PK
- `title` VARCHAR(190)
- `description` TEXT
- `status` ENUM(`todo`,`in_progress`,`done`,`canceled`) INDEX
- `priority` ENUM(`low`,`normal`,`high`,`urgent`) INDEX
- `related_type` ENUM(`contact`,`deal`,`ticket`,`order`,`general`)
- `related_id` BIGINT NULL INDEX
- `assignee_user_id` BIGINT INDEX
- `checklist_json` LONGTEXT NULL
- `due_at` DATETIME INDEX
- `remind_at` DATETIME NULL
- `is_recurring` TINYINT(1)
- `recurrence_rule` VARCHAR(120)
- `created_at`, `updated_at`

### 5.7 Communications
`communications`
- `id` BIGINT PK
- `contact_id` BIGINT INDEX
- `deal_id` BIGINT NULL INDEX
- `type` ENUM(`email`,`sms`,`telegram`,`call`,`note`)
- `direction` ENUM(`in`,`out`,`internal`)
- `subject` VARCHAR(190)
- `content` LONGTEXT
- `delivery_status` VARCHAR(40)
- `provider` VARCHAR(60)
- `provider_message_id` VARCHAR(120)
- `created_by` BIGINT
- `created_at`

### 5.8 Tickets
`tickets`
- `id` BIGINT PK
- `contact_id` BIGINT INDEX
- `order_id` BIGINT NULL
- `category` VARCHAR(80)
- `priority` VARCHAR(20)
- `status` ENUM(`open`,`pending`,`resolved`,`closed`) INDEX
- `sla_due_at` DATETIME
- `assigned_user_id` BIGINT
- `subject` VARCHAR(190)
- `description` LONGTEXT
- `created_at`, `updated_at`

### 5.9 Automations
`automation_rules`
- `id` BIGINT PK
- `name` VARCHAR(190)
- `is_active` TINYINT(1)
- `trigger_type` VARCHAR(80)
- `conditions_json` LONGTEXT
- `actions_json` LONGTEXT
- `created_at`, `updated_at`

`automation_runs`
- `id` BIGINT PK
- `rule_id` BIGINT INDEX
- `event_type` VARCHAR(80)
- `entity_type` VARCHAR(40)
- `entity_id` BIGINT
- `status` ENUM(`success`,`failed`,`skipped`)
- `log` LONGTEXT
- `created_at`

### 5.10 Audit
`audit_logs`
- `id` BIGINT PK
- `user_id` BIGINT
- `action` VARCHAR(80) INDEX
- `entity_type` VARCHAR(40) INDEX
- `entity_id` BIGINT INDEX
- `changes_json` LONGTEXT
- `ip` VARCHAR(45)
- `user_agent` VARCHAR(190)
- `created_at` INDEX

## 6. ERD (текстова схема)
- `contacts 1:N deals`
- `contacts 1:N orders`
- `contacts 1:N tasks (related_type=contact)`
- `contacts 1:N communications`
- `contacts 1:N tickets`
- `deals 1:N tasks (related_type=deal)`
- `deals 1:N communications`
- `automation_rules 1:N automation_runs`
- `users (wp_users) 1:N contacts/deals/tasks/tickets as owner/assignee`

## 7. Ролі та доступи
Ролі CRM (через capabilities):
- `crm_admin`: повний доступ.
- `crm_manager`: все крім системних налаштувань і видалення логів.
- `crm_accountant`: read orders/payments/exports, без edit deals/tasks.
- `crm_support`: tickets + contacts read/edit, без фінансів.
- `crm_viewer`: readonly.

Ключові capabilities:
- `crm_view_dashboard`
- `crm_manage_contacts`
- `crm_manage_deals`
- `crm_manage_tasks`
- `crm_manage_tickets`
- `crm_manage_automations`
- `crm_export_data`
- `crm_import_data`
- `crm_view_audit`
- `crm_manage_settings`

## 8. UI/UX (WP Admin)
Меню:
1. `CRM_WP`
2. `Dashboard`
3. `Contacts`
4. `Deals` (Kanban/List)
5. `Tasks`
6. `Tickets`
7. `Communications`
8. `Automations`
9. `Analytics`
10. `Import/Export`
11. `Audit Log`
12. `Settings`

UI вимоги:
- sticky filters, saved views, inline edit, global search (`Cmd/Ctrl+K`), drawer details pane;
- responsive table/card switch на мобільних;
- пагінація курсором + lazy loading;
- теми light/dark (опційно).

## 9. Інтеграції
### 9.1 WooCommerce
- sync `order.created`, `order.updated`, `order.status_changed`;
- enrich contact metrics: LTV, AOV, repeat rate;
- зберігати UTM з order meta до contacts/orders cache.

### 9.2 Email/SMS/Telegram
- SMTP: через WP Mail SMTP або native SMTP adapter;
- SMS provider adapters (Twilio/TurboSMS/etc);
- Telegram webhook/bot notifications + command `/crm tasks today`.

### 9.3 External automation
- REST API v1 + outgoing webhooks;
- сумісність з Make/Zapier/n8n.

## 10. API v1
База: `/wp-json/crm-wp/v1`

### Contacts
- `GET /contacts?search=&tag=&owner=&page=`
- `POST /contacts`
```json
{
  "first_name": "Ivan",
  "last_name": "Koval",
  "email": "ivan@example.com",
  "phone": "+380...",
  "source": "telegram"
}
```
- `GET /contacts/{id}`
- `PATCH /contacts/{id}`
- `DELETE /contacts/{id}`

### Deals
- `GET /deals?pipeline=default&stage=incoming`
- `POST /deals`
```json
{
  "contact_id": 12,
  "title": "Повторний продаж",
  "amount": 240.00,
  "currency": "USD",
  "stage": "qualified",
  "owner_user_id": 3
}
```
- `PATCH /deals/{id}/stage`
```json
{ "stage": "proposal" }
```

### Tasks
- `GET /tasks?assignee=3&status=todo`
- `POST /tasks`
- `PATCH /tasks/{id}`
- `POST /tasks/{id}/complete`

### Automations
- `GET /automations`
- `POST /automations`
- `POST /automations/{id}/toggle`

### Webhooks
- `POST /webhooks/incoming/{source}`
- Signature header: `X-CRM-WP-Signature`

### Export
- `POST /export`
```json
{
  "entity": "contacts",
  "fields": ["id", "full_name", "email", "lifetime_value"],
  "filters": {"tag": "vip"},
  "format": "csv"
}
```

## 11. Автоматизації (Trigger -> Conditions -> Actions)
Тригери:
- `woo.order_created`
- `woo.order_status_changed`
- `crm.contact_created`
- `crm.deal_stage_changed`
- `crm.inactivity_30d`
- `woo.abandoned_cart` (через інтеграцію)

Conditions:
- сума замовлення > X
- тег включає `vip`
- джерело = `telegram`
- статус оплати = `paid`

Actions:
- create task
- assign owner
- add/remove tag
- send email/sms/telegram
- create deal
- webhook call

Приклад:
- Trigger: `woo.order_created`
- Condition: `order.total >= 100`
- Actions: `add tag premium`, `create follow-up task +3 days`, `notify telegram manager`.

## 12. Продуктивність
- custom tables + індекси по ключових фільтрах;
- object cache для dictionary довідників;
- batch sync для Woo через Action Scheduler;
- cursor pagination для великих списків;
- preload only summary в таблицях + details by drawer API.

## 13. Безпека
- nonce/capabilities на кожну admin action;
- sanitize/validate для всіх input;
- prepared SQL лише через `$wpdb->prepare`;
- REST permissions callbacks;
- rate limiting webhook/API;
- audit log на create/update/delete/export/import.

## 14. Логування/моніторинг
- `crm_wp_logs` (application errors optional);
- `audit_logs` обов'язково;
- health checks: DB schema version, queue lag, webhook failures.

## 15. Імпорт/Експорт
- CSV import wizard: upload -> mapping -> validate -> preview -> commit;
- upsert mode by `email`/`phone`/`external_id`;
- export templates: `Accounting`, `Managers`, `Support`, `Custom`;
- async export для великих обсягів + downloadable file list.

## 16. План розробки
### MVP (4-6 тижнів)
- contacts, orders sync (read), deals basic, tasks basic, dashboard, csv export, roles/capabilities, audit minimal.

### V1 (6-10 тижнів)
- kanban drag&drop, communications timeline, automations v1, csv import mapping, webhook API, analytics cohort/LTV.

### V2 (8-12 тижнів)
- tickets + SLA, telegram bot, saved segments, advanced permissions (field-level), dark theme, BI connectors.

## 17. Ризики
- Високе навантаження Woo store -> потрібен async sync та batching.
- Різні версії Woo/WordPress -> feature flags + compatibility layer.
- Неповні UTM дані -> fallback і обробка null-safe аналітики.
- Масові імпорти -> черги та транзакційні батчі.

## 18. Стек та бібліотеки
Варіант A (рекомендовано):
- UI: React + `@wordpress/components` + TanStack Table + dnd-kit.
- State/API: React Query + WP REST API.
- Charts: Recharts/ApexCharts.

Варіант B (легший):
- Server-rendered WP admin + Alpine.js для інтерактиву + мінімальний REST.

Backend:
- PHP 7.4+ / 8.x сумісність.
- WPDB + dbDelta migrations.
- Action Scheduler для черг.

## 19. Definition of Done
- Без фаталів на WP + Woo активний/неактивний.
- Усі critical дії покриті capabilities + nonce.
- Page response < 300ms (cached) на 10k контактів (list page with pagination).
- Імпорт 20k рядків без timeout (batch async).
- Аудит-лог покриває CRUD + export/import.
