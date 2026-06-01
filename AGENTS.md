# AGENTS.md — InstantRESTApi Standalone

This file is intended for AI coding agents (Claude, Copilot, Cursor, etc.).
It describes the project's purpose, structure, conventions, and extension points
precisely enough to make changes without guessing.

---

## What This Project Does

InstantRESTApi is a standalone PHP 8.1 library that auto-exposes any
MySQL/MariaDB database as a JSON REST API — no framework, no code generation.

- A single `Api` class introspects the database at runtime (tables, columns,
  primary keys) and serves GET / POST / PUT / DELETE for any table.
- Authentication uses a `X-Api-Key` HTTP header whose value is
  `base64("project:secret")`. Each named project maps to its own DB connection
  defined in `config/credentials.php`.
- The public entry point is `public/index.php`. No other file should be
  reachable from the web.

---

## File Map

```
AGENTS.md                  ← this file
README.md                  ← human-facing documentation
public/
  index.php                ← web entry point: CORS, auth, routing, PDO connect
  .htaccess                ← Apache mod_rewrite: routes all requests to index.php
src/
  Api.php                  ← core library class (InstantRESTApi\Api)
config/
  credentials.php          ← returns array of named DB connections + API keys
```

Nothing inside `config/` or `src/` is web-accessible. Only `public/` is the
document root.

---

## Request Lifecycle

```
HTTP request
  → public/.htaccess       rewrites to index.php
  → public/index.php
      1. CORS headers + OPTIONS preflight exit
      2. Read X-Api-Key header
      3. base64_decode → "project:secret"
      4. Look up $credentials[$project], hash_equals(key)  → 401 if no match
      5. Build PDO DSN from matched credentials, new PDO(...)
      6. Parse URI: /api/<table>[/<id>[/<relations>]]
      7. new Api($pdo) → Api::handle($method, $table, $id, $relations)
  → src/Api.php
      8. Validate table exists in DB
      9. Load field list for table
     10. Dispatch to restGet / restPost / restPut / restDelete
     11. Return JSON via respond()
```

---

## Authentication

| Header | `X-Api-Key` |
|---|---|
| Value format | `base64("project:secret")` |
| Lookup | `$credentials[$project]['key']` matched with `hash_equals()` |
| On failure | HTTP 401 JSON `{"status":401,"error":"Unauthorized – ..."}` |

The project name in the token is used as the array key in `credentials.php`,
which also carries the DB connection parameters for that project.

---

## URL Schema

```
METHOD /api/<table>[/<id>[/<relations>]]
```

| Segment | Type | Notes |
|---|---|---|
| `table` | string | Must match a table name in the connected DB |
| `id` | string\|int | Numeric PK value, or literal `all` for every row |
| `relations` | string | Comma-separated column names to eager-load |

### Query string (GET only)

| Pattern | Behaviour |
|---|---|
| `?<field>=<value>` | Exact WHERE match — only accepted if `<field>` is a column of `<table>` |
| `?<field>_like=<value>` | `LIKE '%value%'` — strip `_like` suffix to get column name |
| `?<field>_orderby=asc\|desc` | ORDER BY — strip `_orderby` suffix to get column name |

---

## Core Class — `InstantRESTApi\Api` (`src/Api.php`)

### Constructor

```php
public function __construct(private readonly \PDO $db)
```

- Receives an already-configured PDO connection.
- Sets `ATTR_ERRMODE = ERRMODE_EXCEPTION` and `ATTR_DEFAULT_FETCH_MODE = FETCH_OBJ`.
- Syncs MySQL `time_zone` to PHP's `date('P')`.
- Populates `$this->tables` (readonly array) via `SHOW TABLES`.

### Public method

```php
public function handle(string $method, string $table, string $id = '', string $relations = ''): void
```

Validates table existence, loads `$this->fields`, then dispatches via `match`.

### Private REST methods

| Method | SQL issued |
|---|---|
| `restGet` | `SELECT * FROM \`table\` WHERE 1=1 [AND ...] [ORDER BY ...]` |
| `restPost` | `INSERT INTO \`table\` (cols) VALUES (?)` — returns inserted row, 201 |
| `restPut` | `SELECT 1` existence check, then `UPDATE \`table\` SET col=? WHERE pk=?` |
| `restDelete` | `DELETE FROM \`table\` WHERE pk=?` — checks `rowCount()` for 404 |

### Key internal helpers

| Helper | Purpose |
|---|---|
| `filterFields(object)` | Returns only keys that are valid columns for the current table |
| `primaryKey(string)` | Runs `SHOW KEYS … WHERE Key_name = 'PRIMARY'`, returns column name or `'id'` |
| `fetchRelation(string, mixed)` | Fetches a single row from a related table by PK (eager-load) |
| `listTables()` | `SHOW TABLES` → `FETCH_COLUMN` array |
| `getFieldNames(string)` | `SHOW COLUMNS FROM \`table\`` → `Field` column array |
| `jsonBody()` | `file_get_contents('php://input')` → decoded stdClass |
| `respond(mixed, int)` | Sets response code + `Content-Type`, echoes `json_encode` |
| `fail(string, int)` | Calls `respond(['status'=>…,'error'=>…])` |

