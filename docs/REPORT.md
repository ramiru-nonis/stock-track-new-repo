# Simple Stock Track — Project Report Content

> Every statement below was checked against the code in this repository (Laravel 12.69, 174 automated tests).
> Items marked **[INSERT]** or **[CONFIRM]** are things only you can supply (screenshots, live URL, your Railway settings).

---

# Project Overview (AP — Laravel 12 migration)

## 1. Brief Description of the SaaS Application

**Simple Stock Track** is a web-based inventory management application (with a companion REST API) for small and medium retail shops. It replaces paper or spreadsheet stock books with a system that records every change to stock as a permanent, auditable "movement", warns the owner before products run out, and separates what the **Owner** may do from what **Staff** may do.

The business problems it solves:

| Problem in a small shop | How the system addresses it |
| :--- | :--- |
| Stock goes missing and nobody can say when or who | Every Stock In / Stock Out is saved with user, reason, quantity, note and time (audit log) |
| Products run out unnoticed, or too much money is tied up in stock | Per-product low-stock threshold, dashboard warnings, e-mail alerts and a daily digest |
| Staff can change prices or delete products | Role-based access: Owner vs Staff, enforced in routes, policies and API token abilities |
| Owner thinks in LKR but suppliers/partners use USD | Inventory value shown in LKR and converted to USD with a live exchange rate |
| Other software (mobile app, POS) needs the data | Token-protected REST API (Laravel Sanctum) |

## 2. What the System Does

**Owner**
- Products: create, edit, soft-delete, SKU, price, low-stock threshold, image (Cloudinary + database fallback), search and filter.
- Categories: create, edit, delete (a category that still has products cannot be deleted).
- Staff: create staff accounts, activate / deactivate, delete.
- Stock history (audit log): filter by date, user, type, reason, product, category.
- Dashboard: product, category and low-stock counts, inventory value (LKR and USD), last-7-days movement count, recent movements.

**Staff**
- View dashboard, products, categories, low-stock list.
- Record **Stock In** (restock, adjustment) and **Stock Out** (sale, damage, adjustment). Removing more than is in stock is refused.
- Cannot change prices, delete products, manage staff or read the audit log.

**Automation (background work)**
- E-mail to all active owners when a Stock Out takes a product to or below its alert level, or to zero.
- Welcome e-mail to a new staff member with a one-time "set your password" link (never the password).
- Daily low-stock digest (08:00) and weekly inventory summary (Monday 08:00).
- Scheduled exchange-rate refresh (every 4 hours), cleanup of expired API tokens and old failed jobs.

**REST API** for products, categories, stock movements, staff and token management, with token abilities (least privilege).

## 3. Key Technologies Used

| Layer | Technology (version from `composer.lock` / `package.json`) |
| :--- | :--- |
| Language / runtime | PHP 8.2+ (developed on PHP 8.4) |
| Framework | **Laravel 12.69** |
| UI components | **Livewire 3.8** (full-page components, no separate JavaScript front-end); Alpine.js (bundled with Livewire) |
| Auth / starter kit | **Laravel Jetstream 5.5** (Livewire stack) + **Fortify 1.40** (login, registration, password reset, passkeys, profile) |
| API authentication | **Laravel Sanctum 4.3** (bearer tokens with abilities and expiry) |
| Styling | Tailwind CSS 3.4, `@tailwindcss/forms`, `@tailwindcss/typography`; Vite 7 build; light/dark theme |
| Database | **MySQL** (production, Railway); SQLite in-memory for automated tests |
| ORM | Eloquent |
| Image storage | **Cloudinary** (`cloudinary/cloudinary_php` 3.1) with automatic fallback to storing the image in the database |
| External API | **ExchangeRate-API** (LKR → USD), cached 6 hours |
| E-mail | SMTP via **Mailtrap**, queued notifications |
| Queue / scheduler | Laravel queues (database driver), Laravel scheduler |
| Testing | PHPUnit 11.5 (174 tests) |
| Hosting | **Railway** (web service + MySQL), source on GitHub |

## 4. Project Links

| Item | Link |
| :--- | :--- |
| GitHub repository | https://github.com/ramiru-nonis/Stock-track |
| Live application | **[INSERT your Railway URL]** |
| API base URL | **[INSERT Railway URL]**`/api` |
| Postman collection / documentation | **[INSERT]** |
| Demo logins (seeded) | Owner `owner@shop.com` / Staff `staff@shop.com`, password `password` — **change or remove these on the live site** |

---

# System Architecture & Design

## 1. High-Level Architecture (Laravel MVC)

The application follows Laravel's **Model–View–Controller** pattern, with two extra layers that keep the controllers thin: **Policies** (who may do what) and **Services** (business rules).

