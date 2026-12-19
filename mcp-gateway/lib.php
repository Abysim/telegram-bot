<?php

/**
 * Shared by the MCP gateway (index.php) and the bot's /start command, which gives the owner the sign-in code.
 */

declare(strict_types=1);

namespace McpGateway;

const LOGIN_TTL = 900;
const CODE_TTL = 300;
const ACCESS_TTL = 86400;
const REFRESH_TTL = 30 * 86400;
// A used refresh token keeps working this long, so two refreshes at once don't end the connection.
const REFRESH_GRACE = 60;
const MAX_CODE_SENDS = 3;
const MAX_CODE_TRIES = 5;

function config(): array
{
    static $config;
    if ($config === null) {
        $file = getenv('MCP_GATEWAY_CONFIG') ?: dirname(__DIR__, 2) . '/private/mcp_config.php';
        if (!is_file($file)) {
            throw new \RuntimeException("$file is missing");
        }
        $config = require $file;
        foreach (['resource', 'upstream', 'upstream_token', 'signing_key', 'owner_chat_id', 'bot_username', 'data_dir'] as $key) {
            if (empty($config[$key])) {
                throw new \RuntimeException("mcp_config.php: $key is not set");
            }
        }
        $config['servers'] = servers($config);
        if (!is_dir($config['data_dir'])) {
            mkdir($config['data_dir'], 0700, true);
        }
    }
    return $config;
}

/**
 * The connectors this gateway serves, keyed by their URL path: the top-level resource first, then 'servers'.
 * Each path is /mcp or /mcp-<name>, as the .htaccess routes them, all on the same host.
 *
 * @return array<string, array{resource: string, upstream: string, upstream_token: string, title: string}>
 */
function servers(array $config): array
{
    $list = [['resource' => $config['resource'], 'upstream' => $config['upstream'],
        'upstream_token' => $config['upstream_token'], 'title' => $config['title'] ?? 'Big Cats']];
    foreach ($config['servers'] ?? [] as $i => $server) {
        foreach (['resource', 'upstream', 'upstream_token'] as $key) {
            if (empty($server[$key]) || !is_string($server[$key])) {
                throw new \RuntimeException("mcp_config.php: servers[$i].$key is not set");
            }
        }
        $list[] = $server + ['title' => 'Big Cats'];
    }
    $origin = origin($config['resource']);
    $servers = [];
    foreach ($list as $server) {
        $path = (string) parse_url($server['resource'], PHP_URL_PATH);
        // Not /mcp-gateway: that is the script's folder, and Apache would answer it with a redirect.
        if (!preg_match('#^/mcp(-[a-z0-9]+)?$#D', $path) || $path === '/mcp-gateway' || origin($server['resource']) !== $origin || isset($servers[$path])) {
            throw new \RuntimeException("mcp_config.php: {$server['resource']} must be a distinct $origin/mcp or $origin/mcp-<name>");
        }
        $servers[$path] = $server;
    }
    return $servers;
}

function origin(string $url): string
{
    return (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $url);
}

/**
 * Reads, changes and writes one JSON store under an exclusive lock; returns what $change returns. Writes go to a
 * temporary file renamed over the old one, and an unreadable file is an error, so a full disk can't empty a store.
 */
function store(string $name, callable $change): mixed
{
    $file = config()['data_dir'] . "/$name.json";
    $lock = fopen("$file.lock", 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new \RuntimeException("cannot lock $name");
    }
    try {
        $raw = is_file($file) ? (string) file_get_contents($file) : '[]';
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException("$name.json is unreadable");
        }
        $before = $data;
        $now = time();
        $data = array_filter($data, fn($row) => !isset($row['exp']) || $row['exp'] > $now);
        $result = $change($data);
        if ($data !== $before) {
            $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            if (file_put_contents("$file.tmp", $json) !== strlen($json) || !rename("$file.tmp", $file)) {
                throw new \RuntimeException("cannot write $name.json");
            }
        }
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function logLine(string $event, array $context = []): void
{
    $file = config()['data_dir'] . '/gateway.log';
    if (is_file($file) && filesize($file) > 5 * 1048576) {
        rename($file, "$file.1");
    }
    $line = ['time' => gmdate('c'), 'ip' => $_SERVER['REMOTE_ADDR'] ?? '', 'event' => $event] + $context;
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    file_put_contents($file, json_encode($line, $flags) . "\n", FILE_APPEND | LOCK_EX);
}

function b64(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/** A tamper-proof string carrying $data (client ids, pending sign-ins), so nothing needs storing for them. */
function sign(string $type, array $data): string
{
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
    $body = b64(json_encode(['t' => $type] + $data, $flags));
    return $body . '.' . b64(hash_hmac('sha256', $body, config()['signing_key'], true));
}

function unsign(string $type, string $signed): ?array
{
    [$body, $mac] = array_pad(explode('.', $signed, 2), 2, '');
    if (!hash_equals(b64(hash_hmac('sha256', $body, config()['signing_key'], true)), $mac)) {
        return null;
    }
    $data = json_decode((string) base64_decode(strtr($body, '-_', '+/'), true), true);
    return is_array($data) && ($data['t'] ?? null) === $type ? $data : null;
}

function codeHash(string $nonce, string $code): string
{
    return hash_hmac('sha256', "$nonce:$code", config()['signing_key']);
}

/**
 * Called by the bot when the owner opens the consent page's link: a new code for that sign-in, or null when the
 * sign-in is closed or had its three codes. Only the owner can cause a code, so nobody else has one to guess.
 */
function issueCode(string $nonce): ?string
{
    if (!preg_match('/^[a-f0-9]{32}$/', $nonce)) {
        return null;
    }
    return store('logins', function (array &$logins) use ($nonce) {
        $row = $logins[$nonce] ?? ['sends' => 0, 'tries' => 0, 'code' => null, 'exp' => time() + LOGIN_TTL];
        if ($row['sends'] >= MAX_CODE_SENDS || $row['tries'] >= MAX_CODE_TRIES) {
            return null;
        }
        $code = (string) random_int(100000, 999999);
        $row['code'] = codeHash($nonce, $code);
        $row['sends']++;
        $logins[$nonce] = $row;
        return $code;
    });
}
