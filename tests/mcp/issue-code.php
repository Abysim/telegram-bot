<?php

// Stands in for the bot's /start mcp_<nonce>: prints the code issueCode() gives, or "null".
require __DIR__ . '/../../mcp-gateway/lib.php';
echo \McpGateway\issueCode($argv[1] ?? '') ?? 'null';