```
                         ┌────────────────────────── Laravel 12 application ──────────────────────────┐
  Browser (Owner/Staff)  │  routes/web.php ──► Middleware ──► Livewire component ─┐                    │
  ───────────────────────►  (session, CSRF,     (auth, EnsureOwner,   (Controller + View logic)        │
                         │   security headers)   SecurityHeaders)                  │                    │
                         │                                                         ├─► Policy (role check)
  Mobile app / Postman   │  routes/api.php ──► Middleware ──► API Controller ──────┤                    │
  ───────────────────────►  (throttle, Sanctum,  (api.active,   │ (validation +    ├─► Service (StockService,
                         │   JSON defaults)       abilities)     │  API Resource)   │   Cloudinary, ExchangeRate)
                         │                                                         ▼                    │
                         │                                              Eloquent Models ──► MySQL       │
                         │                                                         │                    │
                         │                                              Events/Listeners ──► Queue ──► Mail (SMTP)
                         └──────────────────────────────────────────────────────────────────────────────┘
```

| MVC part | Where it lives | Notes |
| :--- | :--- | :--- |
| **Model** | `app/Models` — `User`, `Product`, `Category`, `StockMovement` | Relationships, query scopes, accessors/mutators, soft deletes |
| **View** | `resources/views` — Blade templates, `resources/views/livewire/*` | Tailwind styling, dark/light theme |
| **Controller** | `app/Livewire/*` (web pages: Dashboard, ProductsList, CategoriesList, StockIn, StockOut, StockHistory, LowStockAlerts, StaffManagement) and `app/Http/Controllers/Api/*` (REST) | A Livewire component is controller + view-model in one class |
| **Policies** | `app/Policies` — Product, Category, StockMovement, User | Role + active-account rules |
| **Services** | `app/Services` — `StockService`, `CloudinaryService`, `ExchangeRateService` | Business logic shared by web and API |
| **API Resources** | `app/Http/Resources` | Consistent JSON output |
| **Events / Jobs / Notifications** | `StockMovementRecorded`, `RefreshExchangeRate`, 4 notifications | Background work |

## 2. Request Flow Overview (Controllers → Models → Views)

**Web request — "Staff records a Stock Out"**
1. Browser sends a Livewire request to `/stock-out` (session cookie + CSRF token).
2. Middleware: session → CSRF check → `auth` → security headers.
3. `StockOut` Livewire component validates the form, then calls `StockService::stockOut()`.
4. `StockService` opens a **database transaction**, loads the product with `lockForUpdate()` (so two people cannot sell the last item at the same time), checks the quantity, updates the product and creates a `StockMovement` row.
5. It fires `StockMovementRecorded`; after the commit, listeners clear the dashboard cache and (if a threshold was crossed) queue an alert e-mail to the owners.
6. The component re-renders its Blade view; the browser shows a success message. The e-mail is sent later by the queue worker.

**API request — `POST /api/stock-movements`**
1. `Authorization: Bearer <token>` header → `throttle:api` → `auth:sanctum` → `api.active` (account still active) → `abilities:stock:write`.
2. `StockMovementApiController` authorises with `StockMovementPolicy`, validates the body, calls the **same** `StockService`.
3. Returns `201` and a `StockMovementResource` JSON document (or `422` with the reason).

---

# Database Implementation (SQL)

## 01. Database Technology and Hosting

- **MySQL** hosted as a database service on **Railway**; the application connects through Railway's private network (`mysql.railway.internal`) using the variables Railway provides. `config/database.php` accepts both `DB_*` and Railway's `MYSQL*` variable names.
- **SQLite (in-memory)** is used only by the automated tests (`phpunit.xml`), so tests never touch real data.
- Schema is created entirely by **migrations** (`database/migrations`), sample data by `DatabaseSeeder`.

## 02. CRUD Operations via Eloquent ORM

No hand-written SQL is used for CRUD; Eloquent builds parameterised queries.

| Operation | Example from the project |
| :--- | :--- |
| **Create** | `Category::create($validated)`; `Product::create([...])`; `StockMovement::create([...])` inside `StockService` |
| **Read** | `Product::with('category')->search($term)->inCategory($id)->latest()->paginate(15)`; `Product::lowStock()->orderByUrgency()->get()` |
| **Update** | `$category->update($validated)`; `$product->update([...])`; stock quantity changed with a row lock |
| **Delete** | `$product->delete()` is a **soft delete** (history stays readable); `$category->delete()` is blocked while products exist (`restrict` foreign key) |

