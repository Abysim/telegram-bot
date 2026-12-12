<?php

/**
 * MCP gateway for Claude's custom connector (https://bot.abysim.com/mcp).
 *
 * The Big Cats MCP server runs on api.abysim.com, whose host firewall drops claude.ai's OAuth requests. This script
 * does the OAuth part for claude.ai (discovery, dynamic client registration, PKCE S256, refresh tokens) and forwards
 * each authenticated JSON-RPC call to the API with its fixed bearer token, which never leaves this server. Only the
 * owner can approve a connection: the consent page sends a one-time code to the owner's Telegram chat.
 *
 * Settings: mcp_config.php in the repository root (see mcp_config.example.php). Not part of the Telegram bot.
 */

declare(strict_types=1);

const CODE_TTL = 300;
const LOGIN_TTL = 900;
const ACCESS_TTL = 86400;
const REFRESH_TTL = 30 * 86400;
const MAX_CLIENTS = 100;
const MAX_CODE_SENDS = 3;
const MAX_CODE_TRIES = 5;
const CODE_RESEND_GAP = 30;
const MAX_BODY = 1048576;
const UPSTREAM_TIMEOUT = 230;

$config = require getenv('MCP_GATEWAY_CONFIG') ?: dirname(__DIR__) . '/mcp_config.php';
$resource = $config['resource'];
$origin = preg_replace('#^(https?://[^/]+).*$#', '$1', $resource);
$resourcePath = (string) parse_url($resource, PHP_URL_PATH);
$dataDir = $config['data_dir'];
if (!is_dir($dataDir)) {
    mkdir($dataDir, 0700, true);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$op = (string) ($_GET['op'] ?? '');

/** Reads, changes and writes one JSON store under an exclusive lock; returns what $change returns. */
function store(string $name, callable $change)
{
    global $dataDir;
    $fh = fopen("$dataDir/$name.json", 'c+');
    flock($fh, LOCK_EX);
    $data = json_decode((string) stream_get_contents($fh), true) ?: [];
    $now = time();
    $data = array_filter($data, fn($row) => !isset($row['exp']) || $row['exp'] > $now);
    $result = $change($data);
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($data, JSON_UNESCAPED_SLASHES));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    return $result;
}

function logLine(string $event, array $context = []): void
{
    global $dataDir;
    $file = "$dataDir/gateway.log";
    if (is_file($file) && filesize($file) > 1048576) {
        rename($file, "$file.1");
    }
    $line = ['time' => gmdate('c'), 'ip' => $_SERVER['REMOTE_ADDR'] ?? '', 'event' => $event] + $context;
    file_put_contents($file, json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

function token(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

function json(int $status, array $body, array $headers = []): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    foreach ($headers as $h) {
        header($h);
    }
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function redirect(string $url, array $query): never
{
    http_response_code(302);
    header('Cache-Control: no-store');
    header('Location: ' . $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query));
    exit;
}

function page(int $status, string $title, string $body): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    global $config;
    $origins = array_unique(array_map(fn($u) => preg_replace('#^(https://[^/]+).*$#', '$1', $u), $config['redirect_uris']));
    // form-action also covers the redirect after the code form, which goes to Claude's callback.
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self' " . implode(' ', $origins) . "; frame-ancestors 'none'");
    header('Referrer-Policy: no-referrer');
    echo '<!doctype html><html lang="uk"><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
        . '<title>' . htmlspecialchars($title) . '</title><style>body{font:18px/1.5 sans-serif;max-width:32em;margin:2em auto;'
        . 'padding:0 1em}button,input{font-size:20px;padding:10px 18px;margin:6px 6px 6px 0}input{width:7em;'
        . 'letter-spacing:.2em}</style><h2>' . htmlspecialchars($title) . '</h2>' . $body . '</html>';
    exit;
}

function input(): array
{
    if (str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        return json_decode((string) file_get_contents('php://input', false, null, 0, MAX_BODY), true) ?: [];
    }
    return $_POST;
}

function pkce(string $verifier): string
{
    return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
}

function sendTelegram(string $text): bool
{
    global $config;
    $ch = curl_init(rtrim($config['telegram_api'], '/') . '/bot' . $config['telegram_token'] . '/sendMessage');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['chat_id' => $config['owner_chat_id'], 'text' => $text]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
    ]);
    $reply = json_decode((string) curl_exec($ch), true);
    curl_close($ch);
    return ($reply['ok'] ?? false) === true;
}

