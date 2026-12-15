# Technical Decisions & Challenges Solved (Git History Case Studies)

This document traces the major architectural pivots and engineering bottlenecks resolved across BizDreams' development lifecycle (**Mar 2026 – Dec 2026**, 26 milestone commits).

---

## ADR-01: Switching from Decoupled Laravel API + React SPA to Inertia.js v3 + TypeScript + Wayfinder
**Commits:** `c51d3ba` → `2a919c6` (*Remplacement de ziggy par wayfinder*) → `7491343` (*JS/JSX → TS/TSX*) → `b93207b`

- **Initial Approach:** Started with a classic decoupled architecture—Laravel acting as a JSON REST API feeding an independent React JavaScript frontend with Ziggy string route helpers.
- **Bottlenecks Encountered:**
  1. **Multi-Guard Auth Friction:** Maintaining separate API token/CSRF flows across three distinct user types (`Customer`, `CompanyMember`, `Admin`) duplicated guard logic across frontend state and backend routes.
  2. **DTO & Route Drift:** Renaming a backend parameter or payload field silently broke untyped `.jsx` components until runtime.
  3. **Ziggy Maintenance:** Runtime global route injection lacked compile-time TypeScript signatures for nested routes and query parameters.
- **Solution & Pivot:**
  - Adopted **Inertia.js v3** on Laravel 12 as a stateful monolith with **TypeScript (React 19)** and **Laravel Wayfinder** (`@laravel/vite-plugin-wayfinder`), auto-generating strictly typed functions (`@/routes/*`, `@/actions/*`) directly from `routes/web.php`.
  - Leveraged Inertia v3's **`Inertia::defer()`**, **`Inertia::merge()`**, and **`Inertia::once()`** (`b93207b`, `DashboardInertiaOptimizationTest`) to stream heavy analytics/feeds progressively without blocking initial page paint.
- **Trade-Off:** Tighter coupling between web controllers and frontend pages, balanced by **zero API boilerplate**, **compile-time TypeScript route safety**, and **SSR support (`ssr.tsx`)**.

---

## ADR-02: Centralizing Multi-Guard Authorization Inside Domain Services
**Commits:** `4b31e99` (*Domain policies & validation rules*) → `4e6f77b` (*FormRequest harmonization*) → `69133c0` (*Unconditional domain authorization in services*)

- **Challenge:** Authorization checks scattered across web controllers left non-HTTP entry points (such as queued commands or **`BizAI` LLM tool calls**) vulnerable to forgetting ownership checks, while validation rules drifted between endpoints.
- **Solution:**
  - Created **20 explicit Domain Policies** and standardized **Domain Rule classes** (`OrderRules`, `ProjectRules`, `TaskRules`, `CatalogRules`, `TeamRules`).
  - Added the `HandlesPolicyAuthorization` trait so **Domain Services invoke policies unconditionally** right before mutating state—protecting Web requests, Console/Jobs, and AI Tools identically.

---

## ADR-03: Solving Race Conditions & Partial Commits in Order Validation
**Commit:** `f205703` (*Atomic row locking and elimination of redundant controller pre-queries*) · See [`code-samples/OrderService.php`](../code-samples/OrderService.php)

- **Challenge:** Under concurrent requests, two customers ordering the last items in stock—or an agent validating an order simultaneously with cancellation—could oversell stock or broadcast notifications for transactions that later rolled back.
- **Solution:**
  - Wrapped order creation and validation in `DB::transaction()` using deterministic sorted queries (`orderBy('id')->lockForUpdate()`) to establish **pessimistic row locks** without deadlocks.
  - Moved **all external side effects** (`AppCache::flushTags()`, `broadcast(new OrderCreated(...))->toOthers()`, `NotificationService::notifyOnOrderSubProcess()`, and `SendWebPushNotificationJob`) inside **`DB::afterCommit()`**.

---

## ADR-04: Eliminating N+1 Queries & Stale Cache Reads Across Stores
**Commits:** `ba5d62d` (*Two-tier resource architecture*) → `3b09995` (*Tag-based caching & N+1 fixes*) · See [`code-samples/AppCache.php`](../code-samples/AppCache.php)

- **Challenge:** Returning full nested models in dashboard/directory collections triggered N+1 queries (e.g., fetching assigned agents per order row), while Redis cache tags were unavailable on local Database/File cache drivers.
- **Solution:**
  - Split API/Inertia serializers into **Two-Tier Resources** (`OrderSummaryResource` vs `OrderDetailResource`, `SubscriptionSummaryResource` vs `SubscriptionDetailResource`).
  - Preloaded active `AgentAssignment` rows once per page batch and attached them via `setRelation('preloadedAgent', ...)`.
  - Engineered **`AppCache::rememberWithTags()`** with automatic tag-epoch versioning, allowing instant tag-based invalidation cleanly on both Redis and untagged File/Database stores.

---

## ADR-05: Solving Inertia Flash Replay, Deep-Link 404s & Multi-Guard PWA Web Push
**Commits:** `f981b66` → `ea00a3c` (*Platform polish, custom error pages, transaction detail views & Web Push*) · See [`code-samples/SendWebPushNotificationJob.php`](../code-samples/SendWebPushNotificationJob.php)

- **Three Concrete Bugs Solved:**
  1. **Stale Flash Replay on `Inertia::defer()`:** `@inertiajs/core` merged deferred responses back into `page.props` without clearing `page.props.flash`, causing alerts to fire twice. Fixed in `app.tsx` via visit-ID deduplication (`handledFlashVisitIds`) and atomic flash clearing.
  2. **Broken Notification Deep Links & 404s:** Legacy order/proposal notification links pointed to missing routes. Built dedicated policy-protected workspaces (`OrderDetail.tsx`, `SubscriptionDetail.tsx` with `?proposal=` highlight), migrated links to `route(...)` helpers, added `TransactionDetailAndNotificationLinksTest`, and added branded Inertia/Blade `403`/`404`/`500` error pages.
  3. **UUID-Backed Web Push in Dual-Catalog i18n:** Adapted `laravel-notification-channels/webpush` for UUID primary keys (`uuidMorphs`) across all 3 guards, resolved Windows EC key generation via OpenSSL config, and queued `SendWebPushNotificationJob` to translate keys from both `resources/js/i18n/{locale}/notifications.json` and `lang/{locale}/notifications.php` per user's saved `locale`.

---

## ADR-06: Guardrailed Agentic AI (`BizAI`) & Strict Zero-Raw-String i18n Parity
**Commits:** `a62086d` → `a0ce777` (*Full-stack multilingual sweep*) → `ea00a3c` · See [`code-samples/BizAI/`](../code-samples/BizAI) & [`code-samples/I18nTest.php`](../code-samples/I18nTest.php)

- **Challenge:** Allowing LLMs to call mutating business tools risks privilege escalation or flaky provider timeouts, while rapid UI iteration frequently introduces untranslated strings or missing EN/FR keys.
- **Solution:**
  - Built **`BizAiOrchestrator`** with **`HasMultiProviderFailover`** (Groq low-latency primary → Gemini fallback), strict role-aware instructions, and schema-validated tools that delegate to existing authorized Domain Services.
  - Enforced **100% EN/FR parity** via **`I18nTest.php`**, which parses all backend PHP catalogs AND scans every `t('ns:key')` call across `resources/js/` to fail CI if any translation key is missing in either English or French.