Eloquent features used (all in `app/Models`): relationships (`belongsTo`, `hasMany`, `hasOne ofMany`, `hasManyThrough`, `hasOneThrough`), query scopes (`lowStock`, `search`, `dateRange`, …), accessors/mutators with `Attribute::make` (SKU upper-cased, e-mail lower-cased, `stock_status`, `formatted_price`), soft deletes, casts and eager loading to avoid N+1 queries.

## 03. Table List (Core Tables)

| Table | Purpose | Key columns |
| :--- | :--- | :--- |
| `users` | Owners and staff | `name`, `email` (unique), `password` (hashed), **`role`** enum(owner, staff), **`is_active`**, soft deletes, 2FA columns |
| `categories` | Product groups | `name` (unique), `description` |
| `products` | Catalogue and current stock | `category_id` → categories (**restrict**), `name` (indexed), `sku` (unique), `description`, `selling_price` decimal(12,2), `quantity` unsigned int, `low_stock_threshold` (default 5), `image_data`, `image_mime`, `cloudinary_url`, `cloudinary_public_id`, soft deletes |
| `stock_movements` | Audit log of every Stock In / Out | `product_id` → products (**cascade**), `user_id` → users (**set null**), `type` enum(in, out), `reason`, `quantity`, `note`; composite indexes `(product_id, created_at)` and `(user_id, created_at)` |
| `personal_access_tokens` | Sanctum API tokens | `tokenable` (polymorphic), `name`, `token` (SHA-256 hash, unique), `abilities`, `last_used_at`, `expires_at` (indexed) |
| `passkeys` | WebAuthn passkeys (Fortify) | `user_id`, `credential_id` (unique), `credential` |
| `sessions` | Browser sessions | `user_id`, `ip_address`, `payload`, `last_activity` |
| `password_reset_tokens` | Password reset / welcome links | `email` (PK), `token` |
| `jobs`, `job_batches`, `failed_jobs` | Background queue | queued e-mails and exchange-rate job; failures kept for inspection |
| `cache`, `cache_locks` | Cache and scheduler locks | dashboard stats, exchange rates |

Relationships: `categories 1 ── * products 1 ── * stock_movements * ── 1 users`.

```
 categories ─┐1                       users ─┐1
             └──* products ─┐1               └──* stock_movements *──┐
                            └────────────────────*                   │ (product_id, user_id, type, quantity, reason)
```

## 04. Database Management Tool – TablePlus

