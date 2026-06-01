# InstantRESTApi — Standalone

A zero-dependency PHP REST API library that auto-exposes any MySQL/MariaDB database as a JSON API. No framework required.

This is the standalone port of [jldorta/instantrestapi](https://github.com/jldorta/instantrestapi), originally written for CodeIgniter 4.

---

## Requirements

- PHP 8.1+
- PDO + `pdo_mysql` extension
- Apache with `mod_rewrite` (or nginx with `try_files`)
- MySQL / MariaDB

---

## Project Structure

```
project/
├── public/              # Web root — point your server here
│   ├── index.php        # Entry point & router
│   └── .htaccess        # Apache rewrite rules
├── src/
│   └── Api.php          # Core library
└── config/
    └── credentials.php  # DB connections & API keys (never expose this)
```

---

## Setup

### 1. Configure credentials

Edit `config/credentials.php`. Each entry defines a named connection with its own database credentials and API key.

```php
return [
    'my_project' => [
        'key'     => 'REPLACE_WITH_A_STRONG_RANDOM_SECRET',
        'host'    => 'localhost',
        'port'    => '3306',
        'dbname'  => 'my_database',
        'user'    => 'db_user',
        'pass'    => 'db_password',
        'charset' => 'utf8mb4',
    ],
];
```

Generate a strong key:

```bash
php -r "echo bin2hex(random_bytes(32));"
```

You can define as many connections as needed — each with a different project name, key, and database.

### 2. Point your web server at `public/`

**Apache** — `mod_rewrite` and `AllowOverride All` must be enabled. The included `.htaccess` handles routing automatically.

**nginx** — add this inside your `server` block:

```nginx
root /path/to/project/public;

location / {
    try_files $uri $uri/ /index.php$is_args$args;
}

location ~ \.php$ {
    fastcgi_pass unix:/var/run/php/php8.x-fpm.sock;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    include fastcgi_params;
}
```

### 3. Make a request

All requests require the `X-Api-Key` header containing `base64("project:key")`.

```bash
# Build the header value
KEY=$(echo -n 'my_project:REPLACE_WITH_A_STRONG_RANDOM_SECRET' | base64)

# Fetch all rows from the "users" table
curl -H "X-Api-Key: $KEY" https://example.com/api/users
```

---

## Authentication

Every request must include the header:

```
X-Api-Key: <base64("project:key")>
```

The value is the Base64 encoding of `project:key`, where `project` is the top-level key in `credentials.php` and `key` is the secret for that connection.

| Scenario | Response |
|---|---|
| Header missing | `401 Unauthorized` |
| Invalid Base64 or wrong format | `401 Unauthorized` |
| Unknown project or wrong key | `401 Unauthorized` |
| Valid credential | Request proceeds with the matching DB connection |

**PHP example:**

```php
$token = base64_encode('my_project:REPLACE_WITH_A_STRONG_RANDOM_SECRET');

$response = file_get_contents('https://example.com/api/users', false,
    stream_context_create([
        'http' => [
            'header' => "X-Api-Key: {$token}\r\n",
        ]
    ])
);
```

**JavaScript example:**

```js
const token = btoa('my_project:REPLACE_WITH_A_STRONG_RANDOM_SECRET');

const res = await fetch('https://example.com/api/users', {
    headers: { 'X-Api-Key': token }
});
const data = await res.json();
```

---

## URL Patterns & HTTP Methods

```
GET    /api/<table>
GET    /api/<table>/<id>
GET    /api/<table>/all
GET    /api/<table>/<id>/<relations>
POST   /api/<table>
PUT    /api/<table>/<id>
DELETE /api/<table>/<id>
```

| Segment | Description |
|---|---|
| `<table>` | Database table name |
| `<id>` | Primary key value, or `all` to return every row |
| `<relations>` | Comma-separated column names to eager-load as related rows |

---

## Query String Filters (GET only)

Append any of the following to filter or sort results.

| Parameter | Effect | Example |
|---|---|---|
| `<field>=<value>` | Exact match on a column | `?status=active` |
| `<field>_like=<value>` | LIKE search (wrapped in `%…%`) | `?name_like=jorge` |
| `<field>_orderby=<dir>` | Sort by column (`asc` or `desc`) | `?created_at_orderby=desc` |

Multiple filters can be combined:

```
GET /api/users?status=active&name_like=jorge&created_at_orderby=desc
```

---

## Examples

**Get all users**

```bash
GET /api/users
```

**Get a single user**

```bash
GET /api/users/42
```

**Get orders and eager-load the related user and product**

```bash
GET /api/orders/7/users,products
```

The library checks whether `orders.users` and `orders.products` columns exist and fetches the referenced rows from those tables automatically.

**Search with filters**

```bash
GET /api/products?category=electronics&name_like=phone&price_orderby=asc
```

**Create a user (POST)**

```bash
curl -X POST https://example.com/api/users \
     -H "X-Api-Key: $KEY" \
     -H "Content-Type: application/json" \
     -d '{"name": "Jorge", "email": "jorge@example.com"}'
```

Returns the newly created row with HTTP `201 Created`.

**Update a user (PUT)**

```bash
curl -X PUT https://example.com/api/users/42 \
     -H "X-Api-Key: $KEY" \
     -H "Content-Type: application/json" \
     -d '{"name": "Jorge Dorta"}'
```

Only the fields present in the JSON body are updated.

**Delete a user**

```bash
curl -X DELETE https://example.com/api/users/42 \
     -H "X-Api-Key: $KEY"
```

---

## Response Format

All responses are JSON. The `GET` endpoint returns an object keyed by primary key:

```json
{
  "1": { "id": 1, "name": "Jorge", "email": "jorge@example.com" },
  "2": { "id": 2, "name": "Ana",   "email": "ana@example.com" }
}
```

Error responses follow this shape:

```json
{ "status": 404, "error": "Not Found" }
```

---

## HTTP Status Codes

| Code | Meaning |
|---|---|
| `200 OK` | Successful GET or PUT |
| `201 Created` | Successful POST |
| `204 No Content` | OPTIONS preflight |
| `400 Bad Request` | Missing or malformed parameters |
| `401 Unauthorized` | Missing or invalid API key |
| `404 Not Found` | Table or record not found |
| `405 Method Not Allowed` | Unsupported HTTP method |
| `500 Internal Server Error` | Database connection failure |

---

## Security Notes

- `config/credentials.php` sits outside the web root and is never reachable via HTTP.
- API key comparison uses `hash_equals()` to prevent timing attacks.
- All query parameters and values are bound via PDO prepared statements — no raw interpolation.
- Remove the PDO exception `detail` field from the `500` response in `public/index.php` before going to production.

---

## License

MIT — see [LICENSE](https://github.com/jldorta/instantrestapi/blob/master/LICENSE).
