<?php

// Settings for the MCP gateway (mcp-gateway/). Copy to private/mcp_config.php, next to public_html, and fill in.
return [
    // The connector URL to add in Claude. Also the OAuth issuer and resource.
    'resource' => 'https://bot.abysim.com/mcp',

    // The Big Cats MCP server and its bearer token (MCP_API_TOKEN in the api project's .env).
    'upstream' => 'https://api.abysim.com/mcp',
    'upstream_token' => '',

    // Signs client ids and pending sign-ins: php -r 'echo bin2hex(random_bytes(32)), "\n";'
    // Changing it ends pending sign-ins; Claude then registers again.
    'signing_key' => '',

    // The consent page links to this bot; it gives the code only in a private chat with this Telegram user id.
    'bot_username' => '',
    'owner_chat_id' => '',

    // Codes and tokens (JSON files) and gateway.log.
    'data_dir' => __DIR__ . '/mcp',

    // The only redirect URIs a client may register: Claude's connector callbacks. Only add to the end of this list:
    // client ids refer to entries by position.
    'redirect_uris' => [
        'https://claude.ai/api/mcp/auth_callback',
        'https://claude.com/api/mcp/auth_callback',
    ],
];
