# 📦 Simple Stock Track

<p align="center">
  <strong>Modern Multi-Role Inventory Management System & REST API</strong>
</p>

---

## 📖 Project Overview

**Simple Stock Track** is a full-featured, multi-role web application and REST API for inventory tracking and warehouse management built with **Laravel 12**, **Livewire 3**, **Alpine.js**, and **Tailwind CSS**.

The system enables businesses to maintain real-time visibility over product stocks, track all inventory movements (Stock In / Stock Out), receive low-stock alerts, convert financial valuations between LKR and USD, and manage staff accounts securely with strict Role-Based Access Control (RBAC).

---

## 💼 Business Problem

Small and medium-sized retail businesses face significant operational risks:
- **Inventory Discrepancies**: Lack of transaction history leads to unaccounted stock loss or theft.
- **Stockouts & Overstocking**: Inability to monitor threshold limits results in missed sales or tied-up capital.
- **Role & Security Risks**: Non-administrative staff having unrestricted access to modify pricing or delete products.
- **Multi-Currency Calculation Overhead**: Difficulty viewing business valuation in both local (LKR) and foreign (USD) currencies.

**Simple Stock Track** solves these challenges by enforcing atomic inventory movements, automated low-stock notifications, role-restricted administrative features, audit logs, dual-currency reporting, and a robust REST API for external integrations.

---

## 👥 Role Capabilities

### 👑 Owner Capabilities
- **Product Management**: Full CRUD (Create, Read, Update, Soft-Delete) for products, SKUs, pricing, threshold limits, and images.
- **Category Management**: Create, edit, and delete product categories.
- **Financial Analytics**: View total inventory valuation in both LKR and real-time USD.
- **Audit Logs (`/stock-history`)**: Access complete, filterable movement history (Date Range, User, Type, Reason, Notes).
- **Staff Administration (`/staff`)**: Create staff accounts, toggle active/inactive status, and delete staff accounts.

### 👷 Staff Capabilities
- **Inventory Dashboard**: View product counts, category counts, low-stock warnings, and basic metrics.
- **Stock In (`/stock-in`)**: Record incoming stock shipments with reason notes.
- **Stock Out (`/stock-out`)**: Record outgoing stock dispatches with quantity validation.
- **Low Stock Alerts (`/low-stock`)**: View real-time alert lists for products at or below their low-stock threshold.
- **Access Restrictions**: Restricted from editing product prices, deleting items, viewing staff management, or accessing owner-only history logs.

---

## 🛠️ Technology Stack

- **Backend Framework**: Laravel 11.x
- **Frontend Engine**: Livewire 3.x, Alpine.js, Blade Views
- **Styling**: Tailwind CSS + Custom Dark/Light Theme System (WCAG AA Contrast Compliant)
- **Authentication & Security**: Laravel Jetstream + Fortify + Sanctum API Tokens
- **Database & Storage**: MySQL / SQLite, dual-tier Cloudinary CDN & MySQL BLOB image storage engine
- **Third-Party Services**: ExchangeRate-API (live LKR/USD rates), Cloudinary API (cloud media storage)

---

## 📋 System Requirements

- **PHP**: `>= 8.2` (Extensions: `OpenSSL`, `PDO`, `Mbstring`, `Tokenizer`, `XML`, `Ctype`, `JSON`, `GD` / `Fileinfo`)
- **Composer**: `>= 2.x`
- **Node.js**: `>= 18.x` & **NPM**: `>= 9.x`
- **MySQL**: `>= 8.0` or **MariaDB**: `>= 10.4`

---

## 🚀 Installation & Setup

### 1. Clone Repository & Install Dependencies
```bash
git clone https://github.com/ramiru-nonis/Stock-track.git
cd simplestocktrack
composer install
npm install
```

### 2. Environment Configuration
Copy the example environment file and generate the application key:
```bash
cp .env.example .env
php artisan key:generate
```

### 3. MySQL Database Configuration
Configure your database connection in `.env`:
```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=simplestocktrack
DB_USERNAME=root
DB_PASSWORD=
```

#### MySQL Packet Size Configuration
For storing high-resolution image fallbacks in MySQL BLOB storage, ensure MySQL's `max_allowed_packet` is set to 64MB:
- **XAMPP (`my.ini`)**: Set `max_allowed_packet=64M` under `[mysqld]`.
- **Runtime SQL execution**:
  ```sql
  SET GLOBAL max_allowed_packet=67108864;
  ```

---

## 🗄️ Migrations & Database Seeding

Run database migrations and seed default administrative and staff user accounts:
```bash
php artisan migrate --seed
```