### Properties

| Property | Type | Notes |
|---|---|---|
| `$db` | `readonly \PDO` | Injected, never reassigned |
| `$tables` | `readonly array` | Set once in constructor |
| `$fields` | `array` | Overwritten by `handle()` before each verb dispatch |

---

## Credentials File (`config/credentials.php`)

Returns a plain PHP array. Each key is the **project name** used in the auth token.

```php
return [
    'project_name' => [
        'key'     => 'secret_string',   // compared with hash_equals()
        'host'    => 'localhost',
        'port'    => '3306',            // optional, default 3306
        'dbname'  => 'database_name',
        'user'    => 'db_user',
        'pass'    => 'db_password',
        'charset' => 'utf8mb4',         // optional, default utf8mb4
    ],
];
```

`port` and `charset` are optional; `index.php` falls back to `3306` / `utf8mb4`.

---

## Response Conventions

All responses are `application/json; charset=utf-8`.

**Success (GET)** — object keyed by primary key value:
```json
{
  "1": { "id": 1, "name": "…" },
  "2": { "id": 2, "name": "…" }
}
```

**Success (POST)** — the newly created row, HTTP 201.

**Success (PUT)** — the updated row, HTTP 200.

**Success (DELETE)** — `{ "<pk>": "<id>" }`, HTTP 200.

**Error** — always:
```json
{ "status": <code>, "error": "<message>" }
```

---

## HTTP Status Codes Used

| Code | When |
|---|---|
| 200 | Successful GET / PUT / DELETE |
| 201 | Successful POST |
| 204 | OPTIONS preflight |
| 400 | Missing/malformed parameters or empty body |
| 401 | Missing, malformed, or invalid X-Api-Key |
| 404 | Table not found in DB, or record not found |
| 405 | Unsupported HTTP method or table has no columns |
| 500 | PDO connection failure |

---

## PHP Version & Language Features Used

**Minimum: PHP 8.1**

| Feature | Where used |
|---|---|
| `declare(strict_types=1)` | Both files |
| Constructor property promotion | `Api::__construct` |
| `readonly` properties | `$db`, `$tables` in `Api` |
| `match` expression | `Api::handle` dispatch |
| `str_ends_with()` | Filter suffix detection in `restGet` |
| `str_contains()` | Colon check in `index.php` auth |
| Named arguments | `in_array(…, strict: true)`, `base64_decode(…, strict: true)` |
| `never` return type | `jsonFail()` in `index.php` |
| Spread operator `[...$a, $b]` | `restPut` parameter binding |
| Arrow functions `fn()` | `array_map` in `restPost` / `restPut` |

---

## Conventions & Rules

- **All SQL values go through PDO prepared statements.** Never interpolate user
  input into SQL. Column and table names are validated against the live schema
  before use.
- **Field/table validation is always against the live DB schema**, not a
  hardcoded list. `$this->tables` and `$this->fields` are populated at runtime.
- **`filterFields()`** must be used whenever extracting POST/PUT body fields.
  It ensures only known columns are written.
- **`hash_equals()`** must be used for all key comparisons to prevent
  timing attacks.
- **`config/credentials.php` must never be inside the web root.**
- Error responses always include both `status` (int) and `error` (string) keys.
- `respond()` and `fail()` do **not** call `exit`. The calling method returns
  normally after them.

---

## How to Add a Feature

### New query-string filter (e.g. `_gt` for greater-than)

Add a new `str_ends_with($key, '_gt')` branch inside the `foreach ($_GET …)`
loop in `restGet()`, following the same pattern as `_like` and `_orderby`.

### New HTTP verb (e.g. PATCH)

1. Add a new `private function restPatch(string $object, string $id): void` in
   `Api.php` following the existing verb pattern.
2. Add `'PATCH' => $this->restPatch($table, $id),` to the `match` in `handle()`.
3. Add `PATCH` to the `Access-Control-Allow-Methods` header in `index.php`.

### New connection / project

Add an entry to `config/credentials.php` following the existing structure.
No code changes required.

### Replacing PDO with a different driver

The PDO object is injected into `Api::__construct`. Swap the construction logic
in `index.php`'s section 5 only; `Api.php` itself is driver-agnostic as long as
the injected object implements the PDO interface.

---

## What This Project Does NOT Do

- No middleware pipeline.
- No request/response objects beyond `$_GET`, `$_SERVER`, and `php://input`.
- No ORM or migration tooling.
- No pagination (implement via `_orderby` + a `LIMIT` extension if needed).
- No JWT or OAuth — authentication is a single shared secret per project.
- No input sanitisation beyond prepared statements and column whitelisting.
