<?php

/**
 * This file is part of the PHP Telegram Bot example-bot package.
 * https://github.com/php-telegram-bot/example-bot/
 *
 * (c) PHP Telegram Bot Team
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/**
 * This file is used to set the webhook.
 */

// Load composer
require_once __DIR__ . '/vendor/autoload.php';

// Load all configuration options
/** @var array $config */
$config = require __DIR__ . '/config.php';

try {
    // Create Telegram API object
    $telegram = new Longman\TelegramBot\Telegram($config['api_key'], $config['bot_username']);

    /**
     * REMEMBER to define the URL to your hook.php file in:
     * config.php: ['webhook']['url'] => 'https://your-domain/path/to/hook.php'
     */
    $allowed_updates = Longman\TelegramBot\Entities\Update::getUpdateTypes();

    // Set the webhook. Telegram::setWebhook() drops secret_token, and Telegram keeps the old settings for an unchanged
    // URL, so delete first; updates that arrive in between wait at Telegram.
    Longman\TelegramBot\Request::deleteWebhook([]);
    $result = Longman\TelegramBot\Request::setWebhook([
        'url' => $config['webhook']['url'],
        'allowed_updates' => $allowed_updates,
        'secret_token' => hash_hmac('sha256', 'webhook', $config['api_key']),
    ]);

    // To use a self-signed certificate, use this line instead
    // $result = $telegram->setWebhook($config['webhook']['url'], ['certificate' => $config['webhook']['certificate']]);

    echo $result->getDescription();
} catch (Longman\TelegramBot\Exception\TelegramException $e) {
    echo $e->getMessage();
}
