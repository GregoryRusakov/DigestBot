<?php

declare(strict_types=1);

namespace DigestBot\Service\Schedule;

use DigestBot\Http\Controller\BotController;
use DigestBot\Repository\AuditRepository;
use DigestBot\Repository\CredentialRepository;
use DigestBot\Service\Catalog\CatalogScanner;
use DigestBot\Service\Prompt\PromptRenderer;
use DigestBot\Service\Telegram\DigestSender;
use DigestBot\Service\Telegram\TelegramClient;
use DigestBot\Support\ProjectPath;
use RuntimeException;

final class ScheduledBotRunner
{
    public function __construct(
        private readonly BotController $controller,
        private readonly CredentialRepository $credentials,
        private readonly AuditRepository $audit,
        private readonly CatalogScanner $scanner,
        private readonly PromptRenderer $renderer,
        private readonly TelegramClient $telegram,
    ) {
    }

    /** @param array<string, mixed> $bot */
    public function run(array $bot): void
    {
        $credentialId = (string) ($bot['telegram_credential_id'] ?? '');
        $credential = $credentialId === '' ? null : $this->credentials->find($credentialId);
        if ($credential === null || $credential['type'] !== 'telegram' || trim((string) $bot['telegram_chat_id']) === '') {
            throw new RuntimeException('Укажите подключение Telegram и получателя.');
        }
        $payload = $this->credentials->payload($credential);
        $scan = $this->scanner->scan($bot);
        $preview = $this->renderer->render($bot, $scan['files'], null, (int) $bot['catalog_max_chars']);
        $result = $this->controller->executePrompt($bot, $scan, $preview, null, 'schedule');
        if (!$result['ok']) {
            throw new RuntimeException((string) $result['error']);
        }
        if ($result['save_error'] !== null || $result['answer_path'] === null) {
            throw new RuntimeException((string) ($result['save_error'] ?? 'Укажите каталог ответов.'));
        }

        $root = dirname(__DIR__, 3);
        $directory = ProjectPath::resolve((string) $bot['answer_dir'], $root);
        if ($directory === null) {
            throw new RuntimeException('Каталог ответов недоступен.');
        }
        $file = $directory . DIRECTORY_SEPARATOR . basename((string) $result['answer_path']);
        $sender = new DigestSender($root, $this->telegram->forBot($payload + $bot));
        $sender->send(
            $file,
            (string) ($payload['bot_token'] ?? ''),
            (string) $bot['telegram_chat_id'],
            (string) $bot['telegram_send_mode'],
            !empty($bot['telegram_markdown_input']) ? 'MarkdownText' : (string) $bot['telegram_parse_mode'],
            $bot['telegram_thread_id'] === null ? null : (int) $bot['telegram_thread_id'],
            (string) $bot['telegram_text_before'],
            (string) $bot['telegram_text_after'],
        );
        $this->audit->log(null, 'bot.digest_sent', 'bot', (string) $bot['id'], [
            'file' => basename($file),
            'trigger' => 'schedule',
        ]);
    }
}