/* Discovery (RFC 9728, RFC 8414) */
if (str_starts_with($path, '/.well-known/oauth-protected-resource')) {
    json(200, ['resource' => $resource, 'authorization_servers' => [$resource], 'bearer_methods_supported' => ['header']]);
}
if (str_starts_with($path, '/.well-known/oauth-authorization-server') || str_starts_with($path, '/.well-known/openid-configuration')) {
    json(200, [
        'issuer' => $resource,
        'authorization_endpoint' => "$resource?op=authorize",
        'token_endpoint' => "$resource?op=token",
        'registration_endpoint' => "$resource?op=register",
        'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'code_challenge_methods_supported' => ['S256'],
        'token_endpoint_auth_methods_supported' => ['none'],
    ]);
}

/* Dynamic client registration (RFC 7591): public clients, Claude's callbacks only */
if ($op === 'register') {
    if ($method !== 'POST') {
        json(405, ['error' => 'invalid_request'], ['Allow: POST']);
    }
    $in = input();
    $uris = $in['redirect_uris'] ?? null;
    if (!is_array($uris) || !$uris || count($uris) > 5 || array_diff($uris, $config['redirect_uris'])) {
        logLine('register_refused', ['redirect_uris' => is_array($uris) ? array_slice(array_map('strval', $uris), 0, 5) : null]);
        json(400, ['error' => 'invalid_redirect_uri', 'error_description' => 'only Claude connector callbacks are allowed']);
    }
    $id = bin2hex(random_bytes(16));
    $name = mb_substr(is_string($in['client_name'] ?? null) ? $in['client_name'] : 'MCP client', 0, 100);
    $uris = array_values(array_unique($uris));
    store('clients', function (array &$clients) use ($id, $name, $uris) {
        $clients[$id] = ['name' => $name, 'redirect_uris' => $uris, 'created' => time()];
        if (count($clients) > MAX_CLIENTS) {
            uasort($clients, fn($a, $b) => $a['created'] <=> $b['created']);
            $clients = array_slice($clients, -MAX_CLIENTS, null, true);
        }
    });
    logLine('register', ['client_id' => $id, 'client_name' => $name]);
    json(201, [
        'client_id' => $id,
        'client_id_issued_at' => time(),
        'client_name' => $name,
        'redirect_uris' => $uris,
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
    ]);
}

/* Authorization request: checked, stored, then the owner signs in on a short URL */
if ($op === 'authorize') {
    $p = $_GET;
    $client = store('clients', fn(array &$c) => $c[$p['client_id'] ?? ''] ?? null);
    $redirect = (string) ($p['redirect_uri'] ?? '');
    if (!$client || !in_array($redirect, $client['redirect_uris'], true)) {
        page(400, 'Помилка', '<p>Невідомий клієнт або адреса повернення.</p>');
    }
    $state = isset($p['state']) ? (string) $p['state'] : null;
    $back = fn(string $error) => redirect($redirect, array_filter(['error' => $error, 'state' => $state], 'is_string'));
    if (($p['response_type'] ?? '') !== 'code') {
        $back('unsupported_response_type');
    }
    if (($p['code_challenge_method'] ?? '') !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{43,128}$/', (string) ($p['code_challenge'] ?? ''))) {
        $back('invalid_request');
    }
    if (isset($p['resource']) && rtrim((string) $p['resource'], '/') !== rtrim($resource, '/')) {
        $back('invalid_target');
    }
    $req = bin2hex(random_bytes(16));
    store('logins', function (array &$logins) use ($req, $p, $redirect, $state, $client) {
        $logins[$req] = [
            'client_id' => $p['client_id'], 'client_name' => $client['name'], 'redirect_uri' => $redirect, 'state' => $state,
            'challenge' => $p['code_challenge'], 'exp' => time() + LOGIN_TTL, 'sends' => 0, 'tries' => 0,
            'code' => null, 'sent_at' => 0,
        ];
    });
    logLine('authorize', ['client_id' => $p['client_id']]);
    redirect($resource, ['op' => 'login', 'req' => $req]);
}

