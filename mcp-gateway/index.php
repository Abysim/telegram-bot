<?php

/**
 * MCP gateway for Claude's custom connector (https://bot.abysim.com/mcp).
 *
 * The Big Cats MCP server runs on api.abysim.com, whose host firewall drops claude.ai's OAuth requests. This script
 * does the OAuth part for claude.ai (discovery, dynamic client registration, PKCE S256, refresh tokens) and forwards
 * each authenticated JSON-RPC call to the API with its fixed bearer token, which never leaves this server. Only the
 * owner can approve a connection: the consent page links to the bot, which gives a one-time code to the owner only.
 *
 * Client ids and pending sign-ins are signed strings, not stored, so requests from strangers write nothing here.
 * Settings: private/mcp_config.php next to the web root (see config.example.php). Not part of the Telegram bot.
 */

declare(strict_types=1);

namespace McpGateway;

require __DIR__ . '/lib.php';
require __DIR__ . '/servers.php';

const MAX_BODY = 1048576;
const UPSTREAM_TIMEOUT = 230;
// For another server's tools/list and instructions, asked beside the API's.
const SERVER_LIST_TIMEOUT = 10;

set_exception_handler(function (\Throwable $e): void {
    try {
        logLine('error', ['message' => mb_substr($e->getMessage(), 0, 300)]);
    } catch (\Throwable) {
    }
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json');
    }
    echo '{"error":"server_error"}';
});

$config = config();
$resource = $config['resource'];
$origin = preg_replace('#^(https?://[^/]+).*$#', '$1', $resource);
$resourcePath = (string) parse_url($resource, PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$op = str($_GET, 'op');

/** The value as a string, or '' when it's missing or not a string (an array from ?x[]=). */
function str(array $from, string $key): string
{
    return is_string($from[$key] ?? null) ? $from[$key] : '';
}

function token(): string
{
    return b64(random_bytes(32));
}

function json(int $status, array $body, array $headers = []): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    foreach ($headers as $h) {
        header($h);
    }
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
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
    $origins = array_unique(array_map(fn($u) => preg_replace('#^(https://[^/]+).*$#', '$1', $u), config()['redirect_uris']));
    // form-action also covers the redirect after the code form, which goes to Claude's callback.
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self' " . implode(' ', $origins) . "; frame-ancestors 'none'");
    header('Referrer-Policy: no-referrer');
    echo '<!doctype html><html lang="uk"><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
        . '<title>' . htmlspecialchars($title) . '</title><style>body{font:18px/1.5 sans-serif;max-width:32em;margin:2em auto;'
        . 'padding:0 1em}button,input,a.b{font-size:20px;padding:10px 18px;margin:6px 6px 6px 0}input{width:7em;'
        . 'letter-spacing:.2em}a.b{display:inline-block;border:1px solid;border-radius:4px;text-decoration:none}</style><h2>'
        . htmlspecialchars($title) . '</h2>' . $body . '</html>';
    exit;
}

function input(): array
{
    if (str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        $data = json_decode((string) file_get_contents('php://input', false, null, 0, MAX_BODY), true);
        return is_array($data) ? $data : [];
    }
    return $_POST;
}