### Default Credentials
| Role | Email | Password |
| :--- | :--- | :--- |
| **Owner** | `owner@example.com` | `password` |
| **Staff** | `staff@example.com` | `password` |

---

## 🌐 Running Development Servers

### 1. Run Asset Compiler (Vite)
```bash
npm run dev
```

### 2. Run Laravel Local Server
```bash
php artisan serve
```
Access the application at `http://localhost:8000`.

---

## 🔄 Queue Worker & Scheduler Instructions

### Running Queue Worker
If asynchronous background jobs are enabled for notifications or heavy tasks:
```bash
php artisan queue:work
```

### Running Task Scheduler
To trigger scheduled tasks (e.g. currency rate refresh or periodic cleanup):
```bash
php artisan schedule:run
```
*For production servers, add the following cron entry:*
```cron
* * * * * cd /path-to-your-project && php artisan schedule:run >> /dev/null 2>&1
```

---

## 💱 ExchangeRate-API Environment Setup

The application fetches real-time currency conversion rates (LKR to USD).

1. Register for a free API key at [ExchangeRate-API](https://www.exchangerate-api.com/).
2. Add your credentials to `.env`:
   ```env
   EXCHANGE_RATE_API_KEY=your_api_key_here
   SHOP_BASE_CURRENCY=LKR
   SHOP_TARGET_CURRENCY=USD
   ```
3. `ExchangeRateService` caches conversion rates for 5 minutes to optimize performance and prevent rate-limiting, falling back safely if offline.

---

## ☁️ Cloudinary Image Configuration

Product images support dual-mode storage (Cloudinary CDN + Local DB BLOB):

1. Register at [Cloudinary](https://cloudinary.com/) and copy your credentials.
2. Add credentials to `.env`:
   ```env
   CLOUDINARY_CLOUD_NAME=your_cloud_name
   CLOUDINARY_API_KEY=your_api_key
   CLOUDINARY_API_SECRET=your_api_secret
   ```

---

## 🔑 Sanctum / REST API Usage

All API paths start with `/api`. The API is **bearer-token only**: a logged-in website session does not open it.

### 1. Required request headers

| Header | Value | When |
| :--- | :--- | :--- |
| `Authorization` | `Bearer <token>` | Every request except login. The word `Bearer` and the space are required. |
| `Accept` | `application/json` | Always (the API answers JSON even without it, but send it). |
| `Content-Type` | `application/json` (or `multipart/form-data` when uploading an image) | Requests with a body. |

Tokens are accepted **only** in the `Authorization` header — never in the URL (`?api_token=`), which would end up in server logs and browser history.

### 2. Authenticate & obtain a token
```bash
curl -X POST https://your-app.test/api/login \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"email":"owner@shop.com","password":"password","device_name":"warehouse-tablet"}'
```
**Response**:
```json
{
  "token": "1|sst_2Xk9...",
  "token_type": "Bearer",
  "abilities": ["stock:read", "stock:write", "catalog:write", "staff:manage"],
  "expires_at": "2026-12-19T11:35:13+00:00",
  "user": { "id": 1, "name": "Shop Owner", "role": "owner", "is_active": true }
}
```
- **Save the token now** — only a hash is stored, so it cannot be shown again.
- Tokens expire after `SANCTUM_EXPIRATION` minutes (default 7 days); log in again to get a new one.
- `device_name` is optional (max 100 chars). Logging in again with the same name replaces that device's token; a user keeps at most 10 tokens.
- Login is limited to 5 attempts per minute per e-mail + IP (`429` + `Retry-After` when exceeded).
- Accounts with two-factor authentication enabled cannot get a token from a password alone (`403`).

### 3. Call a protected endpoint
```bash
curl https://your-app.test/api/products \
  -H "Accept: application/json" \
  -H "Authorization: Bearer 1|sst_2Xk9..."
```

### 4. What a request must pass

Every private route sits inside this group in [`routes/api.php`](routes/api.php); only `/api/login` (and its alias) is outside it:

```php
Route::middleware(['auth:sanctum', 'api.token', 'api.active', 'throttle:api'])->group(function () {
    Route::get('/products', [ProductApiController::class, 'index'])->middleware('abilities:stock:read');
    // ...
});
```

1. **Valid token** (`auth:sanctum`, `api.token`) — exists, not expired, sent as a bearer header (a website cookie session is refused) → otherwise `401` with `WWW-Authenticate: Bearer`.
2. **Active account** — a deactivated user is refused (`403`) and their tokens are revoked.
3. **Token ability** — the token must have been issued with the ability the route needs → otherwise `403` listing `required_abilities`.
4. **Role policy** — e.g. only owners may change products → otherwise `403`.

| Ability | Grants | Issued to |
| :--- | :--- | :--- |
| `stock:read` | List / view products, categories, low stock (and movements, for owners) | Owner, Staff |
| `stock:write` | Record stock in / out | Owner, Staff |
| `catalog:write` | Create / update / delete products and categories | Owner |
| `staff:manage` | List, invite and remove staff | Owner |

### 5. Endpoints

| Method | Endpoint | Description | Ability | Role |
| :--- | :--- | :--- | :--- | :--- |
| `POST` | `/api/login` | Exchange e-mail + password for a token (alias: `/api/sanctum/token`) | — | any |
| `GET` | `/api/me` | Current user and this token's abilities / expiry | any token | any |
| `POST` | `/api/logout` | Revoke **this** token | any token | any |
| `POST` | `/api/logout-all` | Revoke **all** your tokens | any token | any |
| `GET` | `/api/tokens` | List your tokens (device name, abilities, last used, expiry — never the secret) | any token | any |
| `DELETE` | `/api/tokens/{id}` | Revoke one of your tokens (e.g. a lost phone) | any token | any |
| `GET` | `/api/products` | List products (`search`, `category_id`, `per_page`) | `stock:read` | Owner / Staff |
| `GET` | `/api/products/{id}` | Product details | `stock:read` | Owner / Staff |
| `POST` | `/api/products` | Create a product | `catalog:write` | Owner |
| `PUT` | `/api/products/{id}` | Update a product | `catalog:write` | Owner |
| `DELETE` | `/api/products/{id}` | Soft-delete a product | `catalog:write` | Owner |
| `GET` | `/api/low-stock` | Products at or below their threshold | `stock:read` | Owner / Staff |
| `GET` | `/api/categories` | List categories | `stock:read` | Owner / Staff |
| `GET` | `/api/categories/{id}` | Category details | `stock:read` | Owner / Staff |
| `POST` / `PUT` / `DELETE` | `/api/categories[/{id}]` | Create / update / delete a category | `catalog:write` | Owner |
| `GET` | `/api/stock-movements` | List stock audit movements | `stock:read` | Owner |
| `POST` | `/api/stock-movements` | Record Stock In / Stock Out | `stock:write` | Owner / Staff |
| `GET` | `/api/staff` | List staff members | `staff:manage` | Owner |
| `POST` | `/api/staff` | Invite a staff member | `staff:manage` | Owner |
| `DELETE` | `/api/staff/{id}` | Deactivate a staff member (revokes their tokens) | `staff:manage` | Owner |

### 6. Limits & errors

| Status | Meaning |
| :--- | :--- |
| `401` | Missing, malformed, expired or revoked token. |
| `404` | No such record (another user's token id also gives this). |
| `403` | Valid token, but the account is deactivated, or the token / role is not allowed to do this. |
| `422` | Validation failed (`errors` lists the fields). |
| `429` | Rate limit hit — wait `Retry-After` seconds. Limits: login 5/min per e-mail + IP (20/min per IP); everything else 120/min per user; failed authentication (`401`) 30/min per IP. |

Tokens are revoked automatically when the account is deactivated or deleted, or its password or role changes.
`per_page` is capped at 100. Responses are sent with `Cache-Control: no-store`.
Browser JavaScript on another origin is blocked by CORS unless its origin is listed in `CORS_ALLOWED_ORIGINS` (mobile apps, curl and server-to-server calls are unaffected).

---

## 🧪 Running Automated Tests

Run the full PHPUnit / Pest automated test suite:
```bash
php artisan test
```
**Test Results**:
```text
Tests:    14 skipped, 182 passed (751 assertions)
Status:   100% PASSING
```

---

## 🏛️ Architecture & Security Overview

### Architecture Highlights
- **Domain Service Layer**: Decoupled business logic inside [`StockService`](file:///c:/Users/Ramir/simplestocktrack/app/Services/StockService.php), [`CloudinaryService`](file:///c:/Users/Ramir/simplestocktrack/app/Services/CloudinaryService.php), and [`ExchangeRateService`](file:///c:/Users/Ramir/simplestocktrack/app/Services/ExchangeRateService.php).
- **Policy Authorization**: Policy classes ([`ProductPolicy`](file:///c:/Users/Ramir/simplestocktrack/app/Policies/ProductPolicy.php)) and middleware ([`EnsureOwner`](file:///c:/Users/Ramir/simplestocktrack/app/Http/Middleware/EnsureOwner.php)) enforce fine-grained access control.
- **Fail-Safe Image Engine**: Prefers Cloudinary CDN delivery; falls back gracefully to MySQL database BLOB storage without breaking user experience.

---

## 🛡️ SECURITY

> Full documentation — threat model, attack walk-throughs, vulnerable-vs-safe code and test evidence — is in **[`docs/SECURITY.md`](docs/SECURITY.md)**.

### Threat model (summary)
Method: **STRIDE** over the flow *browser / API client → middleware → Livewire or API controller → policy → Eloquent → MySQL*. Everything crossing the internet boundary is untrusted. The 15 identified threats (SQL injection, CSRF, XSS, brute force, broken access control, token theft, race conditions, uploads, information leakage, clickjacking, DoS, repudiation, open registration, eavesdropping, vulnerable dependencies) are each rated by likelihood × impact, with the mitigation and the remaining risk, in [`docs/SECURITY.md` §1](docs/SECURITY.md#1-threat-model).

### CSRF protection
*Attack:* while the owner is logged in, a malicious website silently submits a form to this app; the browser attaches the session cookie, so the request looks genuine.
*Defence:* Laravel's CSRF middleware requires a secret per-session token (`@csrf` form field, `X-CSRF-TOKEN` header, sent automatically by Livewire) on every `POST/PUT/PATCH/DELETE`. A forged request has no token → **HTTP 419**. Backed by a `SameSite=Lax` + `HttpOnly` session cookie, no state changes on `GET`, and a cookie-less Bearer-token API.

```blade
<form method="POST" action="/login">
    @csrf   {{-- <input type="hidden" name="_token" value="..."> --}}
```

### SQL injection protection
*Attack:* typing `' OR 1=1 --` or `'; DROP TABLE products; --` into a search box so it becomes part of the SQL command.
*Defence:* Eloquent / the query builder send SQL and data separately (PDO prepared statements), so input is only ever *data*:

```php
// ❌ vulnerable:  DB::select("SELECT * FROM products WHERE name LIKE '%$term%'");
// ✅ safe:        Product::where('name', 'like', "%$term%")->get();   // SQL: ... like ?   bindings: ["%$term%"]
```
All searches go through [`App\Support\Search`](app/Support/Search.php), which binds the term, escapes `%`/`_` wildcards, and caps input length.

### Security controls

| Threat | Mitigation Used in System |
| :--- | :--- |
| **SQL Injection** | PDO bound parameters via Eloquent; central `Search` helper (bound + wildcard-escaped + length-capped); no concatenated SQL; route-model binding; validation. |
| **CSRF** | `ValidateCsrfToken` on all web routes, `@csrf` on forms, Livewire token header, `SameSite=Lax`, `HttpOnly` cookie, API uses Bearer tokens (never cookies). |
| **XSS** | Blade `{{ }}` escaping, Livewire escaping, input validation, Content-Security-Policy. |
| **Unauthorized Product Modification** | `ProductPolicy` and `EnsureOwner` middleware restrict CRUD to Owner roles. |
| **API Unauthorized Access** | Sanctum bearer tokens only (no cookies, no tokens in URLs); hashed, prefixed (`sst_`), expiring tokens; per-token abilities + role policies; deactivated users and password or role changes revoke tokens; per-device revocation; login, API and failed-authentication rate limiting; JSON-only errors; page-size cap; CORS closed by default. |
| **Brute force** | Login throttling per e-mail+IP and per IP; identical `401` for every failure reason. |
| **Clickjacking / sniffing / downgrade** | `SecurityHeaders` middleware: `X-Frame-Options`, CSP, `nosniff`, `Referrer-Policy`, `Permissions-Policy`, HSTS on HTTPS. |
| **Negative / Incorrect Stock** | `DB::transaction`, pessimistic row locking (`lockForUpdate`), validation in `StockService`. |
| **API Key Exposure** | Keys in `.env` (git-ignored); rotate any key that ever reached Git history. |
| **External API Failure** | Request timeouts, try/catch, cache fallbacks for currency conversion and media upload. |

### Proof
```bash
php artisan test --filter=WebSecurityTest   # CSRF (419), 6 SQL-injection payloads x API + web, XSS, headers — 28 tests
php artisan test                            # 182 passed, 14 skipped (Jetstream features not enabled)
```
**Known remaining risks** (open self-registration, no 2FA, CSP allows inline scripts for Livewire/Alpine) and recommendations are listed honestly in [`docs/SECURITY.md` §6](docs/SECURITY.md#6-residual-risks-and-recommendations).

---

## 📄 License

This application is open-source software licensed under the [MIT License](https://opensource.org/licenses/MIT).