/* Owner sign-in and consent */
if ($op === 'login') {
    $req = (string) ($_GET['req'] ?? $_POST['req'] ?? '');
    $login = preg_match('/^[a-f0-9]{32}$/', $req) ? store('logins', fn(array &$l) => $l[$req] ?? null) : null;
    if (!$login) {
        page(400, 'Посилання застаріло', '<p>Почніть підключення в Claude ще раз.</p>');
    }
    $action = $method === 'POST' ? (string) ($_POST['action'] ?? '') : '';
    $self = htmlspecialchars("$resource?op=login");
    $hidden = '<input type="hidden" name="req" value="' . $req . '">';
    $message = '';

    if ($action === 'deny') {
        store('logins', function (array &$l) use ($req) {
            unset($l[$req]);
        });
        logLine('login_denied', ['client_id' => $login['client_id']]);
        redirect($login['redirect_uri'], array_filter(['error' => 'access_denied', 'state' => $login['state']], 'is_string'));
    }

    if ($action === 'send') {
        $sent = store('logins', function (array &$l) use ($req) {
            if (!isset($l[$req])) {
                return false;
            }
            $row = &$l[$req];
            if ($row['sends'] >= MAX_CODE_SENDS || time() - $row['sent_at'] < CODE_RESEND_GAP) {
                return null;
            }
            $code = (string) random_int(100000, 999999);
            $row['code'] = password_hash($code, PASSWORD_DEFAULT);
            $row['sends']++;
            $row['sent_at'] = time();
            $row['tries'] = 0;
            return $code;
        });
        if ($sent === false) {
            page(400, 'Посилання застаріло', '<p>Почніть підключення в Claude ще раз.</p>');
        }
        if ($sent === null) {
            $message = '<p>Код уже надіслано. Новий можна попросити за пів хвилини, до трьох разів.</p>';
        } elseif (!sendTelegram("Код для підключення Claude до Big Cats: $sent\n\nДіє 15 хвилин. Якщо ви нічого не підключаєте, нікому його не давайте.")) {
            logLine('code_send_failed');
            $message = '<p>Не вдалося надіслати код у Telegram. Спробуйте ще раз.</p>';
        } else {
            logLine('code_sent', ['client_id' => $login['client_id']]);
        }
        $login = store('logins', fn(array &$l) => $l[$req] ?? null);
    }

    if ($action === 'verify') {
        $code = preg_replace('/\D/', '', (string) ($_POST['code'] ?? ''));
        $ok = store('logins', function (array &$l) use ($req, $code) {
            if (!isset($l[$req])) {
                return false;
            }
            $row = &$l[$req];
            if ($row['code'] === null || $row['tries'] >= MAX_CODE_TRIES) {
                return false;
            }
            $row['tries']++;
            if (!password_verify($code, $row['code'])) {
                if ($row['tries'] >= MAX_CODE_TRIES) {
                    unset($l[$req]);
                }
                return false;
            }
            unset($l[$req]);
            return true;
        });
        if ($ok) {
            $authCode = token();
            store('codes', function (array &$c) use ($authCode, $login) {
                $c[hash('sha256', $authCode)] = [
                    'client_id' => $login['client_id'], 'redirect_uri' => $login['redirect_uri'],
                    'challenge' => $login['challenge'], 'exp' => time() + CODE_TTL,
                ];
            });
            logLine('login_ok', ['client_id' => $login['client_id']]);
            redirect($login['redirect_uri'], array_filter(['code' => $authCode, 'state' => $login['state']], 'is_string'));
        }
        logLine('code_wrong', ['client_id' => $login['client_id']]);
        $login = store('logins', fn(array &$l) => $l[$req] ?? null);
        if (!$login) {
            page(400, 'Забагато спроб', '<p>Почніть підключення в Claude ще раз.</p>');
        }
        $message = '<p>Код не підходить. Залишилось спроб: ' . (MAX_CODE_TRIES - $login['tries']) . '.</p>';
    }

    $who = htmlspecialchars($login['client_name']);
    if ($login['code'] === null) {
        page(200, 'Підключення Claude', $message . "<p><b>$who</b> просить доступ до інструментів Big Cats.</p>"
            . '<p>Щоб підтвердити, що це ви, бот надішле код у Telegram.</p>'
            . "<form method=\"post\" action=\"$self\">$hidden<button name=\"action\" value=\"send\">Надіслати код</button>"
            . '<button name="action" value="deny">Відмовити</button></form>');
    }
    page(200, 'Введіть код', $message . "<p>Код для <b>$who</b> надіслано в Telegram.</p>"
        . "<form method=\"post\" action=\"$self\">$hidden<input name=\"code\" inputmode=\"numeric\" autocomplete=\"one-time-code\" "
        . 'maxlength="6" required autofocus><button name="action" value="verify">Підтвердити</button></form>'
        . "<form method=\"post\" action=\"$self\">$hidden<button name=\"action\" value=\"send\">Надіслати ще раз</button>"
        . '<button name="action" value="deny">Відмовити</button></form>');
}

