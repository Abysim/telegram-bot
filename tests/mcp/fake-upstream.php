<?php

// Stands in for an MCP server behind the gateway (api.abysim.com/mcp, the site's /mcp): checks the gateway token and
// echoes the call, with UPSTREAM_NAME so a test sees which server answered.
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer ' . getenv('UPSTREAM_TOKEN')) {
    http_response_code(401);
    echo '{"error":"Unauthorized"}';
    return true;
}
$rpc = json_decode(file_get_contents('php://input'), true);
header('Content-Type: application/json');
header('Mcp-Session-Id: sess-1');
echo json_encode(['jsonrpc' => '2.0', 'id' => $rpc['id'] ?? null, 'result' => [
    'method' => $rpc['method'] ?? null,
    'protocol' => $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? null,
    'session' => $_SERVER['HTTP_MCP_SESSION_ID'] ?? null,
    'upstream' => getenv('UPSTREAM_NAME') ?: 'api',
]]);
return true;
