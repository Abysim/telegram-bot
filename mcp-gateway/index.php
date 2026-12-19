<?php

/**
 * MCP gateway for Claude's custom connectors (https://bot.abysim.com/mcp and /mcp-<name>).
 *
 * The Big Cats MCP servers (the API on api.abysim.com, the site) run on a host whose firewall drops claude.ai's OAuth
 * requests. This script does the OAuth part for claude.ai (discovery, dynamic client registration, PKCE S256, refresh
 * tokens) and forwards each authenticated JSON-RPC call to the server behind the connector's URL with that server's
 * fixed bearer token, which never leaves this server. Each connector URL is its own OAuth issuer, and its client ids,
 * sign-ins, codes and tokens work only there. Only the
 * owner can approve a connection: the consent page links to the bot, which gives a one-time code to the owner only.
 *
 * Client ids and pending sign-ins are signed strings, not stored, so requests from strangers write nothing here.
 * Settings: private/mcp_config.php next to the web root (see config.example.php). Not part of the Telegram bot.
 */

declare(strict_types=1);

namespace McpGateway;

require __DIR__ . '/lib.php';

const MAX_BODY = 1048576;
const UPSTREAM_TIMEOUT = 230;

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
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$op = str($_GET, 'op');
// The connector this request is for: its URL path, or the path after a discovery document's name. A discovery
// request without a path is for the first connector.
$mainPath = array_key_first($config['servers']);
$resourcePath = preg_match('#^/\.well-known/[a-z-]+(/.*)?$#D', $path, $wk) ? ($wk[1] ?? $mainPath) : $path;
$server = $config['servers'][$resourcePath] ?? null;
if ($server === null) {
    json(404, ['error' => 'not_found']);
}
$resource = $server['resource'];
$origin = origin($resource);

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
        'client_id' => sign('c', ['n' => $name, 'u' => $index, 's' => $resourcePath]),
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
    if (!$client || ($client['s'] ?? $mainPath) !== $resourcePath || !in_array($redirect, $uris, true)) {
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
        'c' => $clientId, 'n' => $client['n'], 'r' => $redirect, 's' => $state, 'ch' => $challenge, 'p' => $resourcePath,
        'ip' => $_SERVER['REMOTE_ADDR'] ?? '', 'at' => time(), 'x' => bin2hex(random_bytes(16)),
    ]);
    redirect($resource, ['op' => 'login', 'req' => $req]);
}

/* Consent page: the owner gets a code from the bot and types it here */
if ($op === 'login') {
    $req = str($_GET, 'req') ?: str($_POST, 'req');
    $login = unsign('l', $req);
    if (!$login || $login['at'] < time() - LOGIN_TTL || ($login['p'] ?? $mainPath) !== $resourcePath) {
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
            store('codes', function (array &$c) use ($authCode, $login, $cid, $resourcePath) {
                $c[hash('sha256', $authCode)] = [
                    'client_id' => $login['c'], 'redirect_uri' => $login['r'], 'challenge' => $login['ch'],
                    'cid' => $cid, 'srv' => $resourcePath, 'exp' => time() + CODE_TTL,
                ];
            });
            logLine('login_ok', ['srv' => $resourcePath, 'cid' => $cid, 'client_name' => $login['n'], 'request_ip' => $login['ip']]);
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
        . '<p><b>' . htmlspecialchars($login['n']) . '</b> просить доступ до інструментів «' . htmlspecialchars($server['title'])
        . '» (' . htmlspecialchars($resource) . '). Запит з адреси '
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
            !$code || $code['client_id'] !== $clientId || ($code['srv'] ?? $mainPath) !== $resourcePath
            || $code['redirect_uri'] !== str($in, 'redirect_uri')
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
        if (!$old || $old['client_id'] !== $clientId || ($old['srv'] ?? $mainPath) !== $resourcePath) {
            json(400, ['error' => 'invalid_grant']);
        }
        $cid = $old['cid'];
    } else {
        json(400, ['error' => 'unsupported_grant_type']);
    }
    $access = token();
    $refresh = token();
    store('tokens', function (array &$t) use ($access, $refresh, $clientId, $cid, $resourcePath) {
        $row = ['client_id' => $clientId, 'cid' => $cid, 'srv' => $resourcePath];
        $t['a:' . hash('sha256', $access)] = $row + ['exp' => time() + ACCESS_TTL];
        $t['r:' . hash('sha256', $refresh)] = $row + ['exp' => time() + REFRESH_TTL];
    });
    logLine('token', ['srv' => $resourcePath, 'grant' => $grant, 'cid' => $cid]);
    json(200, ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => ACCESS_TTL, 'refresh_token' => $refresh]);
}

if ($op !== '' || $path !== $resourcePath) {
    json(404, ['error' => 'not_found']);
}

/* MCP endpoint: check the access token, then forward the call to this connector's server */
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$bearer = preg_match('/^Bearer\s+(\S+)$/i', $auth, $m) ? $m[1] : null;
$session = $bearer === null ? null : store('tokens', fn(array &$t) => $t['a:' . hash('sha256', $bearer)] ?? null);
// Tokens from before there were several connectors carry no srv: they are the first connector's.
if ($session && ($session['srv'] ?? $mainPath) !== $resourcePath) {
    $session = null;
}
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
$headers = ['Authorization: Bearer ' . $server['upstream_token'], 'Expect:'];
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
$started = microtime(true);
$ch = curl_init($server['upstream']);
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $body,
    CURLOPT_HTTPHEADER => $headers,
    CURLOPT_USERAGENT => 'bigcats-mcp-gateway',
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

// One log line per call: which connection, which methods and tools, the API's status.
$rpc = json_decode($body, true);
$calls = is_array($rpc) ? (array_is_list($rpc) ? $rpc : [$rpc]) : [];
$names = array_map(fn($c) => is_array($c) ? trim(str($c, 'method') . ' ' . (is_array($c['params'] ?? null) ? str($c['params'], 'name') : '')) : '?', array_slice($calls, 0, 10));
logLine('call', [
    'srv' => $resourcePath, 'cid' => $session['cid'], 'rpc' => mb_substr(implode(', ', $names), 0, 300), 'status' => $status,
    'ms' => (int) ((microtime(true) - $started) * 1000),
]);

$rpcId = is_array($rpc) && array_key_exists('id', $rpc) ? $rpc['id'] : null;
if ($reply === false || $status === 0) {
    logLine('upstream_error', ['error' => $error]);
    json(502, ['jsonrpc' => '2.0', 'id' => $rpcId, 'error' => ['code' => -32603, 'message' => $server['title'] . ' unreachable']]);
}
if ($status === 401 || $status === 403) {
    json(502, ['jsonrpc' => '2.0', 'id' => $rpcId, 'error' => ['code' => -32603, 'message' => $server['title'] . ' refused the gateway token']]);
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
