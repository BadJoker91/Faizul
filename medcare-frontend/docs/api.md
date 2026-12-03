# MedCare CRM — API Gateway Guide for Frontend and Mobile Developers

This document explains how a web frontend (React, Vue, Angular, plain JavaScript) or a
mobile app (Android, iOS, Flutter, React Native) talks to the MedCare CRM API gateway.

It is written so you can follow it step by step. Every route, every field, every error
code and every rule is listed here. If something is not in this document, the API does
not do it.

---

## Table of contents

1. [Quick start (5 minutes)](#1-quick-start-5-minutes)
2. [Base URL](#2-base-url)
3. [Request rules](#3-request-rules)
4. [Response format](#4-response-format)
5. [Authentication with JWT (read this carefully)](#5-authentication-with-jwt-read-this-carefully)
6. [Security and data-protection policies](#6-security-and-data-protection-policies)
7. [CORS (browser apps only)](#7-cors-browser-apps-only)
8. [Error codes](#8-error-codes)
9. [Route list (summary table)](#9-route-list-summary-table)
10. [Route reference (every route in detail)](#10-route-reference-every-route-in-detail)
11. [Caching (Redis) — what you will notice](#11-caching-redis--what-you-will-notice)
12. [Events (RabbitMQ) — what you will notice](#12-events-rabbitmq--what-you-will-notice)
13. [Outages and the circuit breaker](#13-outages-and-the-circuit-breaker)
14. [Allowed values (enums)](#14-allowed-values-enums)
15. [What the API does NOT do](#15-what-the-api-does-not-do)
16. [Client code examples](#16-client-code-examples)
17. [Checklist before you ship](#17-checklist-before-you-ship)

---

## 1. Quick start (5 minutes)

**Step 1 — Log in and get a token**

```bash
curl -X POST "https://<your-api-host>/api/login" \
  -H "Content-Type: application/json" \
  -d '{"username": "<username>", "password": "<password>"}'
```

Answer:

```json
{
  "data": {
    "access_token": "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJ...<shortened>",
    "token_type": "Bearer",
    "expires_in": 300,
    "expires_at": "2026-12-03T02:05:00+00:00",
    "user": {
      "id": 7,
      "tenant_id": 1,
      "username": "dr.example",
      "full_name": "Dr. Example",
      "role": "doctor"
    }
  }
}
```

**Step 2 — Call any other route with the token in the `Authorization` header**

```bash
curl "https://<your-api-host>/api/patients?q=tan" \
  -H "Authorization: Bearer <access_token>"
```

**Step 3 — Before the token expires, get a new one**

```bash
curl -X POST "https://<your-api-host>/api/refresh" \
  -H "Authorization: Bearer <access_token>"
```

**Step 4 — When you get `401`, send the user back to the login screen.**

That is the whole flow. The rest of this document explains each part in detail.

---

## 2. Base URL

All API routes start with `/api`.

| Environment       | Base URL                         |
|-------------------|----------------------------------|
| Local development | `http://localhost:8083/api`      |
| Server            | `https://<your-api-host>/api`    |

Ask the backend team for the real server host name.

The same routes are also reachable with the prefix `/api.php` (for example
`/api.php/patients`). This exists only for servers that have no URL rewrite. **Use `/api`
in your apps.**

Path rules:

- A trailing slash is ignored: `/api/patients/` is the same as `/api/patients`.
- Double slashes are collapsed: `/api//patients` is the same as `/api/patients`.
- Paths are case-sensitive: `/api/Patients` does **not** exist (404).
- `{id}` in a path must be a whole number from `1` to `2147483647`. Anything else
  (`0`, `-1`, `abc`, `12.5`, `007`) gives `404 not_found`.

---

## 3. Request rules

### 3.1 Headers to send

| Header           | When                                   | Value                                  |
|------------------|----------------------------------------|----------------------------------------|
| `Authorization`  | Every route **except** `POST /login`   | `Bearer <access_token>`                |
| `Content-Type`   | Every `POST` that has a body           | `application/json` (recommended)       |
| `Accept`         | Optional                               | `application/json`                     |

### 3.2 Request body

- Send the body as a **JSON object**: `{"field": "value"}`.
- `application/x-www-form-urlencoded` and `multipart/form-data` are also accepted, but JSON
  is recommended.
- The body must be an **object**. A JSON array (`[1,2,3]`) or a plain string gives
  `400 bad_request`.
- Broken JSON gives `400 bad_request` with message `Malformed JSON body.`
- Maximum body size: **1 MiB** (1,048,576 bytes). Larger gives `413 payload_too_large`.
- Maximum JSON nesting depth: 32 levels. No route needs more than 1.
- A non-empty body with any other content type (for example `text/plain`) gives
  `415 unsupported_media_type`.
- An empty body is always allowed (for example on `POST /refresh`).

### 3.3 How field values are read

The server reads every body field as **text**, then checks it. This means:

- Numbers can be sent as JSON numbers **or** as strings: `"amount": 50` and
  `"amount": "50"` are the same.
- `true` / `false` become `"1"` / `"0"`.
- `null`, a missing field, an array or an object all count as **empty**.

Query string values (`?q=...&status=...`) follow the same rule. Sending an array
(`?status[]=x`) counts as empty.

### 3.4 HTTP methods

- Each route accepts exactly one method (`GET` or `POST`), shown in the route list.
- Every `GET` route also answers `HEAD` (headers only, no body).
- Every known path answers `OPTIONS` with `204 No Content` and an `Allow` header. Browsers
  use this for CORS preflight; you never need to call it yourself.
- A known path with the wrong method gives `405 method_not_allowed` and an `Allow` header
  that lists the methods that work.
- An unknown path gives `404 not_found` with message `No API route matches this path.`

### 3.5 Dates and times

| Kind                     | Format                         | Example                       | Time zone                        |
|--------------------------|--------------------------------|-------------------------------|----------------------------------|
| Token times (`expires_at`, `token_expires_at`) | ISO 8601                       | `2026-12-03T02:05:00+00:00`  | **UTC**                          |
| Dates (`dob`, `issued_date`, report `from` / `to`) | `YYYY-MM-DD`                  | `2026-12-03`                  | Clinic local time (Asia/Singapore) |
| Date-times (`appointment_date`, `created_at`, `paid_at`) | `YYYY-MM-DD HH:MM:SS`          | `2026-12-03 09:30:00`         | Clinic local time (Asia/Singapore) |

Send `appointment_date` in the same `YYYY-MM-DD HH:MM:SS` format, in clinic local time.

### 3.6 Money

- Money is a JSON number in the clinic currency with 2 decimal places, for example
  `120.5` means 120.50.
- `.0` is kept on whole numbers: you will see `100.0`, not `100`.
- Always format money for display yourself (2 decimals). Do not do money maths with
  floating point in your app; show what the server returns.

---

## 4. Response format

### 4.1 Success

Every success response (except the CSV export) is JSON with this shape:

```json
{
  "data": { ... } ,
  "meta": { ... }
}
```

- `data` — the result. An **object** for one item, an **array** for a list.
- `meta` — extra information (counts, totals, filters). **Only present on some routes.**
  Do not assume it exists.

### 4.2 Error

Every error response is JSON with this shape:

```json
{
  "error": {
    "code": "validation_failed",
    "message": "amount must be a number."
  }
}
```

- `code` — a fixed, machine-readable string. **Write your `if` / `switch` logic on `code`
  and on the HTTP status.**
- `message` — a short English sentence. Safe to show to staff users. It never contains
  SQL, file paths, tokens or patient data.

### 4.3 Headers on every response

| Header                    | Value                                          | Meaning for you                                  |
|---------------------------|------------------------------------------------|--------------------------------------------------|
| `Content-Type`            | `application/json; charset=utf-8` (CSV: `text/csv; charset=utf-8`) |                                       |
| `X-Request-Id`            | 16 hex characters, e.g. `a3f19c0b7e2d4411`     | **Put this in every bug report.** The backend team uses it to find the server log line. |
| `Cache-Control`           | `no-store, max-age=0`                          | Do not cache API responses on disk.              |
| `Pragma`                  | `no-cache`                                     |                                                  |
| `X-Content-Type-Options`  | `nosniff`                                      |                                                  |
| `X-Frame-Options`         | `DENY`                                         |                                                  |
| `Content-Security-Policy` | `default-src 'none'; frame-ancestors 'none'`   |                                                  |
| `Referrer-Policy`         | `no-referrer`                                  |                                                  |

Extra headers on some responses:

| Header                | When                              | Example                                          |
|-----------------------|-----------------------------------|--------------------------------------------------|
| `Location`            | `201` from `POST /patients`       | `/api/patients/42`                               |
| `WWW-Authenticate`    | `401` responses                   | `Bearer realm="medcare-api", error="invalid_token"` |
| `Allow`               | `405` and `OPTIONS` responses     | `GET, POST, HEAD, OPTIONS`                       |
| `Retry-After`         | `503` responses                   | `30` (seconds)                                   |
| `Content-Disposition` | CSV export                        | `attachment; filename="clinic_report.csv"`       |

---

## 5. Authentication with JWT (read this carefully)

### 5.1 What a JWT is, in one paragraph

A JWT (JSON Web Token) is a long string with three parts separated by dots:
`header.payload.signature`. The server creates it when you log in and signs it with a
secret key that only the server knows. On every later request you send the token back.
The server checks the signature: if anyone changed even one character, the check fails
and the request is refused. **You cannot create or change a token yourself. You only
store it and send it back.**

### 5.2 The rules of the MedCare token

| Rule                  | Value                                                                 |
|-----------------------|-----------------------------------------------------------------------|
| Algorithm             | `HS256` (HMAC-SHA256). Every other algorithm, including `none`, is refused. |
| Lifetime              | Short. **5 minutes by default.** Always read `expires_in` from the login / refresh response; do not hard-code 300. |
| How to send it        | `Authorization: Bearer <access_token>` header. **Only** the header.    |
| Cookies               | The API never sets a cookie and **ignores** cookies. A cookie will not log you in to the API. |
| Sessions              | The API is stateless: no PHP session, no session cookie.               |
| Refresh token         | There is **no** separate refresh token. You refresh with the current, still-valid access token (`POST /refresh`). |
| Clock tolerance       | 5 seconds of clock difference between servers is accepted.            |
| Maximum token length  | 4096 characters.                                                       |

### 5.3 What is inside the token (the payload)

The payload is only base64url-encoded, **not encrypted**. Anyone who has the token can
read it. That is why it holds **no names, no usernames and no patient data**, only ids.

Example decoded payload (fake values):

```json
{
  "iss": "medcare-crm",
  "aud": "medcare-crm",
  "iat": 1764727200,
  "nbf": 1764727200,
  "exp": 1764727500,
  "jti": "9f2c4e1a7b3d5f60a1b2c3d4e5f60718",
  "sub": 7,
  "tid": 1,
  "role": "doctor"
}
```

| Claim  | Meaning                                                        |
|--------|----------------------------------------------------------------|
| `iss`  | Issuer. Always `medcare-crm`.                                  |
| `aud`  | Audience. Always `medcare-crm`.                                |
| `iat`  | Issued at (Unix seconds).                                      |
| `nbf`  | Not valid before (Unix seconds). Same as `iat`.                |
| `exp`  | Expires at (Unix seconds).                                     |
| `jti`  | Random unique id of this token (32 hex characters).            |
| `sub`  | The user's id.                                                 |
| `tid`  | The tenant id = the clinic the user belongs to.                |
| `role` | The user's role at login time.                                 |

**You do not need to decode the token.** Everything you need is in the login / refresh
response (`expires_in`, `expires_at`, `user`) and in `GET /me`. If you do decode it (for
example to read `exp`), never use it to make security decisions in the app: the server is
the only one that can verify it.

### 5.4 What the server checks on every request

For every route except `POST /login`, before your request reaches the business logic, the
gateway does all of this. If **any** step fails, you get `401`.

1. The `Authorization` header is present and looks like `Bearer <token>`.
   - Missing → `401 unauthorized`, message `Missing "Authorization: Bearer <token>" header.`
2. The token has 3 parts and is at most 4096 characters.
3. The signature is valid with the server key, using HS256 only.
4. `exp` is in the future, `nbf` and `iat` are not in the future (5 seconds tolerance).
5. `iss` and `aud` are both `medcare-crm`.
6. `exp`, `nbf`, `iat`, `jti`, `sub`, `tid` and `role` are all present; `sub` and `tid`
   are positive whole numbers.
7. **The user account is looked up in the database again**: same user id, same clinic,
   and still active.
   - Steps 2–7 failing → `401 invalid_token`, message `Invalid or expired token.`

Point 7 matters: **if an administrator disables a user, that user's very next API call
fails with `401`**, even if the token has not expired yet.

### 5.5 Where the clinic (tenant) comes from

MedCare is multi-tenant: many clinics share one system, and a clinic must never see
another clinic's data.

- The clinic is taken **only** from the verified token (`tid`).
- There is **no** `tenant_id` field in any request. If you send one in the body or the
  query string, it is ignored.
- Every list, search, create and payment is limited to the caller's clinic.
- Asking for an id that belongs to another clinic gives `404 not_found`, exactly as if it
  did not exist.

### 5.6 Token lifecycle — what your app must do

```
            ┌──────────────┐
            │  Login form  │
            └──────┬───────┘
                   │ POST /login
                   ▼
   ┌────────────────────────────────┐
   │ Store access_token in memory / │
   │ secure storage. Remember the   │
   │ expiry: now + expires_in       │
   └──────────────┬─────────────────┘
                  │
                  ▼
   ┌────────────────────────────────┐   less than 60 s left?   ┌──────────────────┐
   │ Call API with                  │ ───────────────────────► │ POST /refresh     │
   │ Authorization: Bearer <token>  │ ◄─────────────────────── │ replace the token │
   └──────────────┬─────────────────┘        new token          └──────────────────┘
                  │
                  │ any 401
                  ▼
   ┌────────────────────────────────┐
   │ Delete the token.              │
   │ Show the login form again.     │
   └────────────────────────────────┘
```

Rules:

1. **Compute expiry from `expires_in`, not from your device clock vs `expires_at`.**
   Phones often have the wrong time. Do: `expiresAtLocal = Date.now() + expires_in * 1000`
   at the moment you receive the response.
2. **Refresh early.** When less than about 60 seconds are left, call `POST /refresh`.
   Replace the stored token with the new `access_token` and the new expiry.
3. **A refresh only works while the current token is still valid.** If the token has
   already expired, `/refresh` returns `401` and the user must log in again. There is no
   other way to get a new token.
4. **On any `401`: delete the token and show the login screen.** Do not retry the same
   request with the same token.
5. **Do not log the user out on `500` or `503`.** Those mean a server problem, not a bad
   token. Show "please try again" and keep the token.
6. **Do not call `/refresh` in parallel.** If several requests notice the token is about to
   expire at the same time, let one of them refresh and make the others wait for it.
7. **Logging out** = delete the token from your app. There is no logout route. The old
   token stays technically valid on the server until it expires (a few minutes), so make
   sure it is really deleted from memory and storage.
8. **Role changes** made by an administrator are applied at the next **login**, not at
   refresh (refresh copies the role from the current token). Disabling an account is
   applied immediately (see 5.4).
9. **The old token is not cancelled by refresh.** After `/refresh` both the old and the new
   token work until each one expires. Always use the newest one.

### 5.7 Where to store the token

| Platform                | Store the token in                                                   | Never                                       |
|-------------------------|----------------------------------------------------------------------|---------------------------------------------|
| Web app (browser)       | A JavaScript variable in memory (e.g. a module variable, React context, Pinia / Redux store without persistence). | `localStorage`, `sessionStorage`, a non-HttpOnly cookie, the URL |
| Android                 | Android Keystore / EncryptedSharedPreferences                        | Plain SharedPreferences, files, logs         |
| iOS                     | Keychain                                                             | UserDefaults, files, logs                    |
| Flutter                 | `flutter_secure_storage`                                             | `shared_preferences`                         |
| React Native            | `react-native-keychain` / Expo SecureStore                           | AsyncStorage                                 |

Because the token lives only 5 minutes and there is no long-lived refresh token, a web
user who reloads the page will have to log in again. That is expected.

**Never store the user's password** to log in again automatically.

### 5.8 Login policy details

- Wrong password, unknown username and disabled account **all** give the same answer:
  `401 invalid_credentials`, message `Invalid clinic credentials.` The app must not try to
  guess which one it was.
- The server spends the same time on all three cases, so timing tells nothing either.
- Passwords are stored as bcrypt hashes on the server. Old-format passwords are upgraded
  automatically the first time the user logs in; nothing changes for the user.
- Empty or missing `username` / `password` gives `422 validation_failed`, message
  `username and password are required.`
- Always use HTTPS on real servers: the password and the token travel in the request.

---

## 6. Security and data-protection policies

These rules protect patient data (PII) and card data (PCI DSS). The server already follows
them. **Your app must follow them too.**

### 6.1 Patient identifiers are masked by the server

| Field in the database   | What the API returns                                   | Example         |
|-------------------------|--------------------------------------------------------|-----------------|
| National ID             | `national_id_masked` — `****` + last 4 characters      | `****567A`      |
| Insurance policy number | `insurance_policy_no_masked` — `****` + last 4 characters | `****8812`   |

- 4 characters or fewer → just `****`.
- Empty or missing → `null`.
- These masked fields appear **only** in `GET /patients/{id}`. The patient list never has
  them.
- **There is no route that returns the full national ID or policy number.** Do not build
  a screen that needs them.

### 6.2 Card numbers

- When recording a payment, the server keeps **only the last 4 digits** of
  `card_number`. The full number is thrown away before anything is saved, logged or sent
  anywhere.
- **Strongly recommended:** your app should send only the last 4 digits (e.g.
  `"card_number": "4242"`). Then a full card number never leaves the device.
- Never store, log, screenshot or send card numbers to analytics or crash-reporting tools.
- Never send a CVV / security code or expiry date. The API has no field for them.

### 6.3 What your app must never do

- Never write tokens, passwords, request bodies, national IDs, policy numbers or card
  numbers to logs, `console.log`, crash reports or analytics.
- Never put the token or any patient data in a URL (query strings end up in logs and
  browser history).
- Never cache API responses on disk. They contain patient data. (The server already sends
  `Cache-Control: no-store`.)
- Never send a `tenant_id`. It is ignored, and it is not your app's job.

### 6.4 What the server does with errors

- The server logs only the error type, the route name and the `X-Request-Id`. It never
  logs SQL, request bodies, tokens or patient data.
- Unexpected errors are returned as a generic `500 internal_error`. To get details, give
  the backend team the `X-Request-Id`.

### 6.5 Permissions (roles)

- Any logged-in user of a clinic can call every route listed in this document for **their
  own clinic**.
- The API does **not** limit routes by `role` today. If your app hides some screens by
  role (using `user.role`), that is a display choice only; it is not a security control.

---

## 7. CORS (browser apps only)

**Mobile apps and server-to-server calls ignore this section.** CORS only applies to
JavaScript running in a web browser on a different origin from the API.

- The API sends CORS headers **only** to browser origins that the backend team has put on
  its allow-list. If your web app's origin (e.g. `http://localhost:5173` or
  `https://portal.example.com`) is not on the list, the browser will block the response.
  **Ask the backend team to add your origin.** You cannot fix this in the frontend.
- Credentials (cookies) are never allowed. Do **not** set `credentials: "include"` /
  `withCredentials: true`. Use the `Authorization` header instead.
- Preflight (`OPTIONS`) allows the request headers `Authorization` and `Content-Type`.
  Do not send other custom request headers; the preflight will reject them.
- Preflight results are cached by the browser for 600 seconds.
- Response headers your JavaScript is allowed to read: `Location`,
  `Content-Disposition`, `X-Request-Id` (plus the standard safe headers such as
  `Content-Type`).

Because the API ignores cookies, another website cannot trick a logged-in user's browser
into calling the API (no CSRF risk). Keep it that way: never put the token in a cookie.

---

## 8. Error codes

Handle errors by **HTTP status + `error.code`**.

| HTTP | `error.code`              | When                                                                  | What your app should do                                   |
|------|---------------------------|-----------------------------------------------------------------------|-----------------------------------------------------------|
| 400  | `bad_request`             | Body is not valid JSON, or not a JSON object.                         | Bug in your app. Fix the request.                         |
| 401  | `unauthorized`            | No `Authorization: Bearer ...` header.                                | Go to the login screen.                                   |
| 401  | `invalid_token`           | Token expired, changed, malformed, or the user is disabled / removed. | Delete the token, go to the login screen.                 |
| 401  | `invalid_credentials`     | `POST /login` only: wrong username or password, or account disabled.  | Show "Invalid username or password". Do not retry automatically. |
| 404  | `not_found`               | Unknown path, bad `{id}`, or the record does not exist in your clinic. | Show "not found". For an unknown path: bug in your app.  |
| 405  | `method_not_allowed`      | Right path, wrong method (see `Allow` header).                        | Bug in your app.                                          |
| 413  | `payload_too_large`       | Body over 1 MiB.                                                      | Bug in your app.                                          |
| 415  | `unsupported_media_type`  | Body sent with a content type other than JSON or form.                | Set `Content-Type: application/json`.                     |
| 422  | `validation_failed`       | A field is missing or wrong. `message` says which.                    | Show `message` next to the form.                          |
| 500  | `internal_error`          | Unexpected server error.                                              | Show "Something went wrong. Please try again." Keep the token. Report the `X-Request-Id`. |
| 503  | `service_unavailable`     | The database is down and the server is protecting itself.             | Wait `Retry-After` seconds (30), then retry. Keep the token. |

Important: **never automatically retry a `POST /invoices/{id}/payments` request** after a
`500`, `503` or a network timeout. The payment may already be saved. Reload the invoice
list and check `amount_paid` first. See 10.11.

---

## 9. Route list (summary table)

Base URL: `/api`. "Token" = needs `Authorization: Bearer <access_token>`.

| #  | Method | Path                          | Token | What it does                                 |
|----|--------|-------------------------------|-------|----------------------------------------------|
| 1  | POST   | `/login`                      | **No**| Log in, get a token.                         |
| 2  | GET    | `/me`                         | Yes   | Who am I, when does my token expire.         |
| 3  | POST   | `/refresh`                    | Yes   | Get a new token before the current one expires. |
| 4  | GET    | `/health`                     | Yes   | Check the API is up.                         |
| 5  | GET    | `/patients`                   | Yes   | List / search patients.                      |
| 6  | POST   | `/patients`                   | Yes   | Create a patient.                            |
| 7  | GET    | `/patients/{id}`              | Yes   | One patient's details.                       |
| 8  | GET    | `/appointments`               | Yes   | List appointments.                           |
| 9  | POST   | `/appointments`               | Yes   | Schedule an appointment.                     |
| 10 | GET    | `/invoices`                   | Yes   | List invoices.                               |
| 11 | POST   | `/invoices/preview-total`     | Yes   | Calculate an invoice total (nothing saved).  |
| 12 | POST   | `/invoices/{id}/payments`     | Yes   | Record a payment on an invoice.              |
| 13 | GET    | `/reports/revenue`            | Yes   | Revenue by doctor (JSON or CSV).             |

Full URL example: `POST https://<your-api-host>/api/login`.

---

## 10. Route reference (every route in detail)

Each route below lists: method and path, whether a token is needed, request fields,
the success response, and the errors specific to that route. The errors from section 8
(401 for a missing / bad token, 500, 503 ...) can happen on every route and are not
repeated.

---

### 10.1 `POST /login` — log in

- **Token:** not needed. This is the only public route.
- **Body (JSON):**

| Field      | Type   | Required | Notes                    |
|------------|--------|----------|--------------------------|
| `username` | string | yes      | Must not be empty.       |
| `password` | string | yes      | Must not be empty.       |

Note: here `username` and `password` must be real JSON **strings**. A number is refused.

**Request**

```http
POST /api/login
Content-Type: application/json

{"username": "<username>", "password": "<password>"}
```

**Success — `200 OK`**

```json
{
  "data": {
    "access_token": "<jwt>",
    "token_type": "Bearer",
    "expires_in": 300,
    "expires_at": "2026-12-03T02:05:00+00:00",
    "user": {
      "id": 7,
      "tenant_id": 1,
      "username": "dr.example",
      "full_name": "Dr. Example",
      "role": "doctor"
    }
  }
}
```

| Field          | Type    | Meaning                                                             |
|----------------|---------|---------------------------------------------------------------------|
| `access_token` | string  | The JWT. Send it as `Authorization: Bearer <access_token>`.         |
| `token_type`   | string  | Always `Bearer`.                                                    |
| `expires_in`   | integer | Seconds until the token expires. **Use this to schedule a refresh.** |
| `expires_at`   | string  | Expiry time, ISO 8601, UTC.                                         |
| `user.id`      | integer | User id.                                                            |
| `user.tenant_id` | integer | Clinic id. For display / debugging only; never send it back.     |
| `user.username`| string  | Login name.                                                         |
| `user.full_name` | string | Name to display.                                                   |
| `user.role`    | string  | `admin`, `doctor` or `receptionist` (see section 14).               |

**Errors**

| HTTP | code                  | message                               |
|------|-----------------------|---------------------------------------|
| 422  | `validation_failed`   | `username and password are required.` |
| 401  | `invalid_credentials` | `Invalid clinic credentials.`         |

No cookie is set. If you send an `Authorization` header to `/login`, it is ignored.

---

### 10.2 `GET /me` — current user

- **Token:** required.
- **Body:** none.

**Success — `200 OK`**

```json
{
  "data": {
    "id": 7,
    "tenant_id": 1,
    "username": "dr.example",
    "full_name": "Dr. Example",
    "role": "doctor"
  },
  "meta": {
    "token_expires_at": "2026-12-03T02:05:00+00:00"
  }
}
```

Use it on app start to check that a stored token still works and to show the user's
name. `username` and `full_name` are read fresh from the database; `role` comes from the
token.

---

### 10.3 `POST /refresh` — get a new token

- **Token:** required, and it must still be valid (not expired).
- **Body:** none (send an empty body).

**Success — `200 OK`** — exactly the same shape as `POST /login`:

```json
{
  "data": {
    "access_token": "<new jwt>",
    "token_type": "Bearer",
    "expires_in": 300,
    "expires_at": "2026-12-03T02:10:00+00:00",
    "user": { "id": 7, "tenant_id": 1, "username": "dr.example", "full_name": "Dr. Example", "role": "doctor" }
  }
}
```

Replace your stored token with the new `access_token`. If the old token has already
expired you get `401 invalid_token`: send the user to the login screen.

---

### 10.4 `GET /health` — is the API up?

- **Token:** required (there is no public health check).
- **Body:** none.

**Success — `200 OK`**

```json
{ "data": { "status": "ok" } }
```

This only says the API process answers. It does not check the database.

---

### 10.5 `GET /patients` — list and search patients

- **Token:** required.
- **Query parameters (all optional):**

| Param    | Meaning                                                                                       |
|----------|-----------------------------------------------------------------------------------------------|
| `q`      | Search text. Matches patients whose first name **or** last name **contains** `q`, or whose MRN is **exactly** `q`. Empty = no search filter. |
| `status` | Patient status filter, e.g. `active`, `pending`, `inactive`, `archived`. Empty or `0` = all statuses. |

Sorted by last name, then first name (A → Z). There is no paging: all matching patients
of the clinic are returned.

Note: `%` and `_` in `q` act as wildcards.

**Request**

```http
GET /api/patients?q=tan&status=active
Authorization: Bearer <access_token>
```

**Success — `200 OK`**

```json
{
  "data": [
    {
      "id": 42,
      "mrn": "MRN-000042",
      "first_name": "Mei Ling",
      "last_name": "Tan",
      "full_name": "Mei Ling Tan",
      "dob": "1988-04-12",
      "gender": "F",
      "phone": "+65-6000-0000",
      "email": "patient@example.com",
      "insurance_provider": "Example Insurance",
      "status": "active"
    }
  ],
  "meta": {
    "count": 1,
    "active": 1,
    "pending": 0
  }
}
```

| Field                | Type           | Notes                                       |
|----------------------|----------------|---------------------------------------------|
| `id`                 | integer        | Use it for `GET /patients/{id}`.            |
| `mrn`                | string         | Medical Record Number, unique per clinic.   |
| `first_name`         | string         |                                             |
| `last_name`          | string         |                                             |
| `full_name`          | string         | `first_name + " " + last_name`.             |
| `dob`                | string or null | `YYYY-MM-DD`; `null` when unknown.          |
| `gender`             | string         | `M`, `F` or `O` (see section 14).           |
| `phone`              | string or null |                                             |
| `email`              | string or null |                                             |
| `insurance_provider` | string or null |                                             |
| `status`             | string         | See section 14.                             |

| `meta` field | Meaning                                    |
|--------------|--------------------------------------------|
| `count`      | Number of patients in `data`.              |
| `active`     | How many of them have status `active`.     |
| `pending`    | How many of them have status `pending`.    |

An empty result is `"data": []` with `count: 0`. It is not an error.

Results can be cached for a short time (see section 11).

---

### 10.6 `POST /patients` — create a patient

- **Token:** required.
- **Body (JSON)** — the same fields as the patient form on the web page. All are strings.

| Field                 | Required by the API | Rules / notes                                                                 |
|-----------------------|---------------------|-------------------------------------------------------------------------------|
| `mrn`                 | **send it**         | Max 32 chars. Must be **unique within the clinic**. A duplicate fails (see errors). |
| `first_name`          | **send it**         | Max 80 chars.                                                                 |
| `last_name`           | **send it**         | Max 80 chars.                                                                 |
| `dob`                 | optional            | `YYYY-MM-DD`. Empty = unknown (returned later as `null`).                     |
| `gender`              | **send it**         | Exactly `M`, `F` or `O`.                                                      |
| `national_id`         | optional            | Sent in full here, but only ever returned masked. Max 32 chars.              |
| `phone`               | optional            | 7–18 characters: digits and `-`, optional leading `+`. Example `+65-6000-0000`. No spaces. |
| `email`               | optional            | A normal email address. The domain ending must be 2–6 letters.               |
| `address`             | optional            |                                                                               |
| `insurance_provider`  | optional            |                                                                               |
| `insurance_policy_no` | optional            | Only ever returned masked. Max 64 chars.                                      |

Leading and trailing spaces are removed from most fields. A new patient always gets
status `active`.

> **Validate in your app before sending.** The server checks only `email` and `phone`
> format. It does **not** reject an empty name, a badly formatted `dob` or a `gender`
> outside `M` / `F` / `O`: such values may be saved as blank / zero values instead of
> being refused. Make `mrn`, `first_name`, `last_name` and `gender` required in your form,
> and use a date picker for `dob`.

**Request**

```http
POST /api/patients
Authorization: Bearer <access_token>
Content-Type: application/json

{
  "mrn": "MRN-000043",
  "first_name": "Ahmad",
  "last_name": "Example",
  "dob": "1975-09-30",
  "gender": "M",
  "national_id": "<national id>",
  "phone": "+65-6000-0001",
  "email": "ahmad@example.com",
  "address": "1 Example Street",
  "insurance_provider": "Example Insurance",
  "insurance_policy_no": "<policy number>"
}
```

**Success — `201 Created`**

Header: `Location: /api/patients/43`

```json
{ "data": { "id": 43 } }
```

Call `GET /patients/43` if you need the full record.

**Errors**

| HTTP | code                | message                     | Cause                                                       |
|------|---------------------|-----------------------------|-------------------------------------------------------------|
| 422  | `validation_failed` | `Invalid email format`      | `email` is not empty and not a valid address.               |
| 422  | `validation_failed` | `Invalid phone format`      | `phone` is not empty and does not match the rule above.     |
| 422  | `validation_failed` | `Failed to create patient`  | The database refused the row. Most often: the `mrn` already exists in this clinic. |

---

### 10.7 `GET /patients/{id}` — one patient

- **Token:** required.
- **Path:** `{id}` = patient id (positive whole number).

**Success — `200 OK`**

All the fields of the list (10.5), plus:

```json
{
  "data": {
    "id": 42,
    "mrn": "MRN-000042",
    "first_name": "Mei Ling",
    "last_name": "Tan",
    "full_name": "Mei Ling Tan",
    "dob": "1988-04-12",
    "gender": "F",
    "phone": "+65-6000-0000",
    "email": "patient@example.com",
    "insurance_provider": "Example Insurance",
    "status": "active",
    "national_id_masked": "****567A",
    "address": "1 Example Street",
    "insurance_policy_no_masked": "****8812",
    "created_at": "2026-11-20 10:15:00",
    "updated_at": "2026-11-21 08:00:00"
  }
}
```

| Extra field                  | Type           | Notes                                       |
|------------------------------|----------------|---------------------------------------------|
| `national_id_masked`         | string or null | `****` + last 4 characters. See 6.1.        |
| `address`                    | string or null |                                             |
| `insurance_policy_no_masked` | string or null | `****` + last 4 characters. See 6.1.        |
| `created_at`                 | string or null | `YYYY-MM-DD HH:MM:SS`, clinic time.         |
| `updated_at`                 | string or null | `YYYY-MM-DD HH:MM:SS`, clinic time.         |

**Errors**

| HTTP | code        | message              | Cause                                                  |
|------|-------------|----------------------|--------------------------------------------------------|
| 404  | `not_found` | `Patient not found.` | No such id **in your clinic** (other clinics' patients are invisible). |

This route is never cached: you always get the current data.

---

### 10.8 `GET /appointments` — list appointments

- **Token:** required.
- **Query parameters (optional):**

| Param    | Meaning                                                                       |
|----------|-------------------------------------------------------------------------------|
| `status` | `scheduled`, `completed`, `cancelled` or `no_show`. Empty = all.               |

Sorted by `appointment_date`, newest first. No paging.

**Success — `200 OK`**

```json
{
  "data": [
    {
      "id": 310,
      "appointment_date": "2026-12-05 09:30:00",
      "visit_type": "consultation",
      "status": "scheduled",
      "consultation_fee": 60.0,
      "patient": {
        "mrn": "MRN-000042",
        "full_name": "Mei Ling Tan"
      },
      "doctor_name": "Dr. Example"
    }
  ],
  "meta": { "count": 1 }
}
```

| Field               | Type    | Notes                                         |
|---------------------|---------|-----------------------------------------------|
| `id`                | integer | Appointment id.                               |
| `appointment_date`  | string  | `YYYY-MM-DD HH:MM:SS`, clinic time.           |
| `visit_type`        | string  | See section 14.                               |
| `status`            | string  | See section 14.                               |
| `consultation_fee`  | number  | Money.                                        |
| `patient.mrn`       | string  |                                               |
| `patient.full_name` | string  |                                               |
| `doctor_name`       | string  | The doctor's full name.                       |

Appointments are not cached.

---

### 10.9 `POST /appointments` — schedule an appointment

- **Token:** required.
- **Body (JSON):**

| Field              | Type            | Required | Rules                                                                    |
|--------------------|-----------------|----------|--------------------------------------------------------------------------|
| `patient_id`       | integer         | yes      | Positive whole number. The patient must belong to your clinic.           |
| `doctor_id`        | integer         | yes      | Positive whole number. The doctor (a user) must belong to your clinic.   |
| `appointment_date` | string          | yes      | `YYYY-MM-DD HH:MM:SS`, clinic local time.                                |
| `visit_type`       | string          | **send it** | One of `consultation`, `follow_up`, `lab_review`, `vaccination`.     |
| `chief_complaint`  | string          | optional | Free text. Avoid unnecessary personal details.                           |
| `consultation_fee` | number          | optional | `0` or more. Missing / empty = `0`.                                      |

> **Validate in your app before sending.** The server checks only that
> `appointment_date` is not empty. It does **not** check the date format or the
> `visit_type` value; a wrong value may be saved as a blank / zero value instead of being
> refused. Use a date-time picker and a fixed drop-down for `visit_type`.

New appointments always get status `scheduled`.

**Request**

```http
POST /api/appointments
Authorization: Bearer <access_token>
Content-Type: application/json

{
  "patient_id": 42,
  "doctor_id": 7,
  "appointment_date": "2026-12-05 09:30:00",
  "visit_type": "consultation",
  "chief_complaint": "Follow-up on blood pressure",
  "consultation_fee": 60
}
```

**Success — `201 Created`**

```json
{ "data": { "id": 311, "status": "scheduled" } }
```

(No `Location` header on this route.)

**Errors**

| HTTP | code                | message                                                | Cause                                         |
|------|---------------------|--------------------------------------------------------|-----------------------------------------------|
| 422  | `validation_failed` | `patient_id and doctor_id must be positive integers.`  | Missing, zero, negative or not a whole number. |
| 422  | `validation_failed` | `appointment_date is required.`                        | Missing or only spaces.                       |
| 422  | `validation_failed` | `consultation_fee must be a number of zero or more.`   | Not a number, or negative.                    |
| 422  | `validation_failed` | `Patient or doctor not found for this clinic.`         | Either id does not exist in your clinic.      |

---

### 10.10 `GET /invoices` — list invoices

- **Token:** required.
- **Query parameters (optional):**

| Param    | Meaning                                                    |
|----------|------------------------------------------------------------|
| `status` | `unpaid`, `partial`, `paid` or `void`. Empty = all.        |

Sorted by `total_due`, highest first. No paging.

**Success — `200 OK`**

```json
{
  "data": [
    {
      "id": 88,
      "invoice_no": "INV-2026-0088",
      "patient_id": 42,
      "appointment_id": 310,
      "patient": {
        "mrn": "MRN-000042",
        "full_name": "Mei Ling Tan"
      },
      "subtotal": 200.0,
      "discount_percent": 10.0,
      "insurance_coverage": 50.0,
      "tax_amount": 16.2,
      "total_due": 146.2,
      "amount_paid": 50.0,
      "payment_method": "card",
      "card_last4": "4242",
      "status": "partial",
      "issued_date": "2026-12-01",
      "paid_at": null
    }
  ],
  "meta": { "count": 1 }
}
```

| Field                | Type            | Notes                                                       |
|----------------------|-----------------|-------------------------------------------------------------|
| `id`                 | integer         | Use it for `POST /invoices/{id}/payments`.                  |
| `invoice_no`         | string          | Human-readable invoice number.                              |
| `patient_id`         | integer         |                                                             |
| `appointment_id`     | integer or null | `null` when the invoice is not linked to an appointment.    |
| `patient.mrn`        | string          |                                                             |
| `patient.full_name`  | string          |                                                             |
| `subtotal`           | number          | Money.                                                      |
| `discount_percent`   | number          | Percent, e.g. `10.0` = 10 %.                                |
| `insurance_coverage` | number          | Money.                                                      |
| `tax_amount`         | number          | Money (GST).                                                |
| `total_due`          | number          | Money. The full amount of the invoice.                      |
| `amount_paid`        | number          | Money paid so far.                                          |
| `payment_method`     | string or null  | Stored on the invoice.                                      |
| `card_last4`         | string or null  | Last 4 card digits, never more.                             |
| `status`             | string          | `unpaid`, `partial`, `paid`, `void`.                        |
| `issued_date`        | string          | `YYYY-MM-DD`.                                               |
| `paid_at`            | string or null  | `YYYY-MM-DD HH:MM:SS` when fully paid, otherwise `null`.    |

**Remaining balance** = `total_due - amount_paid`. Calculate it in your app for display;
the payment route uses the same rule.

Results can be cached for a short time (see section 11). A payment made through the API
or the web page clears the cache immediately.

---

### 10.11 `POST /invoices/preview-total` — calculate an invoice total

Calculates the totals for an invoice **without saving anything**. Use it for a live
"total" preview in a billing form.

- **Token:** required.
- **Body (JSON):**

| Field                | Type   | Required | Default | Notes                        |
|----------------------|--------|----------|---------|------------------------------|
| `subtotal`           | number | **yes**  | —       | Money.                       |
| `discount_percent`   | number | optional | `0`     | Percent, e.g. `10` = 10 %.   |
| `insurance_coverage` | number | optional | `0`     | Money.                       |

**Request**

```http
POST /api/invoices/preview-total
Authorization: Bearer <access_token>
Content-Type: application/json

{"subtotal": 200, "discount_percent": 10, "insurance_coverage": 50}
```

**Success — `200 OK`**

```json
{
  "data": {
    "subtotal": 200.0,
    "discount_amount": 20.0,
    "insurance_coverage": 50.0,
    "tax_amount": 16.2,
    "total_due": 146.2
  }
}
```

**The formula used (exactly as the server does it):**

```
discount_amount = subtotal × discount_percent / 100
after_discount  = subtotal − discount_amount
tax_amount      = round(after_discount × 0.09, 2)          ← 9 % GST
total_due       = round(after_discount − insurance_coverage + tax_amount, 2)
```

Things to know:

- Tax is calculated **before** insurance is subtracted. This is the current business rule
  and is under review by Finance; it may change later. **Never copy this formula into
  your app — always ask the server**, so your app stays correct if the rule changes.
- `total_due` can be **negative** when insurance is larger than the amount. Show it as the
  server returns it.
- Negative inputs are not refused. Validate in your form (`subtotal` ≥ 0,
  `discount_percent` 0–100, `insurance_coverage` ≥ 0).

**Errors**

| HTTP | code                | message                                  |
|------|---------------------|------------------------------------------|
| 422  | `validation_failed` | `subtotal must be a number.`             |
| 422  | `validation_failed` | `discount_percent must be a number.`     |
| 422  | `validation_failed` | `insurance_coverage must be a number.`   |

---

### 10.12 `POST /invoices/{id}/payments` — record a payment

- **Token:** required.
- **Path:** `{id}` = invoice id.
- **Body (JSON):**

| Field            | Type   | Required | Rules                                                                     |
|------------------|--------|----------|---------------------------------------------------------------------------|
| `amount`         | number | yes      | Greater than 0 and not more than the remaining balance. Rounded to cents. |
| `payment_method` | string | yes      | 1–32 characters, e.g. `cash`, `card`, `nets`, `insurance` (free text; use a fixed list in your app). |
| `card_number`    | string | optional | **Send only the last 4 digits** (e.g. `"4242"`). The server keeps only the last 4 digits whatever you send. Omit for cash. |

**Request**

```http
POST /api/invoices/88/payments
Authorization: Bearer <access_token>
Content-Type: application/json

{"amount": 96.2, "payment_method": "card", "card_number": "4242"}
```

**Success — `201 Created`**

```json
{
  "data": {
    "reference_no": "PAY-20261203101500-512",
    "new_paid": 146.2,
    "status": "paid"
  }
}
```

| Field          | Type   | Meaning                                                            |
|----------------|--------|--------------------------------------------------------------------|
| `reference_no` | string | Payment reference. Show it on the receipt screen.                  |
| `new_paid`     | number | The invoice's `amount_paid` after this payment.                    |
| `status`       | string | New invoice status: `paid` (fully paid) or `partial`.              |

How the server protects the payment:

- The whole payment (save payment + update invoice) is **one database transaction**. It
  either fully succeeds or nothing is saved. You never get a half-saved payment.
- The invoice row is locked while the payment is checked, so two people paying the same
  invoice at the same moment cannot both overpay it. The second one gets the
  "exceeds remaining balance" error.
- Money is compared in whole cents, so rounding errors cannot make a payment pass or fail
  wrongly.
- The user who recorded the payment is taken from the token. You do not send it.

**Errors**

| HTTP | code                | message                                                   | Cause                                       |
|------|---------------------|-----------------------------------------------------------|---------------------------------------------|
| 422  | `validation_failed` | `amount must be a number.`                                | Missing or not a number.                    |
| 422  | `validation_failed` | `payment_method is required (at most 32 characters).`     | Missing, empty, or longer than 32.          |
| 422  | `validation_failed` | `Payment amount must be greater than zero`                | `amount` is 0 or negative (after rounding to cents). |
| 422  | `validation_failed` | `Payment exceeds remaining balance of $96.20`             | `amount` > `total_due - amount_paid`. The message contains the real balance. |
| 404  | `not_found`         | `Invoice not found.`                                      | No such invoice **in your clinic**.         |

> **Never auto-retry this request.** It is not idempotent: sending it twice records two
> payments (until the balance runs out). If you get a timeout, a `500` or a `503`, reload
> `GET /invoices` and compare `amount_paid` before asking the user to try again. Disable
> the "Pay" button while the request is running so it cannot be pressed twice.

---

### 10.13 `GET /reports/revenue` — revenue by doctor

- **Token:** required.
- **Query parameters (all optional):**

| Param    | Format       | Meaning                                                      |
|----------|--------------|--------------------------------------------------------------|
| `from`   | `YYYY-MM-DD` | Start date (by invoice `issued_date`), inclusive.            |
| `to`     | `YYYY-MM-DD` | End date, inclusive.                                         |
| `format` | `json` / `csv` | Default `json`. Not case-sensitive.                        |

Rules:

- The date filter is applied **only when both `from` and `to` are given**. If only one is
  given, it is checked for format but **all dates** are reported.
- Dates must be real calendar dates (`2026-02-30` is refused).
- `void` invoices are not counted.
- Invoices without a doctor are grouped under `"Unassigned"`.
- Doctors are sorted by amount billed, highest first.

**JSON request**

```http
GET /api/reports/revenue?from=2026-11-01&to=2026-11-30
Authorization: Bearer <access_token>
```

**JSON success — `200 OK`**

```json
{
  "data": [
    {
      "doctor": "Dr. Example",
      "billed": 1520.4,
      "collected": 1200.0,
      "invoices": ["INV-2026-0088", "INV-2026-0081"]
    },
    {
      "doctor": "Unassigned",
      "billed": 80.0,
      "collected": 80.0,
      "invoices": ["INV-2026-0075"]
    }
  ],
  "meta": {
    "from": "2026-11-01",
    "to": "2026-11-30",
    "total_billed": 1600.4,
    "total_collected": 1280.0,
    "outstanding": 320.4
  }
}
```

| Field                  | Meaning                                                        |
|------------------------|----------------------------------------------------------------|
| `data[].doctor`        | Doctor's full name, or `Unassigned`.                           |
| `data[].billed`        | Sum of `total_due` of that doctor's invoices.                  |
| `data[].collected`     | Sum of `amount_paid`.                                          |
| `data[].invoices`      | Invoice numbers included.                                      |
| `meta.from` / `meta.to`| The applied date range, or `null` when no date filter was used. |
| `meta.total_billed`    | Sum over all doctors.                                          |
| `meta.total_collected` | Sum over all doctors.                                          |
| `meta.outstanding`     | `total_billed − total_collected`.                              |

**CSV request**

```http
GET /api/reports/revenue?from=2026-11-01&to=2026-11-30&format=csv
Authorization: Bearer <access_token>
```

**CSV success — `200 OK`**

Headers: `Content-Type: text/csv; charset=utf-8`,
`Content-Disposition: attachment; filename="clinic_report.csv"`

```csv
Doctor,Billed,Collected,Invoices
"Dr. Example",1520.40,1200.00,"INV-2026-0088; INV-2026-0081"
Unassigned,80.00,80.00,INV-2026-0075
```

- Amounts always have 2 decimals.
- Invoice numbers are joined with `; `.
- A cell that starts with `=`, `+`, `-` or `@` is prefixed with `'` so spreadsheet
  programs show it as text (protection against formula injection).

**How to download the CSV in a browser:** a normal `<a href>` link will **not** work,
because it cannot send the `Authorization` header. Download it with `fetch`, then save the
blob (see the example in 16.1).

**Errors**

| HTTP | code                | message                                 |
|------|---------------------|-----------------------------------------|
| 422  | `validation_failed` | `from must be a date in Y-m-d format.`  |
| 422  | `validation_failed` | `to must be a date in Y-m-d format.`    |
| 422  | `validation_failed` | `format must be json or csv.`           |

---

## 11. Caching (Redis) — what you will notice

The server may use Redis to cache some lists for a short time. You never talk to Redis
directly; this section only explains what you might see.

| Route                 | Cached? | Cleared when                                                      |
|-----------------------|---------|-------------------------------------------------------------------|
| `GET /patients`       | Yes, per clinic, per search + status | A patient is created (API or web page).            |
| `GET /invoices`       | Yes, per clinic, per status          | A payment is recorded (API or web page).           |
| `GET /patients/{id}`  | **No** (it contains sensitive fields) | —                                                 |
| `GET /appointments`   | No      | —                                                                 |
| `GET /reports/revenue`| No      | —                                                                 |

What this means for you:

- After **your app** creates a patient or records a payment, the next list call shows the
  change at once.
- If data is changed in another way (for example directly by an administrator), a list
  can be up to about **one minute** old. Pull-to-refresh after a minute shows the change.
- The cache is separate for every clinic. One clinic can never receive another clinic's
  cached data.
- Search text is never stored in the cache key in readable form.
- If Redis is down, the API simply reads from the database. **Responses look exactly the
  same**; there is no error.

---

## 12. Events (RabbitMQ) — what you will notice

After certain writes, the server publishes an event to a message queue (RabbitMQ) so that
other back-office systems (notifications, reporting, integrations) can react.

**Frontend and mobile apps do not connect to RabbitMQ.** There is no websocket or push
channel for these events in the API. This section is for information only.

| Event              | Sent after                                         | Contents (ids and amounts only)                                                    |
|--------------------|----------------------------------------------------|------------------------------------------------------------------------------------|
| `patient.created`  | `POST /patients` succeeds                          | `tenant_id`, `patient_id`                                                          |
| `payment.recorded` | `POST /invoices/{id}/payments` succeeds            | `tenant_id`, `invoice_id`, `reference_no`, `amount`, `method`, `status`, `recorded_by` |

Rules:

- Events contain **no** names, contact details, national IDs or card data.
- An event is sent only **after** the database change is saved.
- If the message queue is down, **your request still succeeds** with the normal response.
  The event is skipped and the server logs it. Your app does not need to do anything.

---

## 13. Outages and the circuit breaker

The server protects itself and its database with a "circuit breaker":

- If the database fails several times in a short period, the server stops trying for
  about 30 seconds and answers immediately with **`503 service_unavailable`** and the
  header `Retry-After: 30`, instead of making every request wait for a timeout.
- After that pause, one request is let through to test the database. If it works, normal
  service resumes.
- Before the breaker opens, database failures show up as **`500 internal_error`**.

What your app should do:

| You receive | Do this                                                                                   |
|-------------|-------------------------------------------------------------------------------------------|
| `503`       | Show "Service temporarily unavailable". Wait `Retry-After` seconds before retrying **GET** requests. Keep the token. |
| `500`       | Show "Something went wrong". Let the user retry **GET** requests. Keep the token.         |
| Either one on `POST /invoices/{id}/payments` | Do **not** retry automatically. Reload invoices and check first (10.12). |
| Either one on `POST /patients` or `POST /appointments` | Do not retry automatically. Search first to avoid duplicates. |

Redis and RabbitMQ have their own circuit breakers. Their outages are invisible to your app
(sections 11 and 12).

---

## 14. Allowed values (enums)

Use these lists for drop-downs and filters.

**Patient `gender`**

| Value | Meaning |
|-------|---------|
| `M`   | Male    |
| `F`   | Female  |
| `O`   | Other / not stated |

**Patient `status`**

`active`, `pending`, `inactive`, `archived`. New patients are always `active`.

**Appointment `visit_type`**

`consultation`, `follow_up`, `lab_review`, `vaccination`.

**Appointment `status`**

`scheduled`, `completed`, `cancelled`, `no_show`. New appointments are always `scheduled`.

**Invoice `status`**

| Value     | Meaning                                       |
|-----------|-----------------------------------------------|
| `unpaid`  | Nothing paid yet.                             |
| `partial` | Some amount paid, balance remaining.          |
| `paid`    | Fully paid (`paid_at` is set).                |
| `void`    | Cancelled. Not counted in reports.            |

**User `role`**

`admin`, `doctor`, `receptionist`. Use it for display only (see 6.5).

**`payment_method`**

Free text, up to 32 characters. Agree on a fixed list with the product owner (for example
`cash`, `card`, `nets`, `insurance`) and always send one of those.

---

## 15. What the API does NOT do

So you don't search for it:

- No logout route (delete the token in the app; see 5.6).
- No long-lived refresh token, no "remember me".
- No password change / reset, no user management.
- No route to list doctors. You need a `doctor_id` for `POST /appointments`; get the list
  of doctor ids from the backend team until such a route exists.
- No update or delete for patients, appointments or invoices.
- No single-appointment or single-invoice route (`GET /appointments/{id}`,
  `GET /invoices/{id}` do not exist).
- No invoice creation.
- No paging, no sorting options: lists return every matching row of the clinic in a fixed
  order.
- No full national ID / policy number / card number in any response.
- No rate limiting on login at the gateway. Your app must not retry logins automatically
  or in a loop.
- No push / websocket notifications.

The web pages (`/index.php`, `/patients.php`, `/appointments.php`, `/billing.php`,
`/reports.php`) are the staff web application. They use a different login (cookie +
session) and **are not an API**. Do not call them from your app.

---

## 16. Client code examples

### 16.1 JavaScript / TypeScript (browser or React Native)

A small client that stores the token in memory, refreshes it early, handles errors, and
never refreshes twice at the same time.

```ts
// api.ts
const BASE_URL = "https://<your-api-host>/api"; // local: "http://localhost:8083/api"

let accessToken: string | null = null;
let expiresAtMs = 0;                       // local device time when the token expires
let refreshing: Promise<void> | null = null;

export class ApiError extends Error {
  constructor(
    public status: number,
    public code: string,
    message: string,
    public requestId: string | null,
  ) {
    super(message);
  }
}

function saveToken(data: { access_token: string; expires_in: number }) {
  accessToken = data.access_token;
  expiresAtMs = Date.now() + data.expires_in * 1000; // use expires_in, not the device clock
}

export function logout() {
  accessToken = null;
  expiresAtMs = 0;
  // then navigate to the login screen
}

export async function login(username: string, password: string) {
  const res = await fetch(`${BASE_URL}/login`, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ username, password }),
  });
  const body = await res.json();
  if (!res.ok) {
    throw new ApiError(res.status, body.error.code, body.error.message, res.headers.get("X-Request-Id"));
  }
  saveToken(body.data);
  return body.data.user;
}

async function refreshIfNeeded() {
  if (!accessToken) return;
  if (expiresAtMs - Date.now() > 60_000) return;   // more than 60 s left: nothing to do
  if (!refreshing) {
    refreshing = (async () => {
      const res = await fetch(`${BASE_URL}/refresh`, {
        method: "POST",
        headers: { Authorization: `Bearer ${accessToken}` },
      });
      if (res.ok) {
        saveToken((await res.json()).data);
      } else if (res.status === 401) {
        logout();
      }
    })().finally(() => { refreshing = null; });
  }
  await refreshing;                                // everyone waits for the same refresh
}

export async function api<T = unknown>(
  method: "GET" | "POST",
  path: string,
  body?: Record<string, unknown>,
): Promise<{ data: T; meta?: Record<string, unknown> }> {
  await refreshIfNeeded();
  if (!accessToken) throw new ApiError(401, "unauthorized", "Not logged in.", null);

  const headers: Record<string, string> = { Authorization: `Bearer ${accessToken}` };
  if (body !== undefined) headers["Content-Type"] = "application/json";

  const res = await fetch(`${BASE_URL}${path}`, {
    method,
    headers,
    body: body !== undefined ? JSON.stringify(body) : undefined,
    // never: credentials: "include"
  });

  const requestId = res.headers.get("X-Request-Id");
  const json = await res.json().catch(() => null);

  if (!res.ok) {
    const code = json?.error?.code ?? "unknown";
    const message = json?.error?.message ?? "Unexpected error.";
    if (res.status === 401) logout();             // only 401 logs the user out
    throw new ApiError(res.status, code, message, requestId);
  }
  return json;
}

// --- Usage ------------------------------------------------------------------

// List active patients named "tan"
const { data: patients, meta } = await api("GET", "/patients?q=" + encodeURIComponent("tan") + "&status=active");

// Create an appointment
await api("POST", "/appointments", {
  patient_id: 42,
  doctor_id: 7,
  appointment_date: "2026-12-05 09:30:00",
  visit_type: "consultation",
  consultation_fee: 60,
});

// Record a payment: send only the last 4 card digits. Do NOT retry on failure.
await api("POST", "/invoices/88/payments", { amount: 96.2, payment_method: "card", card_number: "4242" });
```

**Downloading the CSV report in a browser**

```ts
export async function downloadRevenueCsv(from: string, to: string) {
  const qs = new URLSearchParams({ from, to, format: "csv" });
  const res = await fetch(`${BASE_URL}/reports/revenue?${qs}`, {
    headers: { Authorization: `Bearer ${accessToken}` },
  });
  if (!res.ok) throw new Error("Download failed");
  const blob = await res.blob();
  const url = URL.createObjectURL(blob);
  const a = document.createElement("a");
  a.href = url;
  a.download = "clinic_report.csv";
  a.click();
  URL.revokeObjectURL(url);
}
```

### 16.2 Kotlin (Android, OkHttp)

```kotlin
val client = OkHttpClient()
val json = "application/json".toMediaType()

// Login
val loginBody = JSONObject(mapOf("username" to username, "password" to password)).toString()
val loginReq = Request.Builder()
    .url("$BASE_URL/login")
    .post(loginBody.toRequestBody(json))
    .build()

client.newCall(loginReq).execute().use { res ->
    val body = JSONObject(res.body!!.string())
    if (!res.isSuccessful) {
        val err = body.getJSONObject("error")
        throw ApiException(res.code, err.getString("code"), err.getString("message"))
    }
    val data = body.getJSONObject("data")
    tokenStore.save(                                   // EncryptedSharedPreferences / Keystore
        token = data.getString("access_token"),
        expiresAtMs = System.currentTimeMillis() + data.getLong("expires_in") * 1000
    )
}

// Authenticated call
val req = Request.Builder()
    .url("$BASE_URL/appointments?status=scheduled")
    .header("Authorization", "Bearer ${tokenStore.token()}")
    .get()
    .build()
```

Tip: put the refresh logic in an OkHttp `Interceptor` (refresh when less than 60 s
remain) and handle `401` by clearing the token and opening the login screen. Do not use an
`Authenticator` that retries `POST` payment requests automatically.

### 16.3 Swift (iOS, URLSession)

```swift
var request = URLRequest(url: URL(string: "\(baseURL)/patients/42")!)
request.httpMethod = "GET"
request.setValue("Bearer \(KeychainStore.token)", forHTTPHeaderField: "Authorization")

let (data, response) = try await URLSession.shared.data(for: request)
let http = response as! HTTPURLResponse

if http.statusCode == 401 {
    KeychainStore.deleteToken()
    // show login screen
} else if !(200...299).contains(http.statusCode) {
    let requestId = http.value(forHTTPHeaderField: "X-Request-Id") ?? "-"
    // decode {"error": {"code", "message"}} and show message; log requestId only
}
```

### 16.4 Flutter (Dart, package:http)

```dart
final res = await http.post(
  Uri.parse('$baseUrl/invoices/preview-total'),
  headers: {
    'Authorization': 'Bearer $token',
    'Content-Type': 'application/json',
  },
  body: jsonEncode({'subtotal': 200, 'discount_percent': 10, 'insurance_coverage': 50}),
);

final body = jsonDecode(res.body) as Map<String, dynamic>;
if (res.statusCode == 200) {
  final totalDue = body['data']['total_due'];
} else {
  final code = body['error']['code'];
  final message = body['error']['message'];
}
```

---

## 17. Checklist before you ship

- [ ] All calls go to `/api/...` over **HTTPS** (except local development).
- [ ] Every call except `/login` sends `Authorization: Bearer <token>`.
- [ ] `Content-Type: application/json` on every POST with a body.
- [ ] Token stored in memory (web) or secure storage (mobile). Not in `localStorage`, not
      in a cookie, not in a URL.
- [ ] Expiry computed from `expires_in`; token refreshed when less than ~60 s remain;
      only one refresh at a time.
- [ ] Any `401` → token deleted, login screen shown.
- [ ] `500` / `503` → user stays logged in; `Retry-After` respected.
- [ ] Payment requests are never retried automatically; the Pay button is disabled while
      the request runs.
- [ ] Only the last 4 card digits are sent; no card data stored or logged.
- [ ] No tokens, passwords, request bodies or patient identifiers in logs, crash reports
      or analytics.
- [ ] Forms validate `gender`, `visit_type`, dates, names and amounts before sending
      (the server does not check all of them).
- [ ] The invoice total shown to the user comes from `POST /invoices/preview-total`, not a
      formula copied into the app.
- [ ] Error messages shown from `error.message`; logic based on HTTP status + `error.code`.
- [ ] `X-Request-Id` included in every bug report.
- [ ] Web app origin added to the server's CORS allow-list by the backend team.
