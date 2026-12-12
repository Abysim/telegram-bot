<?php

// Stands in for the Telegram Bot API: records sendMessage bodies.
file_put_contents(getenv('TG_LOG'), file_get_contents('php://input') . "\n", FILE_APPEND);
header('Content-Type: application/json');
echo getenv('TG_FAIL') ? '{"ok":false}' : '{"ok":true,"result":{}}';
return true;
