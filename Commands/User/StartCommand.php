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
 * Start command
 *
 * Gets executed when a user first starts using the bot.
 *
 * When using deep-linking, the parameter can be accessed by getting the command text.
 *
 * @see https://core.telegram.org/bots#deep-linking
 */

namespace Longman\TelegramBot\Commands\SystemCommands;

use Longman\TelegramBot\Commands\SystemCommand;
use Longman\TelegramBot\Entities\ServerResponse;
use Longman\TelegramBot\Exception\TelegramException;
use Longman\TelegramBot\TelegramLog;

class StartCommand extends SystemCommand
{
    /**
     * @var string
     */
    protected $name = 'start';

    /**
     * @var string
     */
    protected $description = 'Start command';

    /**
     * @var string
     */
    protected $usage = '/start';

    /**
     * @var string
     */
    protected $version = '1.2.0';

    /**
     * @var bool
     */
    protected $private_only = true;

    /**
     * Main command execution
     *
     * @return ServerResponse
     * @throws TelegramException
     */
    public function execute(): ServerResponse
    {
        $payload = (string) $this->getMessage()->getText(true);
        if (str_starts_with($payload, 'mcp_') && ($reply = $this->mcpCode(substr($payload, 4))) !== null) {
            return $reply;
        }

        $config = $this->getConfig();
        if ($config['text']) {
            return $this->replyToChat($config['text'], ['parse_mode' => 'HTML']);
        }

        return $this->replyToChat(
            'Привіт!' . PHP_EOL .
            'Набери /help щоб переглянути всі команди!'
        );
    }

    /**
     * The sign-in code for Claude's MCP connector (mcp-gateway/), from the consent page's link. Only for the owner;
     * null for anyone else, who gets the usual greeting.
     */
    private function mcpCode(string $nonce): ?ServerResponse
    {
        try {
            require_once dirname(__DIR__, 2) . '/mcp-gateway/lib.php';
            if ((string) $this->getMessage()->getChat()->getId() !== (string) \McpGateway\config()['owner_chat_id']) {
                return null;
            }
            $code = \McpGateway\issueCode($nonce);
        } catch (\Throwable $e) {
            TelegramLog::error($e);
            return $this->replyToChat('Не вдалося видати код: шлюз MCP не налаштовано.');
        }
        if ($code === null) {
            return $this->replyToChat('Цей запит закрито або коди для нього закінчились. Почніть підключення в Claude ще раз.');
        }
        return $this->replyToChat(
            "Код для підключення Claude до Big Cats: $code\n\nВведіть його на сторінці, яку ви щойно відкрили з Claude. "
            . 'Якщо ви нічого не підключаєте, нікому його не давайте.',
            ['protect_content' => true]
        );
    }
}
