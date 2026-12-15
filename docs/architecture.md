# System Architecture Deep Dive

BizDreams is engineered as a **modular monolith** built on **Laravel 12 (PHP 8.4)** and **React 19 + TypeScript** bridged via **Inertia.js v3** and **Laravel Wayfinder**. Every backend domain enforces strict separation of concerns across **Controllers**, **Domain Rules**, **Services**, **Policies**, and **Queued/Broadcast Side Effects**.

---

## 1. Layered Request & Execution Pipeline

```mermaid
sequenceDiagram
    actor User as Customer / CompanyMember / Admin
    participant React as React 19 UI + Wayfinder
    participant Controller as Thin Controller + FormRequest
    participant Policy as Domain Policy
    participant Service as Domain Service (DB Transaction)
    participant DB as Relational Database
    participant Async as Reverb / WebPush Queue

    User->>React: Triggers action (e.g. Validate Order)
    React->>Controller: POST via typed Wayfinder route
    Controller->>Service: Delegates validated payload
    Service->>Policy: HandlesPolicyAuthorization (authorizeDomainAction)
    Policy-->>Service: Allow / Localized Denial (403)
    Service->>DB: lockForUpdate() + Persist State
    DB-->>Service: Commit Transaction
    Service-->>Async: DB::afterCommit -> Cache Flush, Reverb Broadcast, Queue Push
    Controller-->>React: Redirect / JSON / Partial Inertia Prop Reload
```

### Layer Responsibilities
1. **Validation & Domain Rules (`FormRequest` + Domain Rule Classes):**
   Controllers never contain inline business validation matrices. Request validation delegates cleanly to reusable domain rule classes (`OrderRules`, `ProjectRules`, `TaskRules`, `CatalogRules`, `TeamRules`) returning localized EN/FR validation messages.
2. **Domain Services (`app/Services/` — 21 Services):**
   Services own all transactional state mutations, pessimistic locking (`lockForUpdate()`), cross-entity invariants, and post-commit orchestration (`DB::afterCommit`).
3. **Unconditional Authorization (`app/Policies/` — 20 Policies):**
   Rather than relying solely on controller middleware, services enforce `HandlesPolicyAuthorization::authorizeDomainAction()` right before mutating state—protecting both HTTP endpoints and **AI agent tool calls** identically.
4. **Two-Tier Resource Payloads (`Summary` vs `Detail`):**
   List endpoints return lightweight `Summary` resources (avoiding deep relation serialization), while dedicated detail views (`OrderDetail`, `SubscriptionDetail`, `ProjectDetail`) resolve full item tables, proposals, and assigned agents.

---

## 2. Multi-Guard Identity & Tenant Isolation

BizDreams runs **three isolated authentication guards** simultaneously:
- **`customer`**: External clients browsing verified storefronts, placing orders/subscriptions, tracking projects, and chatting with company support.
- **`company_member`**: Founders, company admins, and collaborators scoped strictly by `company_id` across internal teams, projects, tasks, and catalogs.
- **`admin`**: Platform administrators managing company verification, catalog/review moderation, dispute mediation, and transactions.

Each guard resolves dedicated route prefixes (`/bizspace/customer`, `/bizspace/company`, `/bizspace/admin`) and private WebSocket channels (`customer.{id}`, `company-{id}`, `order-{id}`, `subscription-{id}`).

---

## 3. Real-Time & Async Delivery Pipeline

- **Synchronous WebSockets (`Laravel Reverb`):** `OrderCreated`, `OrderUpdated`, `OrderProposalCreated`, `ChatCreated`, `ChatMessageSent`, and task/project events broadcast via `toOthers()` using automatic `X-Socket-ID` header injection in Inertia HTTP, router visits, and `fetch`.
- **Non-Blocking Mobile/Browser Push (`SendWebPushNotificationJob`):**
  - Persisted notifications trigger a queued job via `afterCommit()`.
  - The job inspects each recipient's saved `locale` (`en` or `fr`), resolves notification copy across both frontend JSON (`resources/js/i18n/{locale}/notifications.json`) and PHP catalogs (`lang/{locale}/notifications.php`), interpolates parameters (`{{amount}}`, `{{invoice}}`), extracts the verified deep-link URL, and dispatches encrypted VAPID payloads consumed by `public/sw.js`.

---

## 4. Guardrailed Agentic AI (`BizAI`)

BizDreams integrates `laravel/ai` using a coordinator + specialist sub-agent topology:
- **`BizAiOrchestrator`**: Inspects the authenticated user's model (`Admin`, `CompanyMember`, `Customer`), injects strict role context into system instructions, maintains conversation memory (`RemembersConversations`), and wires **11 strongly typed tools** (`CreateProductTool`, `CreateServiceTool`, `CreateProjectTool`, `CreateTaskTool`, `MoveTaskTool`, `CreateOrderProposalTool`, etc.).
- **Multi-Provider Failover (`HasMultiProviderFailover`):** Prioritizes low-latency Groq inference (`openai/gpt-oss-120b`) with automatic failover to Google Gemini if provider keys/quotas fail.
- **Execution Safety:** Tools define explicit `JsonSchema` input contracts, check role & ownership before acting, and call the **exact same Domain Services** (`CrudArticleService`, `OrderProposalService`, `TaskService`, `ProjectService`) used by HTTP controllers.