/* Token endpoint: authorization_code with PKCE, refresh_token with rotation */
if ($op === 'token') {
    if ($method !== 'POST') {
        json(405, ['error' => 'invalid_request'], ['Allow: POST']);
    }
    $in = input();
    $clientId = (string) ($in['client_id'] ?? '');
    $grant = (string) ($in['grant_type'] ?? '');
    if ($grant === 'authorization_code') {
        $key = hash('sha256', (string) ($in['code'] ?? ''));
        $code = store('codes', function (array &$c) use ($key) {
            $row = $c[$key] ?? null;
            unset($c[$key]);
            return $row;
        });
        if (
            !$code || $code['client_id'] !== $clientId || $code['redirect_uri'] !== ($in['redirect_uri'] ?? '')
            || !hash_equals($code['challenge'], pkce((string) ($in['code_verifier'] ?? '')))
        ) {
            logLine('token_refused', ['grant' => $grant, 'client_id' => $clientId]);
            json(400, ['error' => 'invalid_grant']);
        }
    } elseif ($grant === 'refresh_token') {
        $key = hash('sha256', (string) ($in['refresh_token'] ?? ''));
        $old = store('tokens', function (array &$t) use ($key) {
            $row = $t["r:$key"] ?? null;
            unset($t["r:$key"]);
            return $row;
        });
        if (!$old || $old['client_id'] !== $clientId) {
            logLine('token_refused', ['grant' => $grant, 'client_id' => $clientId]);
            json(400, ['error' => 'invalid_grant']);
        }
    } else {
        json(400, ['error' => 'unsupported_grant_type']);
    }
    $access = token();
    $refresh = token();
    store('tokens', function (array &$t) use ($access, $refresh, $clientId) {
        $t['a:' . hash('sha256', $access)] = ['client_id' => $clientId, 'exp' => time() + ACCESS_TTL];
        $t['r:' . hash('sha256', $refresh)] = ['client_id' => $clientId, 'exp' => time() + REFRESH_TTL];
    });
    logLine('token', ['grant' => $grant, 'client_id' => $clientId]);
    json(200, ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => ACCESS_TTL, 'refresh_token' => $refresh]);
}

if ($op !== '' || ($path !== $resourcePath && $path !== $resourcePath . '/' && !str_starts_with($path, $resourcePath . '/index.php'))) {
    json(404, ['error' => 'not_found']);
}

/* MCP endpoint: check the access token, then forward the call to the API */
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$bearer = preg_match('/^Bearer\s+(\S+)$/i', $auth, $m) ? $m[1] : null;
$valid = $bearer !== null && store('tokens', fn(array &$t) => isset($t['a:' . hash('sha256', $bearer)]));
if (!$valid) {
    $challenge = 'Bearer resource_metadata="' . $origin . '/.well-known/oauth-protected-resource' . $resourcePath . '"';
    json(401, ['error' => $bearer === null ? 'unauthorized' : 'invalid_token'], [
        'WWW-Authenticate: ' . $challenge . ($bearer === null ? '' : ', error="invalid_token"'),
    ]);
}
if ($method !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

$body = (string) file_get_contents('php://input', false, null, 0, MAX_BODY + 1);
if (strlen($body) > MAX_BODY) {
    json(413, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Request too large']]);
}
$headers = ['Authorization: Bearer ' . $config['upstream_token'], 'Expect:'];
foreach (
    ['CONTENT_TYPE' => 'Content-Type', 'HTTP_ACCEPT' => 'Accept', 'HTTP_MCP_PROTOCOL_VERSION' => 'MCP-Protocol-Version',
    'HTTP_MCP_SESSION_ID' => 'Mcp-Session-Id', 'HTTP_LAST_EVENT_ID' => 'Last-Event-ID'] as $key => $name
) {
    if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
        $headers[] = "$name: " . $_SERVER[$key];
    }
}
$replyHeaders = [];
set_time_limit(UPSTREAM_TIMEOUT + 20);
$ch = curl_init($config['upstream']);
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $body,
    CURLOPT_HTTPHEADER => $headers,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_TIMEOUT => UPSTREAM_TIMEOUT,
    CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$replyHeaders) {
        if (preg_match('/^(content-type|mcp-session-id):\s*(.+?)\s*$/i', $line, $h)) {
            $replyHeaders[strtolower($h[1])] = $h[2];
        }
        return strlen($line);
    },
]);
$reply = curl_exec($ch);
$status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
$error = curl_error($ch);
curl_close($ch);

$rpc = json_decode($body, true);
$rpcId = is_array($rpc) && array_key_exists('id', $rpc) ? $rpc['id'] : null;
if ($reply === false || $status === 0) {
    logLine('upstream_error', ['error' => $error]);
    json(502, ['jsonrpc' => '2.0', 'id' => $rpcId, 'error' => ['code' => -32603, 'message' => 'Big Cats API unreachable']]);
}
if ($status === 401 || $status === 403) {
    logLine('upstream_refused', ['status' => $status]);
    json(502, ['jsonrpc' => '2.0', 'id' => $rpcId, 'error' => ['code' => -32603, 'message' => 'Big Cats API refused the gateway token']]);
}
http_response_code($status);
header('Cache-Control: no-store');
if (isset($replyHeaders['content-type'])) {
    header('Content-Type: ' . $replyHeaders['content-type']);
}
if (isset($replyHeaders['mcp-session-id'])) {
    header('Mcp-Session-Id: ' . $replyHeaders['mcp-session-id']);
}
echo $reply;
