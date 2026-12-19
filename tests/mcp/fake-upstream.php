<?php

// Stands in for an MCP server behind the gateway (api.abysim.com/mcp, the site's /mcp): checks the gateway token,
// answers initialize, tools/list and tools/call like a small server named UPSTREAM_NAME, and echoes anything else.
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer ' . getenv('UPSTREAM_TOKEN')) {
    http_response_code(401);
    echo '{"error":"Unauthorized"}';
    return true;
}
$name = getenv('UPSTREAM_NAME') ?: 'api';
// Switches a test flips by creating files: $FLAGS/<name>-hang (no answer for 30 s), $FLAGS/<name>-fail-p2.
$flag = fn(string $f) => getenv('FLAGS') && is_file(getenv('FLAGS') . "/$name-$f");
if ($flag('hang')) {
    sleep(30);
}
$rpc = json_decode(file_get_contents('php://input'), true);
$method = $rpc['method'] ?? null;
$params = $rpc['params'] ?? [];
$tool = fn(string $n, array $props, array $required = []) => ['name' => $n, 'description' => "$name $n",
    'inputSchema' => ['type' => 'object', 'properties' => $props ?: new stdClass()] + ($required ? ['required' => $required] : [])];
$tools = $name === 'api'
    ? [
        $tool('deploy', ['action' => ['type' => 'string', 'enum' => ['status', 'deploy']], 'output' => ['type' => 'string']]),
        $tool('artisan', ['command' => ['type' => 'string', 'enum' => ['news', 'words']]], ['command']),
        $tool('news_list', []),
    ]
    : [
        $tool('deploy', ['action' => ['type' => 'string', 'enum' => ['status', 'deploy']], 'migrate' => ['type' => 'boolean']]),
        $tool('artisan', ['command' => ['type' => 'string', 'enum' => ['sitemap:generate', 'words']]], ['command']),
        $tool('site_admin_list', ['type' => ['type' => 'string']]),
        $tool('stray', []),
    ];
if ($method === 'tools/list' && ($params['cursor'] ?? null) === 'p2' && $flag('fail-p2')) {
    http_response_code(500);
    echo '{"error":"boom"}';
    return true;
}
if ($method === 'tools/list') {
    // The API pages its list, to show the gateway reads every page.
    $page = $name === 'api' && ($params['cursor'] ?? null) !== 'p2' ? array_slice($tools, 0, 2) : ($name === 'api' ? array_slice($tools, 2) : $tools);
    $result = ['tools' => $page] + ($name === 'api' && ($params['cursor'] ?? null) !== 'p2' ? ['nextCursor' => 'p2'] : []);
} elseif ($method === 'tools/call') {
    $result = ['content' => [['type' => 'text', 'text' => json_encode(['upstream' => $name, 'name' => $params['name'] ?? null,
        'arguments' => $params['arguments'] ?? null, 'session' => $_SERVER['HTTP_MCP_SESSION_ID'] ?? null])]]];
} elseif ($method === 'initialize') {
    $result = ['protocolVersion' => '2025-06-18', 'serverInfo' => ['name' => $name], 'instructions' => "$name instructions"];
} else {
    $result = ['method' => $method, 'protocol' => $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? null,
        'session' => $_SERVER['HTTP_MCP_SESSION_ID'] ?? null, 'upstream' => $name];
}
if ($name === 'site' && getenv('SITE_SSE')) {
    header('Content-Type: text/event-stream');
    echo "event: message\ndata: " . json_encode(['jsonrpc' => '2.0', 'id' => $rpc['id'] ?? null, 'result' => $result]) . "\n\n";
    return true;
}
header('Content-Type: application/json');
header('Mcp-Session-Id: sess-1');
echo json_encode(['jsonrpc' => '2.0', 'id' => $rpc['id'] ?? null, 'result' => $result]);
return true;
