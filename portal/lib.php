<?php
// Shared helpers for the portal. Plain PHP 8, PDO SQLite, no framework.
declare(strict_types=1);

// The portal NEVER talks to readers. Reader commands go to the collector's local API.
function collector_base(): string {
    return getenv('RFID_COLLECTOR') ?: 'http://127.0.0.1:8765';
}

// Must match SCHEMA_VERSION in collector.py. The collector owns the schema and upgrades the file
// when it starts; the portal refuses to write to an older database.
const SCHEMA_VERSION = 1;

function db_path(): string {
    return getenv('RFID_DB') ?: __DIR__ . '/../data/rfid.db';
}

// SQLite file shared with the collector (WAL mode, the collector is the writer).
// Phase 2 only reads, so the connection is made read-only at the SQL level.
function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $path = db_path();
        if (!is_file($path)) {
            throw new RuntimeException('database not found (has the collector run yet?)');
        }
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA query_only = ON');
    }
    return $pdo;
}

// Read-write connection for the portal's own data (events, participants, ...).
// The collector writes raw_reads at the same time; WAL + busy_timeout lets both coexist.
function db_rw(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $path = db_path();
        if (!is_file($path)) {
            throw new RuntimeException('database not found (has the collector run yet?)');
        }
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $v = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
        if ($v < SCHEMA_VERSION) {
            throw new RuntimeException('database needs upgrading: start the collector once (python3 collector.py run)');
        }
    }
    return $pdo;
}

function now_ms(): int {
    return (int)(microtime(true) * 1000);
}

// Parse the JSON body of a same-origin POST, or answer with an error and stop.
// Same-origin only: a page on another site must not be able to change data or reader settings.
function post_json(): array {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_out(['ok' => false, 'error' => 'POST required'], 405);
    }
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '') {
        $o = parse_url($origin);
        $originHost = ($o['host'] ?? '') . (isset($o['port']) ? ':' . $o['port'] : '');
        if ($originHost !== ($_SERVER['HTTP_HOST'] ?? '')) {
            json_out(['ok' => false, 'error' => 'cross-origin request refused'], 403);
        }
    }
    $in = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($in)) {
        json_out(['ok' => false, 'error' => 'body must be a JSON object'], 400);
    }
    return $in;
}

// Call the collector's JSON API. Returns [http_status, decoded_json_or_null];
// status 0 means the collector could not be reached.
function collector(string $method, string $path, ?array $body = null, int $timeout = 15): array {
    $opts = ['http' => [
        'method' => $method,
        'timeout' => $timeout,
        'ignore_errors' => true,   // keep the body of 4xx/5xx replies
    ]];
    if ($method === 'POST') {
        $opts['http']['header'] = "Content-Type: application/json\r\n";
        // an empty PHP array would encode as [] but the collector wants a JSON object
        $opts['http']['content'] = json_encode($body ? $body : new stdClass());
    }
    $raw = @file_get_contents(collector_base() . $path, false, stream_context_create($opts));
    if ($raw === false || empty($http_response_header)) {
        return [0, null];
    }
    preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0], $m);
    return [(int)($m[1] ?? 0), json_decode($raw, true)];
}

// EPC hex -> bib text. Tags carry the bib as ASCII, zero padded (spec 2.1).
function epc_to_bib(string $epcHex): string {
    $raw = @hex2bin($epcHex);
    if ($raw === false) {
        return '';
    }
    $raw = rtrim($raw, "\0");
    return ($raw !== '' && preg_match('/^[\x20-\x7E]+$/', $raw)) ? $raw : '';
}

// Whole-number field from the request, with limits.
function int_field(array $in, string $key, int $lo, int $hi): int {
    $v = $in[$key] ?? null;
    if (!is_int($v) || $v < $lo || $v > $hi) {
        json_out(['ok' => false, 'error' => "$key must be a whole number $lo..$hi"], 400);
    }
    return $v;
}

function json_out($data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}
