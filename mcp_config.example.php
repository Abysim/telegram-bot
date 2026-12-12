<?php

// Settings for the MCP gateway (mcp/index.php). Copy to mcp_config.php next to this file and fill in.
return [
    // The connector URL to add in Claude. Also the OAuth issuer and resource.
    'resource' => 'https://bot.abysim.com/mcp',

    // The Big Cats MCP server and its bearer token (MCP_API_TOKEN in the api project's .env).
    'upstream' => 'https://api.abysim.com/mcp',
    'upstream_token' => '',

    // The owner gets the sign-in code from this bot, in this chat (the owner's Telegram user id).
    'telegram_token' => '',
    'telegram_api' => 'https://api.telegram.org',
    'owner_chat_id' => '',

    // Clients, codes and tokens (JSON files) and gateway.log. Must be outside the web root.
    'data_dir' => dirname(__DIR__) . '/private/mcp',

    // The only redirect URIs a client may register: Claude's connector callbacks.
    'redirect_uris' => [
        'https://claude.ai/api/mcp/auth_callback',
        'https://claude.com/api/mcp/auth_callback',
    ],
];
