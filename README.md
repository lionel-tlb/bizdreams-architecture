# BizDreams — Full-Stack & Agentic AI Architecture Showcase

> **Founder & Sole Developer:** **TAKONGMO Lionel Blériot**  
> Independently designed, architected, and built end-to-end across **26 engineering milestones (Mar – Dec 2026)** · Full commercial source remains private; this repository presents curated architecture documentation, database modeling, engineering trade-offs, verified test metrics, and production code samples.

[![Watch the 10-Min Engineering Walkthrough](./screenshots/demo-thumbnail.jpg)](https://www.youtube.com/watch?v=TyKxXfxrUec)

---

## 🤖 Spotlight: `BizAI` — Guardrailed Agentic AI Subsystem

At the core of BizDreams is **`BizAI`**, a role-aware multi-agent subsystem (`laravel/ai`) engineered to execute real business mutations safely without bypassing tenant isolation:

- **4 Specialized Agents:** `BizAiOrchestrator` (role context injection + `RemembersConversations`) coordinating `CommerceCatalogAgent`, `ProjectRoadmapAgent`, and `TeamOperationsAgent`.
- **11 Policy-Checked Tools:** Strictly typed `JsonSchema` tools (e.g., `CreateProductTool`, `CreateServiceTool`, `CreateProjectTool`, `CreateTaskTool`, `MoveTaskTool`, `CreateOrderProposalTool`) that verify caller role/ownership and delegate directly to the same domain services (`CrudArticleService`, `TaskService`, `ProjectService`, `OrderProposalService`) used by HTTP controllers.
- **Multi-Provider LLM Failover:** Automated provider routing (`HasMultiProviderFailover`) prioritizing low-latency **Groq** (`openai/gpt-oss-120b`) inference with automatic **Gemini** fallback to eliminate single-provider outages.
- **Code Samples:** [`code-samples/BizAI/`](./code-samples/BizAI)

---

## 🎥 10-Minute Engineering Walkthrough (Unlisted YouTube)

**Watch here:** [https://www.youtube.com/watch?v=TyKxXfxrUec](https://www.youtube.com/watch?v=TyKxXfxrUec)

| Timestamp | Chapter |
| :--- | :--- |
| [0:00](https://www.youtube.com/watch?v=TyKxXfxrUec) | **Introduction & Problem Context** — Unifying public storefronts with internal company operations |
| [1:02](https://www.youtube.com/watch?v=TyKxXfxrUec&t=62s) | **Customer Side** — Verified storefronts, reviews, negotiation & direct customer-service chats |
| [2:21](https://www.youtube.com/watch?v=TyKxXfxrUec&t=141s) | **Company Side** — Projects, Kanban tasks, team roles & deliverable approvals |
| [4:13](https://www.youtube.com/watch?v=TyKxXfxrUec&t=253s) | **BizAI Assistant** — Multi-agent AI execution with policy guardrails |
| [5:29](https://www.youtube.com/watch?v=TyKxXfxrUec&t=329s) | **Backend Architecture** — Services, 3-guard Policies, pessimistic locking & Web Push |
| [9:30](https://www.youtube.com/watch?v=TyKxXfxrUec&t=570s) | **Verification & Next Steps** — 307 Pest tests (7,227 assertions) & graduate roadmap |

---

## 💡 Platform Scope

**BizDreams** unifies two traditionally disconnected SME workflows in a single **bilingual (EN/FR) multi-tenant ecosystem**:
- **Guardrailed AI Layer (`BizAI`):** Multi-agent natural-language execution bound by strict authorization policies and domain invariants.
- **Internal Execution Layer:** Teams, member roles, structured projects, Kanban task boards with checklists & client deliverable approvals, and negotiation-based Order/Subscription workflows.
- **Public Visibility Layer:** Verified company storefronts (`/vitrines/{slug}`), catalog discovery, real-time reviews, SEO metadata (`/sitemap.xml`, JSON-LD), and direct support messaging.

---

## 🏗️ System Architecture Overview

```mermaid
flowchart LR
    subgraph Client["Frontend (React 19 + TypeScript + Inertia.js v3)"]
        UI["Pages & Components (<250 lines)"]
        WF["Laravel Wayfinder Typed Routes"]
        PWA["Service Worker (sw.js) & Web Push"]
    end

    subgraph Backend["Backend Monolith (Laravel 12 / PHP 8.4)"]
        CTRL["Thin Web Controllers & FormRequests"]
        RULES["Harmonic Domain Rules"]
        SVC["21 Domain Services (DB Transactions & Locks)"]
        POL["20 Multi-Guard Policies"]
        AI["BizAI (4 Agents, 11 Tools, Groq → Gemini)"]
    end

    subgraph Async["Real-Time & Async Infrastructure"]
        REV["Laravel Reverb (WebSockets)"]
        QUEUE["Queued Jobs (SendWebPushNotificationJob)"]
        CACHE["AppCache (Tag-Epoch Caching)"]
        DB[("MySQL / SQLite (40 Models, 34 Migrations)")]
    end

    UI <-->|"Inertia XHR / Props"| CTRL
    UI --> WF
    CTRL --> RULES --> SVC
    SVC --> POL
    SVC <--> CACHE
    SVC <--> DB
    SVC -->|"DB::afterCommit"| REV
    SVC -->|"DB::afterCommit"| QUEUE
    REV -.->|"Private / Presence Channels"| UI
    QUEUE -.->|"VAPID Web Push (EN/FR)"| PWA
    UI <--> AI
    AI --> SVC
```

---

## 📊 Codebase Scale & Quality Snapshot

| Dimension | Metric (Verified) |
| :--- | :--- |
| **AI Subsystem (`BizAI`)** | Laravel AI SDK · **4 Specialized Agents** · **11 Policy-Checked Tools** · Multi-provider failover (`Groq` → `Gemini`) |
| **Backend Architecture** | Laravel 12, PHP 8.4 · **40 Models** · **34 Migrations** · **21 Services** · **20 Policies** |
| **Frontend & Typing** | React 19, TypeScript, Inertia.js v3, Tailwind CSS v4 · **3,166 Vite modules** cleanly built (`tsc --noEmit` 0 errors) |
| **Real-Time & Push** | Laravel Reverb WebSockets + `laravel-notification-channels/webpush` (VAPID, `uuidMorphs`) |
| **Automated Test Suite** | **307 Pest tests passing** (6 pre-existing skipped), **7,227 assertions** · Strict EN/FR i18n parity enforced |

---

## 📂 Repository Contents

| Path | Description |
| :--- | :--- |
| [docs/architecture.md](./docs/architecture.md) | Deep-dive into layered services, 3-guard isolation, real-time events, and `BizAI` |
| [docs/database-design.md](./docs/database-design.md) | Domain ER diagram, UUID primary keys, immutable transaction snapshots & polymorphic patterns |
| [docs/technical-decisions.md](./docs/technical-decisions.md) | **6 Engineering ADRs & Challenges Solved** grounded in Git history (API→Inertia pivot, locking, caching, i18n, Web Push) |
| [code-samples/](./code-samples) | Sanitized production files: `BizAI/*`, `OrderService`, `OrderPolicy`, `SendWebPushNotificationJob`, `AppCache`, `I18nTest` |
| [testing/test-results.md](./testing/test-results.md) | Detailed breakdown of the Pest test suite, TypeScript checks, Vite build, and Pint formatting |

---

## 🔗 Author & Links

- **Author:** TAKONGMO Lionel Blériot — *Founder & Sole Full-Stack / AI Developer of BizDreams*
- **GitHub:** [github.com/lionel-tlb](https://github.com/lionel-tlb)
- **LinkedIn:** [linkedin.com/in/lionel-takoms](https://linkedin.com/in/lionel-takoms)
- **Architecture Repo:** [github.com/lionel-tlb/bizdreams-architecture](https://github.com/lionel-tlb/bizdreams-architecture)

---

## 📜 License & Portfolio Notice

© 2026 **TAKONGMO Lionel Blériot**. All rights reserved.  
The code samples, architecture diagrams, and documentation in this repository are published strictly for **portfolio and academic admissions review purposes**. Unauthorized reproduction, redistribution, or commercial use without explicit written permission is prohibited.
