<?php

// php -S router standing in for the .htaccess rewrites.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/mcp' || preg_match('#^/\.well-known/(oauth-protected-resource|oauth-authorization-server|openid-configuration)(/mcp)?$#', $path)) {
    require __DIR__ . '/../../mcp-gateway/index.php';
    return true;
}
http_response_code(404);
return true;
