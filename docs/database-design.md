# Database Design & Domain Modeling

BizDreams persists **40 Eloquent models** across **34 database migrations**, using **UUID primary keys** (`HasUuid` trait), **polymorphic associations**, and **point-in-time historical snapshots** (`HasSnapShots` trait) for financial and operational auditability.

---

## 1. Core Entity-Relationship Diagram

```mermaid
erDiagram
    COMPANY ||--o{ COMPANY_MEMBER : employs
    COMPANY ||--o{ PRODUCT : publishes
    COMPANY ||--o{ SERVICE : publishes
    COMPANY ||--o{ OFFER : publishes
    COMPANY ||--o{ TEAM : structures
    COMPANY ||--o{ PROJECT : executes
    COMPANY ||--o{ ORDER : receives

    CUSTOMER ||--o{ ORDER : places
    CUSTOMER ||--o{ SUBSCRIPTION : subscribes
    CUSTOMER ||--o{ PROJECT : commissions
    CUSTOMER ||--o{ FAVORITE : bookmarks
    CUSTOMER ||--o{ PUSH_SUBSCRIPTION : registers

    ORDER ||--|{ ORDER_ITEM : contains
    ORDER ||--o{ ORDER_PROPOSAL : negotiates
    ORDER ||--o| BILL : billed_by

    SUBSCRIPTION ||--o{ SUBSCRIPTION_PROPOSAL : negotiates
    SUBSCRIPTION ||--o| BILL : billed_by
    SERVICE ||--o{ SUBSCRIPTION : provisions

    TEAM ||--o{ TEAM_MEMBER : includes
    TEAM ||--o{ PROJECT : owns
    TEAM ||--o| CHAT : links_channel

    PROJECT ||--o{ TASK : breaks_down
    TASK ||--o{ TASK_CHECKLIST : tracks
    TASK ||--o{ TASK_COMMENT : discusses
    TASK ||--o{ TASK_TIME_LOG : logs_time

    CHAT ||--|{ CHAT_PARTICIPANT : joins
    CHAT ||--o{ MESSAGE : stores

    NOTIFICATION ||--|{ NOTIFICATION_RECIEVER : targets
```

---

## 2. Key Schema Design Patterns

### A. UUID Primary Keys & Polymorphic Identities (`uuidMorphs`)
- All primary actors (`Customer`, `CompanyMember`, `Admin`) and domain entities (`Order`, `Subscription`, `Project`, `Task`, `Chat`, `Notification`) use **UUID strings** rather than auto-incrementing integers, preventing ID enumeration across multi-tenant routes.
- Polymorphic tables (`chat_participants`, `messages`, `favorites`, `comments`, `rates`, `notification_recievers`, `push_subscriptions`) bind cleanly across guards via string/UUID morph columns.
  - **Notable Engineering Fix:** Default Laravel WebPush migrations call `$table->morphs('subscribable')` (`unsignedBigInteger`). In `2026_12_11_210000_create_push_subscriptions_table.php`, this was explicitly migrated using `$table->uuidMorphs('subscribable')` so all 3 UUID-backed guards can subscribe seamlessly.

### B. Immutable Transaction Snapshots (`HasSnapShots`)
- Orders, order items, proposals, and subscriptions capture denormalized **point-in-time snapshots** (`company_name`, `customer_fullname`, `product_name`, `service_name`, `initiator_fullname`, `price_u`) at creation time.
- **Why:** If a vendor later renames a product or changes catalog prices, historical orders, proposals, and generated **PDF Invoices (`Bill`)** remain legally and financially consistent.

### C. Operational Execution & Deliverables Schema
- **Teams & Channels (`2026_10_17_*`):** Teams enforce required links to company projects (`2026_10_30_015746_make_team_id_required_on_projects_table.php`) and dedicated internal team chats (`team_id` on `chats`).
- **Kanban & Glass-Box Deliverables (`2026_10_21_*`, `2026_10_30_*`):** Tasks support checklists (`task_checklists`), threaded task comments (`task_comments`), time logs (`task_time_logs`), `assigned_by_id`, and client-reviewable `deliverable_files`.
- **Billing & MTN MoMo Reconciliation (`2026_09_03_*`, `2026_12_06_*`, `2026_12_07_*`):** Bills store `invoice_number`, nullable `payment_date` (`pending` by default until online webhook or manual confirmation), and payment `reference` tracking.

### D. AI Conversation Persistence & Platform Changelog
- **`agent_conversations` & `biz_ai` (`2026_11_09_*`, `2026_11_10_*`):** Stores `BizAI` multi-turn context scoped by authenticated actor.
- **`platform_releases` (`2026_12_09_*`):** Database-backed release history managed from the Admin Command Center.
