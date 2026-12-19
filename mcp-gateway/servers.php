<?php

/**
 * One connector, several MCP servers: the API (the main upstream) and the servers in mcp_config.php 'servers', such
 * as the public site. tools/list gives every server's tools together; a call goes to the server it is for.
 *
 * - A tool only one server has keeps its name. A server's own tools are named with its prefix (the site's site_*),
 *   so a call by name finds it.
 * - A tool both the API and a server have (deploy, logs, artisan) is listed once, with an extra `project` argument
 *   (api, the default, or the server's name). The gateway sends the call where `project` says and drops the argument.
 */

declare(strict_types=1);

namespace McpGateway;

/** The servers besides the API, as [name => [prefix, upstream, upstream_token, title]]. */
function extraServers(array $config): array
{
    $servers = [];
    foreach ($config['servers'] ?? [] as $i => $server) {
        foreach (['name', 'prefix', 'upstream', 'upstream_token'] as $key) {
            if (empty($server[$key]) || !is_string($server[$key])) {
                throw new \RuntimeException("mcp_config.php: servers[$i].$key is not set");
            }
        }
        if (!preg_match('/^[a-z][a-z0-9]*$/D', $server['name']) || $server['name'] === MAIN || isset($servers[$server['name']])) {
            throw new \RuntimeException("mcp_config.php: servers[$i].name must be a distinct lowercase word other than " . MAIN);
        }
        $servers[$server['name']] = $server + ['title' => $server['name']];
    }
    return $servers;
}

const MAIN = 'api';

/**
 * Where a tools/call goes: [server name, its params]. `project` picks a server and is removed; otherwise a name with
 * a server's prefix goes to that server; anything else to the API. An unknown project is an error (null).
 */
function route(array $params, array $servers): ?array
{
    $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : null;
    if ($args !== null && array_key_exists('project', $args)) {
        $project = $args['project'];
        unset($args['project']);
        $params['arguments'] = $args === [] ? new \stdClass() : $args;
        if ($project === MAIN || $project === null || $project === '') {
            return [MAIN, $params];
        }
        return is_string($project) && isset($servers[$project]) ? [$project, $params] : null;
    }
    $name = is_string($params['name'] ?? null) ? $params['name'] : '';
    foreach ($servers as $key => $server) {
        if (str_starts_with($name, $server['prefix'])) {
            return [$key, $params];
        }
    }
    return [MAIN, $params];
}

/**
 * The API's tools and each server's, as one list. A server's tool with an API tool's name joins it: the tool gets a
 * `project` argument and both descriptions. Other server tools are kept only with the server's prefix, so a call to
 * one always reaches the server that listed it.
 *
 * @param array<string, list<array>> $lists server name => its tools; MAIN first
 */
function mergeTools(array $lists, array $servers): array
{
    $tools = [];
    foreach ($lists[MAIN] ?? [] as $tool) {
        if (is_array($tool) && is_string($tool['name'] ?? null)) {
            $tools[$tool['name']] = $tool;
        }
    }
    $shared = [];
    foreach ($servers as $key => $server) {
        foreach ($lists[$key] ?? [] as $tool) {
            if (!is_array($tool) || !is_string($name = $tool['name'] ?? null)) {
                continue;
            }
            if (isset($tools[$name]) && !isset($shared[$name][$key])) {
                $shared[$name][$key] = $tool;
            } elseif (!isset($tools[$name]) && str_starts_with($name, $server['prefix'])) {
                $tools[$name] = $tool;
            }
        }
    }
    foreach ($shared as $name => $others) {
        $tools[$name] = joinTool($tools[$name], $others, $servers);
    }
    return array_values($tools);
}

/** @param array<string, array> $others server name => that server's tool of the same name */
function joinTool(array $tool, array $others, array $servers): array
{
    $schema = is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : ['type' => 'object'];
    $props = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
    $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
    $description = 'project ' . MAIN . ' (default): ' . ($tool['description'] ?? '');
    foreach ($others as $key => $other) {
        $description .= "\n\nproject $key ({$servers[$key]['title']}): " . ($other['description'] ?? '');
        foreach ($other['inputSchema']['properties'] ?? [] as $prop => $def) {
            if (!is_array($def)) {
                continue;
            }
            if (!isset($props[$prop])) {
                $props[$prop] = $def;
            } elseif (isset($props[$prop]['enum'], $def['enum']) && is_array($props[$prop]['enum']) && is_array($def['enum'])) {
                // e.g. artisan's commands: the union; each server checks its own list.
                $props[$prop]['enum'] = array_values(array_unique([...$props[$prop]['enum'], ...$def['enum']]));
            }
        }
        // Required only where every server requires it.
        $required = array_values(array_intersect($required, is_array($other['inputSchema']['required'] ?? null) ? $other['inputSchema']['required'] : []));
    }
    $props['project'] = [
        'type' => 'string',
        'enum' => [MAIN, ...array_keys($others)],
        'description' => 'Which project: ' . MAIN . ' (default) or ' . implode(', ', array_map(fn($k) => "$k ({$servers[$k]['title']})", array_keys($others))) . '.',
    ];
    $schema['properties'] = $props;
    if ($required) {
        $schema['required'] = $required;
    } else {
        unset($schema['required']);
    }
    return ['description' => $description, 'inputSchema' => $schema] + $tool;
}

/** The JSON-RPC message in an upstream reply: plain JSON, or the last data line of an event stream. */
function rpcMessage(string $reply, string $contentType): ?array
{
    if (stripos($contentType, 'text/event-stream') !== false) {
        $found = null;
        foreach (preg_split('/\r?\n/', $reply) as $line) {
            if (str_starts_with($line, 'data:') && is_array($m = json_decode(trim(substr($line, 5)), true)) && array_key_exists('id', $m)) {
                $found = $m;
            }
        }
        return $found;
    }
    $m = json_decode($reply, true);
    return is_array($m) ? $m : null;
}