function pkce(string $verifier): string
{
    return b64(hash('sha256', $verifier, true));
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

/* Dynamic client registration (RFC 7591): public clients, Claude's callbacks only. The client id is signed. */
if ($op === 'register') {
    if ($method !== 'POST') {
        json(405, ['error' => 'invalid_request'], ['Allow: POST']);
    }
    $in = input();
    $uris = $in['redirect_uris'] ?? null;
    $strings = is_array($uris) && $uris && count($uris) <= 5 && count(array_filter($uris, 'is_string')) === count($uris);
    $index = $strings ? array_map(fn($u) => array_search($u, $config['redirect_uris'], true), array_values(array_unique($uris))) : [false];
    if (in_array(false, $index, true)) {
        json(400, ['error' => 'invalid_redirect_uri', 'error_description' => 'only Claude connector callbacks are allowed']);
    }
    $name = mb_substr(str($in, 'client_name') ?: 'MCP client', 0, 60);
    json(201, [
        'client_id' => sign('c', ['n' => $name, 'u' => $index]),
        'client_id_issued_at' => time(),
        'client_name' => $name,
        'redirect_uris' => array_map(fn($i) => $config['redirect_uris'][$i], $index),
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
    ]);
}

/* Authorization request: checked, then carried to the consent page as a signed string */
if ($op === 'authorize') {
    $p = $_GET;
    $clientId = str($p, 'client_id');
    $client = unsign('c', $clientId);
    $uris = array_map(fn($i) => $config['redirect_uris'][$i] ?? null, is_array($client['u'] ?? null) ? $client['u'] : []);
    $redirect = str($p, 'redirect_uri');
    if (!$client || !in_array($redirect, $uris, true)) {
        page(400, 'Помилка', '<p>Невідомий клієнт або адреса повернення.</p>');
    }
    $state = isset($p['state']) ? str($p, 'state') : null;
    $back = fn(string $error) => redirect($redirect, array_filter(['error' => $error, 'state' => $state], 'is_string'));
    if (str($p, 'response_type') !== 'code') {
        $back('unsupported_response_type');
    }
    $challenge = str($p, 'code_challenge');
    if (str($p, 'code_challenge_method') !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{43,128}$/', $challenge) || strlen((string) $state) > 512) {
        $back('invalid_request');
    }
    if (isset($p['resource']) && rtrim(str($p, 'resource'), '/') !== rtrim($resource, '/')) {
        $back('invalid_target');
    }
    $req = sign('l', [
        'c' => $clientId, 'n' => $client['n'], 'r' => $redirect, 's' => $state, 'ch' => $challenge,
        'ip' => $_SERVER['REMOTE_ADDR'] ?? '', 'at' => time(), 'x' => bin2hex(random_bytes(16)),
    ]);
    redirect($resource, ['op' => 'login', 'req' => $req]);
}

/* Consent page: the owner gets a code from the bot and types it here */
if ($op === 'login') {
    $req = str($_GET, 'req') ?: str($_POST, 'req');
    $login = unsign('l', $req);
    if (!$login || $login['at'] < time() - LOGIN_TTL) {
        page(400, 'Посилання застаріло', '<p>Почніть підключення в Claude ще раз.</p>');
    }
    $nonce = $login['x'];
    $action = $method === 'POST' ? str($_POST, 'action') : '';
    $message = '';

    if ($action === 'deny') {
        store('logins', function (array &$l) use ($nonce) {
            if (isset($l[$nonce])) {
                $l[$nonce]['code'] = null;
                $l[$nonce]['tries'] = MAX_CODE_TRIES;
            }
        });
        redirect($login['r'], array_filter(['error' => 'access_denied', 'state' => $login['s']], 'is_string'));
    }

    if ($action === 'verify') {
        $code = (string) preg_replace('/\D/', '', str($_POST, 'code'));
        $result = store('logins', function (array &$l) use ($nonce, $code) {
            if (!isset($l[$nonce])) {
                return 'nocode';
            }
            $row = &$l[$nonce];
            if ($row['code'] === null || $row['tries'] >= MAX_CODE_TRIES) {
                return 'closed';
            }
            $row['tries']++;
            if (hash_equals($row['code'], codeHash($nonce, $code))) {
                $row['code'] = null;
                $row['tries'] = MAX_CODE_TRIES;
                return 'ok';
            }
            if ($row['tries'] >= MAX_CODE_TRIES) {
                $row['code'] = null;
                return 'closed';
            }
            return MAX_CODE_TRIES - $row['tries'];
        });
        if ($result === 'ok') {
            $authCode = token();
            $cid = bin2hex(random_bytes(4));
            store('codes', function (array &$c) use ($authCode, $login, $cid) {
                $c[hash('sha256', $authCode)] = [
                    'client_id' => $login['c'], 'redirect_uri' => $login['r'], 'challenge' => $login['ch'],
                    'cid' => $cid, 'exp' => time() + CODE_TTL,
                ];
            });
            logLine('login_ok', ['cid' => $cid, 'client_name' => $login['n'], 'request_ip' => $login['ip']]);
            redirect($login['r'], array_filter(['code' => $authCode, 'state' => $login['s']], 'is_string'));
        }
        if ($result === 'closed') {
            page(400, 'Запит закрито', '<p>Почніть підключення в Claude ще раз.</p>');
        }
        if ($result === 'nocode') {
            $message = '<p>Коду ще немає: відкрийте бота за посиланням нижче й натисніть Start.</p>';
        } else {
            logLine('code_wrong', ['tries_left' => $result]);
            $message = "<p>Код не підходить. Залишилось спроб: $result.</p>";
        }
    }

    $bot = 'https://t.me/' . rawurlencode($config['bot_username']) . '?start=mcp_' . $nonce;
    $self = htmlspecialchars("$resource?op=login");
    $hidden = '<input type="hidden" name="req" value="' . htmlspecialchars($req) . '">';
    page(200, 'Підключення Claude', $message
        . '<p><b>' . htmlspecialchars($login['n']) . '</b> просить доступ до інструментів Big Cats. Запит з адреси '
        . htmlspecialchars($login['ip']) . ' о ' . gmdate('H:i', $login['at']) . ' UTC.</p>'
        . '<p>Продовжуйте, лише якщо ви щойно самі натиснули Connect у Claude.</p>'
        . "<p>1. <a class=\"b\" href=\"$bot\" target=\"_blank\" rel=\"noopener\">Відкрийте бота</a> і натисніть Start: він надішле код.</p>"
        . "<form method=\"post\" action=\"$self\">$hidden<p>2. Введіть код:</p><input name=\"code\" inputmode=\"numeric\" "
        . 'autocomplete="one-time-code" maxlength="6" required><button name="action" value="verify">Підтвердити</button></form>'
        . "<form method=\"post\" action=\"$self\">$hidden<button name=\"action\" value=\"deny\">Відмовити</button></form>");
}

/* Token endpoint: authorization_code with PKCE, refresh_token with rotation */
if ($op === 'token') {
    if ($method !== 'POST') {
        json(405, ['error' => 'invalid_request'], ['Allow: POST']);
    }
    $in = input();
    $clientId = str($in, 'client_id');
    $grant = str($in, 'grant_type');
    if ($grant === 'authorization_code') {
        $key = hash('sha256', str($in, 'code'));
        $code = store('codes', function (array &$c) use ($key) {
            $row = $c[$key] ?? null;
            unset($c[$key]);
            return $row;
        });
        if (
            !$code || $code['client_id'] !== $clientId || $code['redirect_uri'] !== str($in, 'redirect_uri')
            || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/', str($in, 'code_verifier'))
            || !hash_equals($code['challenge'], pkce(str($in, 'code_verifier')))
        ) {
            json(400, ['error' => 'invalid_grant']);
        }
        $cid = $code['cid'];
    } elseif ($grant === 'refresh_token') {
        $key = 'r:' . hash('sha256', str($in, 'refresh_token'));
        $old = store('tokens', function (array &$t) use ($key) {
            if (!isset($t[$key])) {
                return null;
            }
            $t[$key]['exp'] = min($t[$key]['exp'], time() + REFRESH_GRACE);
            return $t[$key];
        });
        if (!$old || $old['client_id'] !== $clientId) {
            json(400, ['error' => 'invalid_grant']);
        }
        $cid = $old['cid'];
    } else {
        json(400, ['error' => 'unsupported_grant_type']);
    }
    $access = token();
    $refresh = token();
    store('tokens', function (array &$t) use ($access, $refresh, $clientId, $cid) {
        $t['a:' . hash('sha256', $access)] = ['client_id' => $clientId, 'cid' => $cid, 'exp' => time() + ACCESS_TTL];
        $t['r:' . hash('sha256', $refresh)] = ['client_id' => $clientId, 'cid' => $cid, 'exp' => time() + REFRESH_TTL];
    });
    logLine('token', ['grant' => $grant, 'cid' => $cid]);
    json(200, ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => ACCESS_TTL, 'refresh_token' => $refresh]);
}

