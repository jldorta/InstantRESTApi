<?php

declare(strict_types=1);

/**
 * InstantRESTApi – public entry point
 *
 * Point your web server's document root at this  public/  folder.
 * Every request is routed here via .htaccess (Apache) or try_files (nginx).
 *
 * Authentication
 * --------------
 * Every request must carry the header:
 *
 *   X-Api-Key: <key>
 *
 * The key is matched against config/credentials.php.  The matching entry
 * determines which database connection to open.  Unrecognised keys → 401.
 *
 * URL pattern
 * -----------
 *   /api/<table>[/<id>[/<relations>]]
 *
 * Examples:
 *   GET    /api/users
 *   GET    /api/users/42
 *   GET    /api/users/all?name_like=jorge
 *   GET    /api/orders/7/users,products
 *   POST   /api/users          (JSON body)
 *   PUT    /api/users/42       (JSON body)
 *   DELETE /api/users/42
 */

// ============================================================
// 1. BOOTSTRAP – paths relative to this file
// ============================================================
$rootDir = dirname(__DIR__);

require_once $rootDir . '/src/Api.php';

// ============================================================
// 2. CORS HEADERS (adjust as needed)
// ============================================================
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Api-Key');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ============================================================
// 3. AUTHENTICATE via X-Api-Key header
//
// The header value must be the Base64 encoding of "project:key"
// e.g.  base64_encode('my_project:REPLACE_WITH_A_STRONG_RANDOM_SECRET')
// ============================================================

/**
 * Retrieve the raw X-Api-Key header value regardless of server/PHP variant.
 */
function getApiKeyHeader(): string
{
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strtolower($name) === 'x-api-key') {
                return trim($value);
            }
        }
    }
    // Fallback: Apache with mod_rewrite passes headers as HTTP_* server vars
    return trim($_SERVER['HTTP_X_API_KEY'] ?? '');
}

function jsonFail(string $message, int $status): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => $status, 'error' => $message]);
    exit;
}

$headerValue = getApiKeyHeader();

if ($headerValue === '') {
    jsonFail('Unauthorized – X-Api-Key header is required', 401);
}

// Decode Base64 and split on the first colon → ["project", "key"]
$decoded = base64_decode($headerValue, strict: true);
if ($decoded === false || !str_contains($decoded, ':')) {
    jsonFail('Unauthorized – X-Api-Key must be Base64(project:key)', 401);
}

[$project, $providedKey] = explode(':', $decoded, 2);

// Load credentials map and look up by project name + constant-time key compare
$credentials = require $rootDir . '/config/credentials.php';

if (!isset($credentials[$project])) {
    jsonFail('Unauthorized – invalid API key', 401);
}

$cfg = $credentials[$project];

if (!isset($cfg['key']) || !hash_equals($cfg['key'], $providedKey)) {
    jsonFail('Unauthorized – invalid API key', 401);
}

$connection = $cfg;

// ============================================================
// 4. ROUTER
// ============================================================
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$uri = ltrim($uri, '/');

// Expect:  api/<table>[/<id>[/<relations>]]
if (!preg_match('#^api/([^/?]+)(?:/([^/?]*)(?:/([^/?]*))?)?#', $uri, $m)) {
    jsonFail('Bad Request', 400);
}

$table     = $m[1] ?? '';
$id        = $m[2] ?? '';
$relations = $m[3] ?? '';
$method    = strtoupper($_SERVER['REQUEST_METHOD']);

// ============================================================
// 5. CONNECT AND DISPATCH
// ============================================================
try {
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        $connection['host'],
        $connection['port']    ?? '3306',
        $connection['dbname'],
        $connection['charset'] ?? 'utf8mb4'
    );

    $pdo = new \PDO($dsn, $connection['user'], $connection['pass']);

    $api = new \InstantRESTApi\Api($pdo);
    $api->handle($method, $table, $id, $relations);

} catch (\PDOException $e) {
    jsonFail('Database connection failed: ' . $e->getMessage(), 500);
    // Note: remove the exception message detail in production
}