TablePlus was used to connect to the Railway MySQL database (using the host, port, user and password from the Railway MySQL service's *Connect* tab, over its public proxy) to inspect the tables, verify migrations and check data after testing.

**[INSERT screenshots]**: (1) connection settings with the password hidden, (2) table list, (3) the `products` or `stock_movements` data grid, (4) the structure/indexes view. *(If you used a different tool, rename this section accordingly.)*

---

# Laravel Core Features Implementation

## 01. Use of Eloquent Models

Four models carry the business rules so that the web UI and the API behave identically:

| Model | Highlights |
| :--- | :--- |
| `Product` | `belongsTo` Category; `hasMany` movements (`stockIns`, `stockOuts`); `latestMovement` (`latestOfMany`); `handlers` (`hasManyThrough` users); scopes `lowStock`, `outOfStock`, `search`, `orderByUrgency`, `withMovementTotals`; accessors `stock_status`, `inventory_value`, `formatted_price`, `image_url`; soft deletes |
| `Category` | `hasMany` products, `lowStockProducts`, `latestProduct`, `hasManyThrough` movements; scope `withInventoryStats` (counts and value in one SQL query) |
| `StockMovement` | `belongsTo` product and user (`withTrashed`, so history survives deletions); scopes `stockIn`, `stockOut`, `lastDays`, `dateRange`; accessors `signed_quantity`, `performed_by`; reason lower-cased on write |
| `User` | role helpers `isOwner()`; scopes `owners`, `staff`, `active`, `search`, `withActivity`; email normalised; deleting/deactivating a user or changing a password **revokes their API tokens** |

Proof: `tests/Feature/EloquentModelsTest.php` (34 tests).

## 02. Authentication – Laravel Jetstream

- Jetstream (Livewire stack) with Fortify provides login, registration, logout, password reset, profile update, account deletion, browser-session management and **passkey** (WebAuthn) support.
- Enabled features: registration, password reset, profile information, passkeys, account deletion. *Not* enabled: e-mail verification, two-factor authentication, teams, profile photos.
- Roles: `users.role` (`owner` / `staff`) and `users.is_active`. Web access control is layered: `auth` middleware → `EnsureOwner` middleware on owner-only routes (`/staff`, `/stock-history`) → **Policies** (`ProductPolicy`, `CategoryPolicy`, `StockMovementPolicy`, `UserPolicy`) → `$this->authorize()` inside every Livewire action.
- Login is rate-limited (5 attempts / minute per e-mail + IP). Passwords are hashed (bcrypt).

## 03. API Authentication – Laravel Sanctum

- `POST /api/login` returns a **bearer token** (`token`, `token_type`, `expires_at`, `abilities`, `user`). The token is shown once; only its SHA-256 hash is stored; it starts with `sst_` so leaked tokens can be detected by secret scanners.
- Tokens **expire after 7 days** (`SANCTUM_EXPIRATION`, in minutes), are limited to 10 per user and one per device name, and are revoked on logout, password change, deactivation or deletion.
- **Abilities (least privilege):** owner tokens get `*`; staff tokens get `products:read`, `categories:read`, `stock:write`. Each route requires an ability **and** the user's role policy must agree.
- Every protected route runs `throttle:api` (120/min per user) → `auth:sanctum` → `api.active` → `abilities:…`.

## 04. External Libraries – Livewire

Livewire 3 builds the whole interface as server-driven components, so pages update without writing a separate JavaScript front-end:

| Component | Purpose |
| :--- | :--- |
| `Dashboard` | Cached statistics (5 min), recent movements, LKR/USD valuation |
| `ProductsList` | Product CRUD in modals, search, category/status filters, image upload (`WithFileUploads`), pagination |
| `CategoriesList` | Category CRUD |
| `StockIn` / `StockOut` | Record movements through `StockService` |
| `StockHistory` | Owner-only audit log with filters |
| `LowStockAlerts` | Products at or below threshold |
| `StaffManagement` | Owner creates / (de)activates / deletes staff |

Other libraries: Cloudinary PHP SDK (image CDN), Tailwind CSS (+forms/typography plugins), Vite (asset build), Laravel Sanctum, Fortify.

---

# API Extension & Integration

## 01. REST API Endpoints

Base path: `/api` (always answers JSON). `Authorization: Bearer <token>` is required except for login.

| Method | Endpoint | Who / ability | Purpose |
| :--- | :--- | :--- | :--- |
| POST | `/api/login` (alias `/api/sanctum/token`) | public, 5/min per e-mail+IP | Obtain a token |
| GET | `/api/me` | any valid token | Current user + abilities |
| POST | `/api/logout` / `/api/logout-all` | any | Revoke this token / all my tokens |
| GET | `/api/tokens` | any | List my tokens (never shows token values) |
| DELETE | `/api/tokens/{id}` | any | Revoke one of my tokens |
| GET | `/api/products` | `products:read` | List, `?search=`, `?category_id=`, `?per_page=` |
| GET | `/api/products/{id}` | `products:read` | One product |
| GET | `/api/low-stock` | `products:read` | Products at/below threshold |
| POST | `/api/products` | `products:write` (owner) | Create (multipart for image) |
| PUT | `/api/products/{id}` | `products:write` (owner) | Update |
| DELETE | `/api/products/{id}` | `products:write` (owner) | Soft delete |
| GET | `/api/categories`, `/api/categories/{id}` | `categories:read` | Read |
| POST / PUT / DELETE | `/api/categories[/{id}]` | `categories:write` (owner) | Create / update / delete |
| POST | `/api/stock-movements` | `stock:write` (staff + owner) | Record Stock In / Out |
| GET | `/api/stock-movements` | `stock:history` (owner) | Audit log |
| GET / POST / DELETE | `/api/staff[/{id}]` | `staff:manage` (owner) | List / create / deactivate staff |

## 02. CRUD Operations via API

| CRUD | Request | Success |
| :--- | :--- | :--- |
| Create | `POST /api/products` `{category_id, name, sku, selling_price, quantity, low_stock_threshold}` | `201` + `ProductResource` |
| Read | `GET /api/products/5` | `200` `{ data: {…} }` |
| Update | `PUT /api/products/5` | `200` |
| Delete | `DELETE /api/products/5` | `200` (soft delete) |
| Business action | `POST /api/stock-movements` `{product_id, type:"in\|out", quantity, reason, note?}` | `201` |

A product resource contains: `id, name, sku, description, selling_price, base_currency, selling_price_usd, quantity, low_stock_threshold, is_low_stock, stock_status, inventory_value, has_image, image_url, category, created_at`.

## 03. Validation and Error Handling

Rules (examples): product `sku` `required|string|max:50|unique`, `selling_price` `numeric|min:0`, `quantity` `integer|min:0`, `image` `image|max:2048`; stock movement `quantity` `integer|min:1`, `reason` must be one of the allowed reasons **for that type** (in: restock, adjustment; out: sale, damage, adjustment).

| Situation | HTTP status | Body |
| :--- | :--- | :--- |
| Success (create) | `201` | resource / message |
| Validation failed | `422` | `{ "message": "...", "errors": { "field": ["..."] } }` |
| Stock Out more than available | `422` | `{ "message": "Cannot perform stock out. Requested: 50, Available: 10" }` |
| No / invalid / expired token | `401` | `{ "message": "Unauthenticated.", "hint": "…" }` + `WWW-Authenticate: Bearer` |
| Role or ability not allowed, inactive account | `403` | `{ "message": "…" }` |
| Unknown record / route | `404` | `{ "message": "…" }` |
| Too many requests | `429` | + `Retry-After` header |

All errors are JSON even without an `Accept` header (`ApiDefaults` middleware + exception handling in `bootstrap/app.php`). *While preparing this report a bug was found and fixed: Stock Out for more than the available quantity used to return `500`; it now returns `422` (tests: `ApiSecurityTest`).*

## 04. Pagination Support

List endpoints use Laravel's paginator through API Resources. Query: `?page=2&per_page=20` (default 15, **clamped to 1–100**). Response shape:

```json
{ "data": [ … ],
  "links": { "first": "…?page=1", "last": "…", "prev": null, "next": "…?page=2" },
  "meta":  { "current_page": 1, "per_page": 15, "total": 42, "last_page": 3, "from": 1, "to": 15 } }
```

## 05. Postman Testing Evidence

**[INSERT screenshots]** — suggested set (each with the status code and response visible):

| # | Request | Expect |
| :-: | :--- | :--- |
| 1 | `POST /api/login` (owner) | `200`, token, abilities `["*"]` |
| 2 | `GET /api/products` without token | `401` |
| 3 | `GET /api/products?per_page=5` with token | `200`, `meta.per_page = 5` |
| 4 | `POST /api/products` valid | `201` |
| 5 | `POST /api/products` with duplicate SKU / empty name | `422` with `errors` |
| 6 | `PUT /api/products/{id}` | `200` |
| 7 | `DELETE /api/products/{id}` | `200` |
| 8 | `POST /api/stock-movements` out, quantity too large | `422` |
| 9 | Log in as **staff**, `POST /api/products` | `403` |
| 10 | Log in as staff, `GET /api/stock-movements` | `403` |
| 11 | `POST /api/logout`, then reuse the token | `401` |

Use Postman's *Authorization → Bearer Token*; set `Accept: application/json` (optional, the API forces JSON).
The same scenarios are automated in `tests/Feature/ApiSecurityTest.php` and `SanctumApiTest.php`.

---

# Security Documentation & Implementation

*(Complete detail — threat register, attack walk-throughs, vulnerable-vs-safe code, manual demos: **`docs/SECURITY.md`**.)*

## 01. Security Threats Identified (Threat Model)

Method: **STRIDE** applied to the data-flow *browser / mobile app → middleware → Livewire or API controller → policy → Eloquent → MySQL*. Everything that crosses the internet boundary (form fields, query strings, JSON, headers, URL ids, uploads, Livewire state) is treated as **untrusted**.

**Assets:** owner account / API token, stock quantities and the audit ledger, prices, user data, secrets (`APP_KEY`, DB, API keys), availability.
**Attackers considered:** anonymous internet user, malicious website (via the victim's browser), malicious staff member, holder of a stolen token, careless misconfiguration.

Each threat is rated **Likelihood × Impact** (L/M/H); "residual" is the risk left *after* the mitigation.

| ID | Threat | How an attacker would exploit it | L × I | Residual |
| :-- | :--- | :--- | :-: | :-: |
| T1 | **SQL injection** | Types `' OR 1=1 --` or `'; DROP TABLE products; --` into a search box / API parameter hoping it is pasted into SQL | H × H | Low |
| T2 | **CSRF** | A malicious website auto-submits a form to the shop's URL; the logged-in owner's browser attaches the session cookie | M × H | Low |
| T3 | **XSS** | Saves `<script>…</script>` as a product name to run code in the owner's browser | M × H | Low |
| T4 | **Brute force / credential stuffing** | Scripted password guessing against `/login` and `/api/login` | H × H | Low–Med |
| T5 | **Broken access control / privilege escalation** | Staff calls owner URLs/endpoints, edits ids, adds `role=owner` to a request | H × H | Low |
| T6 | **Stolen or leaked API token** | Token found in a log, URL or lost device | M × H | Low–Med |
| T7 | **Race condition** | Two staff sell the last unit at the same instant → negative stock | M × M | Low |
| T8 | **Malicious upload** | Non-image or huge file | M × M | Low |
| T9 | **Information leakage** | Debug mode in production, secrets in Git, passwords by e-mail | M × H | Med |
| T10 | **Clickjacking / MIME sniffing** | Site embedded in a hidden iframe | L × M | Low |
| T11 | **Denial of service** | Request flooding, huge `per_page`, `%%%%` search wildcards | M × M | Low–Med |
| T12 | **Repudiation** | Staff denies or alters a stock change | M × M | Low |
| T13 | **Open self-registration** | Anyone creates a (staff) account | H × M | Med |
| T14 | **Eavesdropping** | Credentials sent over plain HTTP | M × H | Low |
| T15 | **Vulnerable dependencies** | Known CVE in a package | M × H | Med |

## 02. Mitigation Strategies Implemented

| Threat | Mitigation | Where |
| :--- | :--- | :--- |
| SQL injection | Eloquent / PDO **bound parameters** (SQL text and data are sent separately); one central LIKE helper that binds the term, **escapes `%`/`_` wildcards**, casts to string and caps at 100 chars; no concatenated SQL anywhere; raw SQL only with constants; route-model binding; validation; `$fillable` | `App\Support\Search`, `Product` / `Category` / `User` / `Supplier` scopes |
| CSRF | Laravel CSRF token on every state-changing web request (`@csrf`, `csrf-token` meta tag, Livewire `X-CSRF-TOKEN`) → forged request gets **419**; `SameSite=Lax` + `HttpOnly` cookie; no state change on `GET`; API uses Bearer tokens, never cookies | `web` middleware group (`ValidateCsrfToken`), `config/session.php`, Blade forms |
| XSS | Blade `{{ }}` auto-escaping, validation, `HttpOnly` cookie, `nosniff`, Content-Security-Policy | views, `SecurityHeaders` |
| Brute force | Web login 5/min per e-mail+IP; API login 5/min per e-mail+IP and 20/min per IP; identical `401` for unknown e-mail / wrong password / inactive account | `FortifyServiceProvider`, `AppServiceProvider` |
| Access control | 3 layers: route middleware, **policies**, **token abilities**; `is_active` checked on every API request | `routes/*.php`, `app/Policies`, `EnsureApiUserIsActive` |
| Privilege escalation | `role` is never read from input (staff are always created as `staff`) | `InviteStaff`, `StaffApiController` |
| Token theft | 7-day expiry (configurable), SHA-256 storage, `sst_` prefix, revoked on password change / deactivation / logout, never accepted in the query string | `config/sanctum.php`, `AuthController` |
| Race condition | `DB::transaction` + `lockForUpdate()` | `StockService` |
| Upload abuse | `image\|max:2048` validation, served with `nosniff` | `ProductsList`, `ProductApiController` |
| Information leakage | `.env` git-ignored, `no-store` cache header on API, JSON-only API errors, invitation link instead of an e-mailed password, hidden model attributes | `.gitignore`, `ApiResponseHeaders`, `User::$hidden` |
| Clickjacking etc. | `X-Frame-Options`, CSP, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, HSTS over HTTPS | `SecurityHeaders` middleware |
| DoS | `throttle:api` 120/min per user, `per_page` ≤ 100, search term ≤ 100 chars | `AppServiceProvider`, `Controller`, `Search` |

### CSRF in detail

**The attack.** Browsers attach cookies automatically to every request sent to a site, whichever page triggered it. So while the owner is logged in to `stock.example.com`, a hidden form on `evil.example` can `POST` to `https://stock.example.com/staff`; the cookie is attached and a server that checks only "is there a valid session?" obeys. The attacker never sees the cookie — they only need the victim to open a page.

```html
<!-- attacker's page -->
<form id="f" action="https://stock.example.com/staff" method="POST">
  <input name="email" value="mallory@evil.example">
</form>
<script>document.getElementById('f').submit()</script>
```

**The Laravel defence.** Laravel stores a secret random token in the session and refuses any `POST/PUT/PATCH/DELETE` that does not echo it back (form field `_token` or header `X-CSRF-TOKEN`). The attacker's page cannot read the token (same-origin policy), so the forged request is answered with **HTTP 419 Page Expired** and nothing runs.

```blade
<form method="POST" action="{{ route('staff.activate.store', $token) }}">
    @csrf   {{-- renders <input type="hidden" name="_token" value="..."> --}}
    ...
</form>
```
Layered on top: `SameSite=Lax` (the browser does not even send the cookie on a cross-site `POST`), and the API ignores cookies entirely (Bearer tokens), so it cannot be forged cross-site.

### SQL injection in detail

**The attack.** If user text is glued into the SQL string, the database cannot tell data from commands:

```php
// ❌ VULNERABLE
DB::select("SELECT * FROM products WHERE name LIKE '%$term%'");
```

| Input | SQL the database receives | Result |
| :--- | :--- | :--- |
| `hammer` | `… LIKE '%hammer%'` | normal search |
| `' OR '1'='1` | `… LIKE '%' OR '1'='1%'` | **every row** is returned |
| `'; DROP TABLE products; --` | `… LIKE '%'; DROP TABLE products; --%'` | **table deleted** |
| `' UNION SELECT id,email,password,… FROM users --` | `… UNION SELECT … FROM users --` | **user table dumped** |

**The Laravel defence.** Eloquent / the query builder use PDO *prepared statements*: the SQL text is parsed first with a `?` placeholder, and the value is sent separately as data.

```php
// ✅ SAFE — SQL sent: select * from products where name like ?   Bindings: ["%' OR '1'='1%"]
Product::where('name', 'like', "%$term%")->get();
```
The payload is just a string to search for, so it matches nothing. Limits to remember: bound parameters protect *values*, not column names or `ORDER BY` — those must come from code or a whitelist, never from the request; and `whereRaw("... $input")` / `DB::select("... $input")` are unsafe, `whereRaw('... ?', [$input])` is safe. This project's search scopes all go through `App\Support\Search`, which also escapes LIKE wildcards.

**Known remaining risks (stated openly):** public self-registration is enabled, so anyone can create a *staff* account (never an owner); two-factor authentication is not enabled; the Content-Security-Policy still allows inline/eval scripts because Livewire and Alpine need them; `trustProxies` trusts all proxies; any secret that was ever committed to Git history (e.g. an earlier Cloudinary key) must be rotated because deleting it from the code does not remove it from history. Recommendations are in `docs/SECURITY.md` §6.

## 03. Security Tools & Testing

| Tool | Use |
| :--- | :--- |
| **PHPUnit** (via `php artisan test`) | 188 automated tests (174 pass, 14 deliberately skipped) including a dedicated security suite |
| Laravel built-ins | CSRF middleware, Gates/Policies, RateLimiter, Hash, Sanctum, Eloquent bindings, Blade escaping |
| **Postman** / `curl` | Manual security scenarios (401/403/419/422/429), attack demos in `docs/SECURITY.md` §5 |
| `composer audit` / `npm audit` | Dependency vulnerability checks (run before submission and each release) |
| Browser developer tools | Verify response headers (`X-Frame-Options`, `Content-Security-Policy`, `Set-Cookie` flags) |
| TablePlus | Confirm that tokens are stored hashed and no plaintext passwords exist |

## 04. Test Cases (Security)

Run: `php artisan test` → **174 passed, 14 skipped** (the skips are Jetstream's stock tests for features this project does not enable, e.g. e-mail verification, 2FA, teams). `php artisan test --filter=WebSecurityTest` runs the 28 tests below.

| Test file | Tests | Examples of what is proved |
| :--- | :-: | :--- |
| `WebSecurityTest` | 28 | **CSRF:** forged POST → **419**; wrong token → 419; right token (field or header) accepted; login, invitation and Livewire endpoints protected; forms contain `_token`; `GET /logout` → 405; cookie `HttpOnly` + `SameSite=lax`; API unreachable with a cookie session. **SQL injection:** 6 payloads (tautology, comment, `DROP TABLE`, `UNION SELECT`, quotes, backslash) through both the API and the web search box return nothing and change nothing; payload travels as a *binding*, never in the SQL text; `%`/`_` matched literally; array/oversized input cannot crash the API; malicious URL id → 404; Supplier/Category/User search safe. **XSS:** `<script>` in a product name is escaped. **Headers:** present on web and API; HSTS only over HTTPS |
| `ApiSecurityTest` | 34 | Token has expiry/abilities/prefix and is stored hashed; tokens expire; same generic 401 for wrong password/unknown e-mail/inactive; login rate limit → 429; token cap per user; no token in query string; browser session cannot call API; **every route rejects anonymous requests**; every `/api` route has `auth:sanctum` + active-check + throttle; staff vs owner abilities; logout/logout-all/revoke by id (never another user's); deactivation, deletion and password change revoke tokens; Stock Out too large → 422 |
| `AuthorizationTest` | 6 | Staff cannot create/edit/delete products, categories, staff |
| `StaffInvitationTest` | 11 | Single-use invitation links, no password e-mailed |
| `StockServiceTest` | 5 | Stock never negative; over-withdrawal refused |
| `EloquentFeaturesTest` | 28 | Relationships, scopes, accessors/mutators |
| `LivewireComponentsTest`, `AuthenticationTest`, `PasswordResetTest`, `RegistrationTest`, … | rest | UI components and Jetstream flows |

---

# Hosting & Deployment

> I cannot see your Railway dashboard, so confirm the **[CONFIRM]** items against it.

## 01. Hosting Platform

- **Railway** (platform-as-a-service). Services: **web** (the Laravel app, built from the GitHub repository), **MySQL** (database service). For automated e-mail add a **worker** service (`php artisan queue:work --tries=3 --sleep=3 --max-time=3600`) and a **scheduler** service (`php artisan schedule:work`) built from the same repository. **[CONFIRM which exist]**
- Source control: GitHub `ramiru-nonis/Stock-track`; Railway redeploys on push. **[CONFIRM]**

## 02. Environment Configuration

Secrets and settings live in **Railway service variables**, never in Git (`.env` is git-ignored; `.env.example` documents every key):

| Variable | Purpose |
| :--- | :--- |
| `APP_NAME`, `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY`, `APP_URL=https://…` | Application basics |
| `DB_*` or Railway `MYSQL*` / `MYSQL_URL` | Database (the config falls back to Railway's variable names) |
| `SESSION_SECURE_COOKIE=true`, `SESSION_SAME_SITE=lax`, `SESSION_DRIVER=database` | Session safety |
| `QUEUE_CONNECTION=database`, `CACHE_STORE=database` | Queue / cache |
| `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | SMTP (Mailtrap) |
| `SCHEDULE_TIMEZONE=Asia/Colombo` | When scheduled e-mails fire |
| `EXCHANGE_RATE_API_KEY`, `CLOUDINARY_CLOUD_NAME`, `CLOUDINARY_API_KEY`, `CLOUDINARY_API_SECRET` | External services |
| `SANCTUM_EXPIRATION=10080`, `SANCTUM_TOKEN_PREFIX=sst_` | API tokens |

## 03. HTTPS & Secure Communication

- Railway terminates TLS and provides an `https://` domain with a managed certificate. **[CONFIRM your URL starts with https]**
- `bootstrap/app.php` trusts the proxy headers (`trustProxies`) so Laravel knows the original request was HTTPS; `AppServiceProvider` calls `URL::forceScheme('https')` when `APP_ENV=production`, so generated links, assets and e-mail links use HTTPS.
- `SecurityHeaders` sends `Strict-Transport-Security` on HTTPS requests; session cookies are `Secure` when `SESSION_SECURE_COOKIE=true`.
- Traffic to MySQL stays on Railway's private network; SMTP and API calls to Cloudinary / ExchangeRate-API are HTTPS/TLS.

## 04. Database Migrations on Deployment

- Schema changes ship as migration files. After each deploy run `php artisan migrate --force` (the `--force` flag is required in production). Best practice: put it in Railway's **pre-deploy command** so it runs before the new version starts. **[CONFIRM how you run it]**
- Initial data: `php artisan db:seed` creates the demo owner and staff accounts — **change their passwords or delete them on the live system**.
- Migrations are reversible (`down()`), versioned in Git, and tested implicitly because the test suite builds the schema from them on every run.

## 05. Production Configuration

Checklist (details in `docs/SECURITY.md` §7):

- [ ] `APP_ENV=production`, `APP_DEBUG=false` (no stack traces for visitors)
- [ ] Unique `APP_KEY`; `.env` never committed
- [ ] HTTPS only; `SESSION_SECURE_COOKIE=true`
- [ ] `php artisan config:cache`, `route:cache`, `view:cache`; `composer install --no-dev --optimize-autoloader`; `npm run build` (assets are built, not served by Vite dev)
- [ ] Queue worker and scheduler services running (otherwise no e-mail)
- [ ] Mailtrap token rotated; SMTP/API keys only in Railway variables
- [ ] Self-registration disabled, demo passwords changed
- [ ] Logs at `warning` level or higher (`LOG_LEVEL`), `storage` writable

---

# References

- Laravel 12 Documentation — https://laravel.com/docs/12.x (Eloquent, Migrations, Validation, Authorization, Queues, Task Scheduling, Mail, Notifications, Rate Limiting, CSRF Protection)
- Laravel Jetstream — https://jetstream.laravel.com
- Laravel Fortify — https://laravel.com/docs/12.x/fortify
- Laravel Sanctum — https://laravel.com/docs/12.x/sanctum
- Livewire 3 Documentation — https://livewire.laravel.com
- Tailwind CSS — https://tailwindcss.com/docs
- Cloudinary PHP SDK — https://cloudinary.com/documentation/php_integration
- ExchangeRate-API — https://www.exchangerate-api.com/docs
- Mailtrap Documentation — https://docs.mailtrap.io
- Railway Documentation — https://docs.railway.com
- OWASP Top 10 — https://owasp.org/www-project-top-ten/ ; OWASP CSRF and SQL Injection Prevention Cheat Sheets — https://cheatsheetseries.owasp.org
- PHPUnit — https://phpunit.de ; Postman Learning Center — https://learning.postman.com
- Project repository — https://github.com/ramiru-nonis/Stock-track