if ($op !== '' || $path !== $resourcePath) {
    json(404, ['error' => 'not_found']);
}

/* MCP endpoint: check the access token, then forward the call to the API, or to the server it is for (servers.php) */
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$bearer = preg_match('/^Bearer\s+(\S+)$/i', $auth, $m) ? $m[1] : null;
$session = $bearer === null ? null : store('tokens', fn(array &$t) => $t['a:' . hash('sha256', $bearer)] ?? null);
if (!$session) {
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

/**
 * Posts JSON-RPC bodies to servers at once, each with its own token and timeout: per job [status, body, content-type,
 * session id, curl error]. A job is [server, body, send the session headers, timeout in seconds].
 */
function postAll(array $jobs): array
{
    $multi = curl_multi_init();
    $handles = $replies = [];
    foreach ($jobs as $key => [$server, $body, $session, $timeout]) {
        $headers = ['Authorization: Bearer ' . $server['upstream_token'], 'Expect:', 'Content-Type: application/json'];
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        $headers[] = 'Accept: ' . ($accept !== '' ? $accept : 'application/json, text/event-stream');
        $pass = ['HTTP_MCP_PROTOCOL_VERSION' => 'MCP-Protocol-Version'];
        if ($session) {
            // Session ids are the API's: another server never issued them.
            $pass += ['HTTP_MCP_SESSION_ID' => 'Mcp-Session-Id', 'HTTP_LAST_EVENT_ID' => 'Last-Event-ID'];
        }
        foreach ($pass as $var => $name) {
            if (isset($_SERVER[$var]) && $_SERVER[$var] !== '') {
                $headers[] = "$name: " . $_SERVER[$var];
            }
        }
        $replies[$key] = [];
        $ch = curl_init($server['upstream']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => 'bigcats-mcp-gateway',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(15, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$replies, $key) {
                if (preg_match('/^(content-type|mcp-session-id):\s*(.+?)\s*$/i', $line, $h)) {
                    $replies[$key][strtolower($h[1])] = $h[2];
                }
                return strlen($line);
            },
        ]);
        curl_multi_add_handle($multi, $ch);
        $handles[$key] = $ch;
    }
    do {
        $state = curl_multi_exec($multi, $running);
        if ($running) {
            curl_multi_select($multi, 1.0);
        }
    } while ($running && $state === CURLM_OK);
    $out = [];
    foreach ($handles as $key => $ch) {
        $body = curl_multi_getcontent($ch);
        $error = curl_error($ch);
        $status = $error === '' && is_string($body) ? (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE) : 0;
        $out[$key] = [$status, $status === 0 ? '' : (string) $body, $replies[$key]['content-type'] ?? '', $replies[$key]['mcp-session-id'] ?? null,
            $status === 0 && $error === '' ? 'no response' : $error];
        curl_multi_remove_handle($multi, $ch);
        curl_close($ch);
    }
    curl_multi_close($multi);
    return $out;
}

/** The body of a request the gateway makes itself. */
function request(string $method, array $params): string
{
    return json_encode(['jsonrpc' => '2.0', 'id' => 'gw', 'method' => $method, 'params' => $params ?: new \stdClass()], JSON_UNESCAPED_SLASHES);
}

/** A reply's JSON-RPC result, or null (logged) when the request failed. */
function resultOf(array $reply, array $server, string $method): ?array
{
    [$status, $body, $type, , $error] = $reply;
    $message = $status === 200 ? rpcMessage($body, $type) : null;
    if (!is_array($message['result'] ?? null)) {
        logLine('upstream_error', ['to' => $server['name'], 'method' => $method, 'status' => $status, 'error' => mb_substr($error, 0, 200)]);
        return null;
    }
    return $message['result'];
}

/**
 * Every server's whole tools/list, the servers asked at once: name => tools, or null for a server whose list failed
 * on any page (a partial list would hide tools without saying so).
 */
function allTools(array $servers): array
{
    $lists = $cursors = [];
    foreach ($servers as $key => $server) {
        $lists[$key] = [];
        $cursors[$key] = null;
    }
    $pending = array_keys($servers);
    for ($page = 0; $pending && $page < 20; $page++) {
        $jobs = [];
        foreach ($pending as $key) {
            $jobs[$key] = [$servers[$key], request('tools/list', $cursors[$key] === null ? [] : ['cursor' => $cursors[$key]]), false, timeoutFor($key)];
        }
        $next = [];
        foreach (postAll($jobs) as $key => $reply) {
            $result = resultOf($reply, $servers[$key], 'tools/list');
            if ($result === null) {
                $lists[$key] = null;
                continue;
            }
            array_push($lists[$key], ...(is_array($result['tools'] ?? null) ? $result['tools'] : []));
            $cursor = is_string($result['nextCursor'] ?? null) && $result['nextCursor'] !== '' ? $result['nextCursor'] : null;
            if ($cursor !== null) {
                $cursors[$key] = $cursor;
                $next[] = $key;
            }
        }
        $pending = $next;
    }
    return $lists;
}

/** The API may run long tools (a deploy's status fetches from GitHub); another server's list or instructions may not hold the API's up. */
function timeoutFor(string $key): int
{
    return $key === MAIN ? UPSTREAM_TIMEOUT : SERVER_LIST_TIMEOUT;
}

$servers = [MAIN => ['name' => MAIN, 'prefix' => '', 'upstream' => $config['upstream'], 'upstream_token' => $config['upstream_token'], 'title' => 'Big Cats API']];
$extra = extraServers($config, fn(string $problem) => logLine('config_error', ['problem' => $problem]));
$servers += $extra;
$rpc = json_decode($body, true);
if (is_array($rpc) && $rpc !== [] && array_is_list($rpc)) {
    // MCP has no batches since 2025-06-18, and a batch would get past the routing below (the project rule).
    logLine('call', ['cid' => $session['cid'], 'rpc' => 'batch', 'status' => 400]);
    json(400, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Batch requests are not supported']]);
}
// A single request (not a notification): the methods the gateway joins or routes.
$single = is_array($rpc) && $rpc !== [] && !array_is_list($rpc) && array_key_exists('id', $rpc);
$rpcMethod = $single ? str($rpc, 'method') : '';
$rpcId = is_array($rpc) && array_key_exists('id', $rpc) ? $rpc['id'] : null;
$params = $single && is_array($rpc['params'] ?? null) ? $rpc['params'] : [];
set_time_limit(UPSTREAM_TIMEOUT + SERVER_LIST_TIMEOUT + 20);
$started = microtime(true);
$target = MAIN;
// The names a tool call must say the project for: the tools both the API and another server have, as the last
// tools/list found them.
$sharedFile = $config['data_dir'] . '/shared-tools.json';

$done = function (int $status, string $to, string $note = '') use ($rpc, $session, $started): void {
    // One log line per call: which connection, which methods and tools, which server and its status.
    $calls = is_array($rpc) ? (array_is_list($rpc) ? $rpc : [$rpc]) : [];
    $names = array_map(fn($c) => is_array($c) ? trim(str($c, 'method') . ' ' . (is_array($c['params'] ?? null) ? str($c['params'], 'name') : '')) : '?', array_slice($calls, 0, 10));
    logLine('call', array_filter([
        'cid' => $session['cid'], 'rpc' => mb_substr(implode(', ', $names), 0, 300), 'to' => $to, 'status' => $status,
        'ms' => (int) ((microtime(true) - $started) * 1000), 'note' => $note,
    ], fn($v) => $v !== ''));
};

if ($extra && $rpcMethod === 'tools/list' && !isset($params['cursor'])) {
    $lists = allTools($servers);
    if ($lists[MAIN] === null) {
        $done(502, MAIN);
        json(502, ['jsonrpc' => '2.0', 'id' => $rpcId, 'error' => ['code' => -32603, 'message' => 'Big Cats API unreachable, refused the gateway token or gave an incomplete tool list']]);
    }
    // A server that is down leaves its tools out; the API's still work.
    $up = array_filter($lists, fn($l) => $l !== null);
    $tools = mergeTools($up, $extra);
    $shared = array_values(array_map(fn($t) => $t['name'], array_filter($tools, fn($t) => isset($t['inputSchema']['properties']['project']))));
    if ($shared !== [] || count($up) === count($lists)) {
        // Kept while a server is down, so a call still has to name the project.
        file_put_contents($sharedFile, json_encode($shared), LOCK_EX);
    }
    $done(200, implode('+', array_keys($up)));
    json(200, ['jsonrpc' => '2.0', 'id' => $rpcId, 'result' => ['tools' => $tools]]);
}

if ($extra && $rpcMethod === 'tools/call') {
    $shared = json_decode((string) @file_get_contents($sharedFile), true);
    $routed = route($params, $extra, is_array($shared) ? $shared : []);
    if (is_string($routed)) {
        $done(200, MAIN, $routed);
        json(200, ['jsonrpc' => '2.0', 'id' => $rpcId, 'error' => ['code' => -32602, 'message' => $routed]]);
    }
    [$target, $params] = $routed;
    $rpc['params'] = $params;
    $body = json_encode($rpc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}

$jobs = [MAIN => [$servers[$target], $body, $target === MAIN, UPSTREAM_TIMEOUT]];
if ($extra && $rpcMethod === 'initialize') {
    // The other servers' instructions, asked together with the API, so a slow server costs at most its short timeout.
    foreach ($extra as $key => $server) {
        $jobs[$key] = [$server, request('initialize', $params), false, SERVER_LIST_TIMEOUT];
    }
}
$replies = postAll($jobs);
[$status, $reply, $type, $sessionId, $error] = $replies[MAIN];

if (count($jobs) > 1 && $status === 200 && is_array($message = rpcMessage($reply, $type)) && is_array($message['result'] ?? null)) {
    // The other servers' instructions join the API's, so Claude knows their tools too.
    $text = (string) ($message['result']['instructions'] ?? '');
    foreach ($extra as $key => $server) {
        $result = resultOf($replies[$key], $server, 'initialize');
        if (is_string($result['instructions'] ?? null) && $result['instructions'] !== '') {
            $text .= "\n\n--- project $key ({$server['title']}): tools named {$server['prefix']}*, and project: $key on the tools both have (project is required there) ---\n" . $result['instructions'];
        }
    }
    $message['result']['instructions'] = $text;
    $reply = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $type = 'application/json';
}

$done($status, $target);
$title = $servers[$target]['title'];
if ($status === 0) {
    logLine('upstream_error', ['to' => $target, 'error' => $error]);
    json(502, ['jsonrpc' => '2.0', 'id' => $rpcId, 'error' => ['code' => -32603, 'message' => "$title unreachable"]]);
}
if ($status === 401 || $status === 403) {
    json(502, ['jsonrpc' => '2.0', 'id' => $rpcId, 'error' => ['code' => -32603, 'message' => "$title refused the gateway token"]]);
}
http_response_code($status);
header('Cache-Control: no-store');
if ($type !== '') {
    header('Content-Type: ' . $type);
}
if ($sessionId !== null && $target === MAIN) {
    header('Mcp-Session-Id: ' . $sessionId);
}
echo $reply;
